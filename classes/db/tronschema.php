<?php
/**
 * @copyright Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package tron
 */

/**
 * tron's tables, declared once. share/db_schema.dba, the engine-neutral schema the kernel's schema layer installs on
 * every engine it has a handler for (MySQL, MariaDB, PostgreSQL, SQLite, Oracle, SQL Server, MongoDB and the others in
 * dbschema.ini), is generated from this declaration and a test keeps the two equal. install() creates whichever tables
 * are missing, so it can run again at any time.
 *
 * Column types: serial (the id), int, bigint (unix times), string:<n>, text.
 */
final class tronSchema
{
    public static function tables(): array
    {
        return array(
            'tron_token' => array(
                'columns' => array(
                    'id' => 'serial', 'user_id' => 'int', 'name' => 'string:100', 'token_prefix' => 'string:16',
                    'token_hash' => 'string:64', 'scopes' => 'string:255', 'created' => 'bigint', 'expires' => 'bigint',
                    'last_used' => 'bigint', 'revoked' => 'bigint', 'created_by' => 'int',
                ),
                'unique' => array( 'tron_token_prefix' => array( 'token_prefix' ) ),
                'index' => array( 'tron_token_user' => array( 'user_id' ) ),
            ),
            'tron_audit' => array(
                'columns' => array(
                    'id' => 'serial', 'created' => 'bigint', 'user_id' => 'int', 'login' => 'string:150',
                    'token_id' => 'int', 'transport' => 'string:16', 'remote' => 'string:64', 'method' => 'string:64',
                    'target' => 'string:255', 'program' => 'string:32', 'outcome' => 'string:16',
                    'duration_ms' => 'int', 'detail' => 'text',
                ),
                'index' => array( 'tron_audit_created' => array( 'created' ), 'tron_audit_user' => array( 'user_id', 'created' ) ),
            ),
            'tron_switch' => array(
                'columns' => array( 'id' => 'serial', 'kind' => 'string:16', 'name' => 'string:64', 'enabled' => 'int',
                                    'changed' => 'bigint', 'changed_by' => 'int' ),
                'unique' => array( 'tron_switch_name' => array( 'kind', 'name' ) ),
            ),
            'tron_centre_ticket' => array(
                'columns' => array(
                    'id' => 'serial', 'kind' => 'string:16', 'board' => 'string:64', 'lane' => 'string:64',
                    'position' => 'int', 'status' => 'string:16', 'priority' => 'string:16', 'title' => 'string:255',
                    'body' => 'text', 'labels' => 'string:255', 'assignee_id' => 'int', 'created_by' => 'int',
                    'created' => 'bigint', 'modified' => 'bigint', 'closed' => 'bigint', 'closed_reason' => 'string:255',
                    'due' => 'bigint', 'decision_week' => 'string:10', 'decision' => 'text',
                ),
                'index' => array( 'tron_centre_ticket_board' => array( 'board', 'lane', 'status' ),
                                  'tron_centre_ticket_status' => array( 'status', 'modified' ),
                                  'tron_centre_ticket_week' => array( 'kind', 'decision_week' ) ),
            ),
            'tron_centre_comment' => array(
                'columns' => array( 'id' => 'serial', 'ticket_id' => 'int', 'user_id' => 'int', 'body' => 'text', 'created' => 'bigint' ),
                'index' => array( 'tron_centre_comment_ticket' => array( 'ticket_id' ) ),
            ),
            'tron_centre_link' => array(
                'columns' => array( 'id' => 'serial', 'ticket_id' => 'int', 'kind' => 'string:16', 'ref' => 'string:255',
                                    'note' => 'string:255', 'user_id' => 'int', 'created' => 'bigint' ),
                'index' => array( 'tron_centre_link_ticket' => array( 'ticket_id' ), 'tron_centre_link_ref' => array( 'kind', 'ref' ) ),
            ),
            'tron_centre_history' => array(
                'columns' => array( 'id' => 'serial', 'ticket_id' => 'int', 'user_id' => 'int', 'created' => 'bigint',
                                    'field' => 'string:32', 'old_value' => 'string:255', 'new_value' => 'string:255' ),
                'index' => array( 'tron_centre_history_ticket' => array( 'ticket_id' ) ),
            ),
            // Dry runs waiting to be applied: hashes only, never the arguments or the change (doc/dry-run.md)
            'tron_plan' => array(
                'columns' => array( 'id' => 'serial', 'plan_key' => 'string:32', 'user_id' => 'int', 'token_id' => 'int',
                                    'tool' => 'string:64', 'mode' => 'string:16', 'input_hash' => 'string:64',
                                    'state_hash' => 'string:64', 'changes_hash' => 'string:64', 'created' => 'bigint',
                                    'expires' => 'bigint', 'used' => 'bigint' ),
                'unique' => array( 'tron_plan_key' => array( 'plan_key' ) ),
                'index' => array( 'tron_plan_expires' => array( 'expires' ) ),
            ),
        ) + tronJournalSchema::tables();    // the activity journal (classes/journal)
    }

