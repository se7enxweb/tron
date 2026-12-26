<?php
/**
 * @copyright Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package tron
 */

/**
 * tronDb on the installation's own connection (eZDB). eZDB has no bound parameters, so each :name is replaced by
 * the value written safely for the engine: integers as integers, null as NULL, everything else quoted with the
 * connection's escapeString(). Statements run with eZDB's exception error handling, so a failure reaches tron as a
 * tronDbException instead of an error page; the standard handling is restored after each statement (a persistent
 * Velocity worker keeps the connection for the next request).
 */
final class tronDbKernel implements tronDb, tronDbSchemaCreator
{
    /** @var object eZDBInterface */ private $db;
    /** @var bool[] one entry per open begin(): true when it is a savepoint */ private $levels = array();

    public function __construct( $db )
    {
        $this->db = $db;
    }

    public function select( string $sql, array $params = array(), int $limit = 0, int $offset = 0 ): array
    {
        $q = self::interpolate( $sql, $params, array( $this, 'quote' ), $this->driver() === 'mongo' );
        $p = $limit > 0 ? array( 'limit' => $limit, 'offset' => max( 0, $offset ) ) : array();
        $rows = $this->guarded( function () use ( $q, $p ) { return $this->db->arrayQuery( $q, $p ); }, $sql );
        // a driver that reports a failed query by its answer, not an exception (eZSQLite3DB)
        if ( $rows === false && (int)$this->db->errorNumber() !== 0 )
            throw new tronDbException( 'Statement failed (' . strtok( trim( $sql ), " \n" ) . ')' );
        if ( !is_array( $rows ) )
            return array();
        return $this->driver() === 'oracle' ? self::emptyTextForNull( $rows ) : $rows;
    }

    /** @var array<string,bool>|null the names of tron's text columns */
    private static $textColumns = null;

    /**
     * Oracle stores the empty text as NULL. In tron's text columns NULL reads as the empty text there, as every other
     * engine returns what tron wrote (the kernel's ezoracle offers the same, OracleEmptyStringForNull=enabled).
     */
    private static function emptyTextForNull( array $rows ): array
    {
        if ( self::$textColumns === null )
        {
            self::$textColumns = array();
            foreach ( tronSchema::allTables() as $def )
            {
                foreach ( $def['columns'] as $c => $type )
                {
                    if ( $type === 'text' || strpos( $type, 'string' ) === 0 )
                        self::$textColumns[$c] = true;
                }
            }
        }
        foreach ( $rows as $i => $row )
        {
            foreach ( $row as $k => $v )
            {
                if ( $v === null && isset( self::$textColumns[$k] ) )
                    $rows[$i][$k] = '';
            }
        }
        return $rows;
    }

    public function execute( string $sql, array $params = array() ): void
    {
        $q = self::interpolate( $sql, $params, array( $this, 'quote' ), $this->driver() === 'mongo' );
        $ok = $this->guarded( function () use ( $q ) { return $this->db->query( $q ); }, $sql );
        if ( $ok === false )
            throw new tronDbException( 'Statement failed (' . strtok( trim( $sql ), " \n" ) . ')' );
    }

    public function insert( string $table, array $row ): int
    {
        self::checkIdentifier( $table );
        $cols = array_keys( $row );
        foreach ( $cols as $c )
            self::checkIdentifier( $c );
        $this->execute( 'INSERT INTO ' . $table . ' (' . implode( ', ', $cols ) . ') VALUES (:' . implode( ', :', $cols ) . ')', $row );
        if ( isset( $row['id'] ) && (int)$row['id'] > 0 )
            return (int)$row['id'];         // the row brought its id (a table without a generated one)
        $id = $this->db->lastSerialID( $table, 'id' );
        if ( !$id )
            throw new tronDbException( "No id after the insert into $table" );
        return (int)$id;
    }

    /**
     * Transactions nest as savepoints: begin() opens eZDB's transaction when none is open, else a savepoint, so a
     * dry run can roll back a tool that opens and commits its own transaction inside it (doc/dry-run.md), and a
     * rollback of an inner level never ends a transaction someone else opened.
     */
    public function begin(): void
    {
        $open = method_exists( $this->db, 'transactionCounter' ) ? (int)$this->db->transactionCounter() > 0 : (bool)$this->levels;
        if ( $open )
        {
            $sql = self::savepointStatement( $this->driver(), 'set', 'tron_sp' . ( count( $this->levels ) + 1 ) );
            if ( $sql !== '' )
                $this->execute( $sql );
            $this->levels[] = true;
        }
        else
        {
            $this->db->begin();
            $this->levels[] = false;
        }
    }

    public function commit(): void
    {
        $savepoint = $this->levels ? array_pop( $this->levels ) : false;
        if ( $savepoint )
        {
            $sql = self::savepointStatement( $this->driver(), 'release', 'tron_sp' . ( count( $this->levels ) + 1 ) );
            if ( $sql !== '' )
                $this->execute( $sql );
        }
        else
            $this->db->commit();
    }

    public function rollback(): void
    {
        $savepoint = $this->levels ? array_pop( $this->levels ) : false;
        if ( $savepoint )
        {
            $sp = 'tron_sp' . ( count( $this->levels ) + 1 );
            foreach ( array( 'rollback', 'release' ) as $step )
            {
                $sql = self::savepointStatement( $this->driver(), $step, $sp );
                if ( $sql !== '' )
                    $this->execute( $sql );
            }
        }
        else
            $this->db->rollback();
    }

    /**
     * The savepoint statement of an engine: set, rollback or release; '' where the engine has no such statement
     * (Oracle and SQL Server release a savepoint with the transaction; MongoDB writes stand alone, see capabilities()).
     */
    public static function savepointStatement( string $driver, string $step, string $name ): string
    {
        switch ( $driver )
        {
            case 'mysql':
            case 'pgsql':
            case 'sqlite':
                return array( 'set' => 'SAVEPOINT ', 'rollback' => 'ROLLBACK TO SAVEPOINT ', 'release' => 'RELEASE SAVEPOINT ' )[$step] . $name;
            case 'oracle':
                return $step === 'release' ? '' : array( 'set' => 'SAVEPOINT ', 'rollback' => 'ROLLBACK TO SAVEPOINT ' )[$step] . $name;
            case 'sqlserver':
                return $step === 'release' ? '' : array( 'set' => 'SAVE TRANSACTION ', 'rollback' => 'ROLLBACK TRANSACTION ' )[$step] . $name;
        }
        return '';
    }

    /**
     * What the engine does for tron, for tron_status and the compatibility table: transactions (all writes of a
     * change together, or each write on its own), and the schema handler that installs share/db_schema.dba.
     */
    public function capabilities(): array
    {
        $driver = $this->driver();
        $tx = $this->transactional() ? 'yes' : 'none: each write stands alone (the driver auto-commits); a dry run writes its rows back';
        return array( 'engine' => $driver, 'transactions' => $tx, 'schema_handler' => $this->hasSchemaHandler() ? get_class( $this->schemaHandler( array() ) ) : 'none' );
    }

    /**
     * Whether a rollback undoes the writes since begin(). The document databases the kernel drives (MongoDB and the
     * MongoDB wire databases, CouchDB, Couchbase, Cassandra ...) auto-commit every write; tronPlanner then writes a dry
     * run's rows back itself (tronRowDiff::undo()).
     */
    public function transactional(): bool
    {
        return !in_array( $this->driver(), array( 'mongo', 'couchdb', 'couchbase', 'cassandra', 'scylladb', 'neo4j', 'neptune', 'arangodb', 'surrealdb', 'clickhouse' ), true );
    }

    public function hasSchemaHandler(): bool
    {
        return class_exists( 'eZDbSchema' ) && is_object( $this->schemaHandler( array() ) );
    }

    public function createTables( array $schema ): void
    {
        $handler = $this->schemaHandler( $schema );
        if ( !is_object( $handler ) )
            throw new tronDbException( "No schema handler for the engine '" . $this->driver() . "' (dbschema.ini [SchemaSettings] SchemaHandlerClasses)" );
        $params = array( 'schema' => true, 'data' => false );
        if ( $this->driver() === 'mysql' )
            $params['table_type'] = 'innodb';
        $ok = $this->guarded( function () use ( $handler, $params ) { return $handler->insertSchema( $params ); }, 'CREATE TABLE (schema handler ' . get_class( $handler ) . ')' );
        if ( !$ok )
            throw new tronDbException( 'The schema handler ' . get_class( $handler ) . ' could not create ' . implode( ', ', array_diff( array_keys( $schema ), array( '_info' ) ) ) . ' (the kernel error log has the statement and the reason)' );
    }