    /** Every table tron may create: the core tables above and the skill store's (created on first use). */
    public static function allTables(): array
    {
        return self::tables() + tronSkillStore::tables();
    }

    /** The engines tron's own CREATE statements cover (the test suite's PDO connections, and a kernel without a schema handler). */
    public static function supports( string $driver ): bool
    {
        return in_array( $driver, array( 'mysql', 'pgsql', 'sqlite' ), true );
    }

    /** Where the engine-neutral schema ships: the kernel's schema layer installs it on every engine it has a handler for. */
    public static function dbaPath(): string
    {
        return dirname( __DIR__, 2 ) . '/share/db_schema.dba';
    }

    /**
     * The declaration in the kernel's engine-neutral schema format (share/db_schema.dba, read by eZDbSchema::read()):
     * table => array( name, fields, indexes ), plus _info format generic.
     * @param string[]|null $only limit to these tables
     */
    public static function dba( ?array $only = null ): array
    {
        $out = array();
        foreach ( self::allTables() as $table => $def )
        {
            if ( $only !== null && !in_array( $table, $only, true ) )
                continue;
            $fields = array();
            $indexes = array();
            foreach ( $def['columns'] as $name => $type )
            {
                $fields[$name] = self::dbaField( $type );
                if ( $type === 'serial' )
                    $indexes['PRIMARY'] = array( 'type' => 'primary', 'fields' => array( $name ) );
            }
            foreach ( (array)( $def['unique'] ?? array() ) as $idx => $icols )
                $indexes[$idx] = array( 'type' => 'unique', 'fields' => array_values( $icols ) );
            foreach ( (array)( $def['index'] ?? array() ) as $idx => $icols )
                $indexes[$idx] = array( 'type' => 'non-unique', 'fields' => array_values( $icols ) );
            $out[$table] = array( 'name' => $table, 'fields' => $fields, 'indexes' => $indexes );
        }
        $out['_info'] = array( 'format' => 'generic' );
        return $out;
    }

    /** The text of share/db_schema.dba (php bin/php/tron-schema.php --write writes it, a test keeps it equal). */
    public static function dbaText(): string
    {
        return "<?php\n// tron's database schema in the kernel's engine-neutral format: the schema handler of the installation's\n"
            . "// engine (dbschema.ini [SchemaSettings]) creates it. Generated from tronSchema::tables(); do not edit by hand.\n"
            . '$schema = ' . var_export( self::dba(), true ) . ";\n\n?>\n";
    }

    /** The shipped schema file as eZDbSchema reads it, or the declaration when the file is not there. */
    public static function dbaFromFile( ?array $only = null ): array
    {
        $schema = null;
        $file = self::dbaPath();
        if ( is_file( $file ) )
            include $file;
        if ( !is_array( $schema ) )
            return self::dba( $only );
        if ( $only !== null )
            $schema = array_intersect_key( $schema, array_flip( array_merge( $only, array( '_info' ) ) ) );
        return $schema;
    }

    /** @return string[] the CREATE TABLE and CREATE INDEX statements of one table, from tron's own generator */
    public static function createStatements( string $table, string $driver ): array
    {
        if ( !self::supports( $driver ) )
            throw new tronDbException( "tron's own statements cover mysql, pgsql and sqlite; the engine '$driver' gets its tables from the kernel's schema layer (share/db_schema.dba)" );
        $def = self::allTables()[$table];
        $cols = array();
        foreach ( $def['columns'] as $name => $type )
            $cols[] = '  ' . $name . ' ' . self::columnType( $type, $driver );
        $tail = $driver === 'mysql' ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4' : '';
        $out = array( 'CREATE TABLE ' . $table . " (\n" . implode( ",\n", $cols ) . "\n)" . $tail );
        foreach ( (array)( $def['unique'] ?? array() ) as $idx => $icols )
            $out[] = 'CREATE UNIQUE INDEX ' . $idx . ' ON ' . $table . ' (' . implode( ', ', $icols ) . ')';
        foreach ( (array)( $def['index'] ?? array() ) as $idx => $icols )
            $out[] = 'CREATE INDEX ' . $idx . ' ON ' . $table . ' (' . implode( ', ', $icols ) . ')';
        return $out;
    }

    /** The whole schema as one SQL text from tron's own generator (php bin/php/tron-schema.php mysql|pgsql|sqlite). */
    public static function sql( string $driver ): string
    {
        $s = "-- tron " . tronVersion::VERSION . " schema for $driver. Generated from tronSchema::tables(); do not edit by hand.\n"
            . "-- " . tronVersion::NOTICE . " " . tronVersion::LICENSE . "\n";
        foreach ( array_keys( self::allTables() ) as $table )
        {
            $s .= "\n";
            foreach ( self::createStatements( $table, $driver ) as $st )
                $s .= $st . ";\n";
        }
        return $s;
    }