    public function schemaStatements( array $schema ): array
    {
        $handler = $this->schemaHandler( $schema );
        if ( !is_object( $handler ) )
            return array();
        $local = $this->forEngine( $schema );
        if ( method_exists( $handler, 'transformSchema' ) && ( $local['_info']['format'] ?? '' ) === 'generic' )
            $handler->transformSchema( $local, true );
        $out = array();
        foreach ( $local as $table => $def )
        {
            if ( $table === '_info' )
                continue;
            $list = $handler->generateTableSQLList( $table, $def, array(), false );
            if ( is_array( $list ) && $list )
            {
                foreach ( $list as $st )
                    $out[] = rtrim( trim( (string)$st ), ';' );
            }
            else
                $out[] = "-- $table: " . count( $def['fields'] ?? array() ) . ' fields, indexes ' . implode( ', ', array_keys( $def['indexes'] ?? array() ) ) . ' (created by ' . get_class( $handler ) . ')';
        }
        return $out;
    }

    /** @return object|false the kernel's schema handler for this connection, holding $schema */
    private function schemaHandler( array $schema )
    {
        if ( !class_exists( 'eZDbSchema' ) )
            return false;
        $params = array( 'instance' => $this->db, 'type' => strtolower( (string)$this->db->databaseName() ) );
        if ( $schema )
            $params['schema'] = $this->forEngine( $schema );
        return eZDbSchema::instance( $params );
    }

    /**
     * Oracle stores the empty text as NULL, so a text column declared NOT NULL DEFAULT '' refuses the empty text every
     * other engine takes (ORA-01400). On Oracle such columns are made nullable, as the kernel does for its own
     * (ezoracle's ColumnOptionTranslations); tron reads NULL and '' alike there.
     */
    private function forEngine( array $schema ): array
    {
        if ( $this->driver() !== 'oracle' )
            return $schema;
        foreach ( $schema as $table => $def )
        {
            if ( $table === '_info' || !isset( $def['fields'] ) || !is_array( $def['fields'] ) )
                continue;
            foreach ( $def['fields'] as $name => $field )
            {
                if ( in_array( $field['type'] ?? '', array( 'varchar', 'char', 'longtext', 'text' ), true ) && (string)( $field['default'] ?? '' ) === '' )
                    unset( $schema[$table]['fields'][$name]['not_null'] );
            }
        }
        return $schema;
    }

    public function driver(): string
    {
        $name = (string)$this->db->databaseName();
        $map = array( 'mysql' => 'mysql', 'mysqli' => 'mysql', 'postgresql' => 'pgsql', 'sqlite' => 'sqlite', 'sqlite3' => 'sqlite',
                      'oracle' => 'oracle', 'ezoracle' => 'oracle', 'oci8' => 'oracle', 'sqlserver' => 'sqlserver', 'mssql' => 'sqlserver',
                      'mongo' => 'mongo', 'mongodb' => 'mongo' );
        $name = strtolower( $name );
        return $map[$name] ?? $name;
    }

    /**
     * Asks the engine's catalog (eZTableList() is not usable here: on PostgreSQL it lists only tables named ez*,
     * found on the real server 2026-11-24).
     */
    public function tableExists( string $table ): bool
    {
        self::checkIdentifier( $table );
        $driver = $this->driver();
        $q = self::tableExistsQuery( $driver );
        if ( $q !== null )
            return count( $this->select( $q, array( 't' => $table ) ) ) > 0;
        // MongoDB: the collection itself (the driver counts a table declared in a .dba as present before its first
        // write, but the schema handler has to create the indexes - the unique ones among them - first)
        if ( $driver === 'mongo' && method_exists( $this->db, 'listCollectionNames' ) )
            return in_array( $table, (array)$this->db->listCollectionNames(), true );
        // Oracle, SQL Server and the other engines: the driver's own catalogue, names compared without case (Oracle
        // keeps unquoted names in upper case)
        if ( method_exists( $this->db, 'tableExistsInSchema' ) )
        {
            $answer = $this->db->tableExistsInSchema( $table );
            if ( is_bool( $answer ) )
                return $answer;
        }
        $list = method_exists( $this->db, 'relationList' ) ? $this->db->relationList() : array();
        $names = array();
        foreach ( (array)$list as $k => $v )
            $names[] = strtolower( is_string( $v ) ? $v : (string)$k );
        foreach ( array_keys( (array)$this->db->eZTableList() ) as $k )
            $names[] = strtolower( (string)$k );
        return in_array( strtolower( $table ), $names, true );
    }

    /** The catalog query (one :t placeholder) that returns a row when the table exists, or null for other engines. */
    public static function tableExistsQuery( string $driver ): ?string
    {
        switch ( $driver )
        {
            case 'pgsql':  return 'SELECT c.relname FROM pg_class c WHERE c.relname = :t AND c.relkind = \'r\' AND pg_table_is_visible(c.oid)';
            case 'mysql':  return 'SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = :t';
            case 'sqlite': return 'SELECT name FROM sqlite_master WHERE type = \'table\' AND name = :t';
        }
        return null;
    }

    public function quote( $v ): string
    {
        if ( $v === null )
            return 'NULL';
        if ( is_bool( $v ) )
            return $v ? '1' : '0';
        if ( is_int( $v ) )
            return (string)$v;
        return "'" . $this->db->escapeString( (string)$v ) . "'";
    }

    /**
     * Replaces :name placeholders with quoted values. Every placeholder must have a value and every value a
     * placeholder; a colon inside a quoted SQL literal is left alone (tron's SQL has none, but this keeps it safe).
     */
    public static function interpolate( string $sql, array $params, callable $quote, bool $digitsAsText = false ): string
    {
        $used = array();
        $out = '';
        $len = strlen( $sql );
        $quoteChar = null;
        for ( $i = 0; $i < $len; $i++ )
        {
            $c = $sql[$i];
            if ( $quoteChar !== null )
            {
                $out .= $c;
                if ( $c === $quoteChar )
                    $quoteChar = null;
                continue;
            }
            if ( $c === "'" || $c === '"' )
            {
                $quoteChar = $c;
                $out .= $c;
                continue;
            }
            if ( $c === ':' && $i + 1 < $len && preg_match( '/^[A-Za-z_][A-Za-z0-9_]*/', substr( $sql, $i + 1, 64 ), $m ) && ( $i === 0 || $sql[$i - 1] !== ':' ) )
            {
                $name = $m[0];
                if ( !array_key_exists( $name, $params ) )
                    throw new tronDbException( "No value for the placeholder :$name" );
                $v = $params[$name];
                // MongoDB: the kernel's driver reads a quoted all-digit literal compared with = as a number, which no
                // longer matches the text a text column holds (a token prefix, a reference "400"); IN ( ... ) keeps it
                // text. Only in a WHERE clause: SET a = '1' stays an assignment.
                if ( $digitsAsText && is_string( $v ) && preg_match( '/^-?\d+$/', $v ) && preg_match( '/(?<![<>!])=\s*$/', $out )
                     && ( $w = strripos( $out, ' WHERE ' ) ) !== false && $w > (int)strripos( $out, ' SET ' ) )
                    $out = preg_replace( '/=\s*$/', 'IN (', $out ) . call_user_func( $quote, $v ) . ')';
                else
                    $out .= call_user_func( $quote, $v );
                $used[$name] = true;
                $i += strlen( $name );
                continue;
            }
            $out .= $c;
        }
        foreach ( array_keys( $params ) as $k )
        {
            if ( !isset( $used[$k] ) )
                throw new tronDbException( "The value $k has no placeholder" );
        }
        return $out;
    }

    public static function checkIdentifier( string $name ): void
    {
        if ( !preg_match( '/^[a-z_][a-z0-9_]{0,62}$/', $name ) )
            throw new tronDbException( "Not a valid identifier: $name" );
    }

    private function guarded( callable $fn, string $sql )
    {
        $canSwitch = method_exists( $this->db, 'setErrorHandling' ) && class_exists( 'eZDB', false );
        if ( $canSwitch )
            $this->db->setErrorHandling( eZDB::ERROR_HANDLING_EXCEPTIONS );
        try
        {
            return $fn();
        }
        catch ( Throwable $e )
        {
            throw new tronDbException( 'Statement failed (' . strtok( trim( $sql ), " \n" ) . '): ' . $e->getMessage() );
        }
        finally
        {
            if ( $canSwitch )
                $this->db->setErrorHandling( eZDB::ERROR_HANDLING_STANDARD );
        }
    }
}