    /**
     * The statements (or, on a document database, the description) that install() would run for the missing tables.
     * @return string[]
     */
    public static function plan( tronDb $db, ?array $only = null ): array
    {
        $missing = self::missingOf( $db, $only === null ? array_keys( self::allTables() ) : $only );
        if ( !$missing )
            return array();
        if ( $db instanceof tronDbSchemaCreator && $db->hasSchemaHandler() )
            return $db->schemaStatements( self::dbaFromFile( $missing ) );
        $out = array();
        foreach ( $missing as $t )
            $out = array_merge( $out, self::createStatements( $t, $db->driver() ) );
        return $out;
    }

    /**
     * Creates the tables that do not exist yet. Returns table => 'created' or 'present'.
     *
     * On an installation the kernel's schema layer does it: the schema handler of the engine (MySQL, MariaDB,
     * PostgreSQL, SQLite, Oracle, SQL Server, MongoDB and every other engine with a handler in dbschema.ini) creates
     * share/db_schema.dba's tables. Without one (the test suite's PDO connections) tron's own statements do.
     * @param string[]|null $only limit to these tables (default: every table, the skill store's included)
     */
    public static function install( tronDb $db, ?array $only = null ): array
    {
        $tables = $only === null ? array_keys( self::allTables() ) : array_values( array_intersect( array_keys( self::allTables() ), $only ) );
        $missing = self::missingOf( $db, $tables );
        $report = array();
        foreach ( $tables as $t )
            $report[$t] = in_array( $t, $missing, true ) ? 'created' : 'present';
        if ( !$missing )
            return $report;
        if ( $db instanceof tronDbSchemaCreator && $db->hasSchemaHandler() )
            $db->createTables( self::dbaFromFile( $missing ) );
        else if ( self::supports( $db->driver() ) )
        {
            foreach ( $missing as $t )
            {
                foreach ( self::createStatements( $t, $db->driver() ) as $st )
                    $db->execute( $st );
            }
        }
        else
            throw new tronDbException( "No schema handler for the engine '" . $db->driver() . "': add it to dbschema.ini [SchemaSettings] SchemaHandlerClasses (the kernel's schema layer creates share/db_schema.dba)" );
        $still = self::missingOf( $db, $missing );
        if ( $still )
            throw new tronDbException( 'The schema layer reported success, but these tables are still missing: ' . implode( ', ', $still ) );
        return $report;
    }

    /** @return string[] core tables that are missing (the skill store creates its own on first use) */
    public static function missing( tronDb $db ): array
    {
        return self::missingOf( $db, array_keys( self::tables() ) );
    }

    /** @return string[] */
    private static function missingOf( tronDb $db, array $tables ): array
    {
        $m = array();
        foreach ( $tables as $table )
        {
            if ( !$db->tableExists( $table ) )
                $m[] = $table;
        }
        return $m;
    }

    private static function dbaField( string $type ): array
    {
        if ( $type === 'serial' )
            return array( 'type' => 'auto_increment', 'default' => false );
        if ( $type === 'int' )
            return array( 'length' => 11, 'type' => 'int', 'not_null' => '1', 'default' => 0 );
        if ( $type === 'bigint' )
            return array( 'length' => 20, 'type' => 'bigint', 'not_null' => '1', 'default' => 0 );
        if ( $type === 'text' )
            return array( 'type' => 'longtext', 'default' => null );
        if ( strpos( $type, 'string:' ) === 0 )
            return array( 'length' => (int)substr( $type, 7 ), 'type' => 'varchar', 'not_null' => '1', 'default' => '' );
        throw new tronDbException( "Unknown column type $type" );
    }

    private static function columnType( string $type, string $driver ): string
    {
        if ( $type === 'serial' )
        {
            switch ( $driver )
            {
                case 'mysql': return 'INT NOT NULL AUTO_INCREMENT PRIMARY KEY';
                case 'pgsql': return 'SERIAL PRIMARY KEY';
                default:      return 'INTEGER PRIMARY KEY AUTOINCREMENT';
            }
        }
        if ( $type === 'int' )
            return ( $driver === 'mysql' ? 'INT' : 'INTEGER' ) . ' NOT NULL DEFAULT 0';
        if ( $type === 'bigint' )
            return ( $driver === 'sqlite' ? 'INTEGER' : 'BIGINT' ) . ' NOT NULL DEFAULT 0';
        if ( $type === 'text' )
            return $driver === 'mysql' ? 'MEDIUMTEXT' : 'TEXT';
        if ( strpos( $type, 'string:' ) === 0 )
            return 'VARCHAR(' . (int)substr( $type, 7 ) . ") NOT NULL DEFAULT ''";
        throw new tronDbException( "Unknown column type $type" );
    }
}
