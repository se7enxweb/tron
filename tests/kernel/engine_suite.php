<?php
/**
 * tron on a database engine through the kernel: installs share/db_schema.dba with the kernel's schema layer, checks
 * that a second install changes nothing, then runs tron's whole test suite with every test's database on that
 * engine (tronDbKernel over the kernel's driver) instead of SQLite in memory.
 *
 *   TRON_ENGINE_IMPL=mongodb TRON_ENGINE_SERVER=127.0.0.1 TRON_ENGINE_PORT=27017 TRON_ENGINE_DATABASE=tron_test \
 *   TRON_ENGINE_USER= TRON_ENGINE_PASSWORD= TRON_ENGINE_SCRATCH=1 [TRON_ENGINE_FILTER=Centre] \
 *     php bin/php/ezexec.php extension/tron/tests/kernel/engine_suite.php --allow-root-user
 *
 * TRON_ENGINE_IMPL is the kernel's implementation alias: mysqli (MySQL, MariaDB), postgresql, sqlite3, oracle
 * (extension/ezoracle active), sqlserver, mongodb, or any other with a driver and a schema handler. Oracle takes the
 * connect string (host:port/service) as TRON_ENGINE_DATABASE.
 *
 * The database is a scratch one: tron's tables in it are dropped and created again, over and over. The run refuses
 * without TRON_ENGINE_SCRATCH=1, and refuses the installation's own database. Prints PASS/FAIL per test and exits 1
 * on any failure.
 *
 * @copyright Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package tron
 */

// tron's classes from this checkout, before the kernel's autoload array (which may name another copy of tron)
require_once dirname( __DIR__, 2 ) . '/autoload.php';
spl_autoload_unregister( array( 'tronAutoload', 'load' ) );
spl_autoload_register( array( 'tronAutoload', 'load' ), true, true );

$env = function ( string $k, string $default = '' ): string { $v = getenv( $k ); return $v === false ? $default : (string)$v; };

// The baseline (a process of its own, started below): the suite on SQLite in memory inside this installation; some
// tests are about running without an installation and cannot pass inside one, and a test that declares a class
// cannot run twice in one process
if ( $env( 'TRON_ENGINE_BASELINE_FILE' ) !== '' )
{
    require_once __DIR__ . '/../lib/testdb.php';
    $argv = array( 'run.php', $env( 'TRON_ENGINE_FILTER' ) );
    $GLOBALS['TRON_RUN_QUIET'] = true;
    $GLOBALS['TRON_RUN_RESULTS'] = array();
    require __DIR__ . '/../run.php';
    file_put_contents( $env( 'TRON_ENGINE_BASELINE_FILE' ), json_encode( $GLOBALS['TRON_RUN_RESULTS'] ) );
    return 1;
}

$impl = $env( 'TRON_ENGINE_IMPL' );
$params = array( 'server' => $env( 'TRON_ENGINE_SERVER', '127.0.0.1' ), 'port' => $env( 'TRON_ENGINE_PORT' ),
                 'user' => $env( 'TRON_ENGINE_USER' ), 'password' => $env( 'TRON_ENGINE_PASSWORD' ),
                 'database' => $env( 'TRON_ENGINE_DATABASE' ), 'use_defaults' => false, 'charset' => 'utf-8' );
if ( $env( 'TRON_ENGINE_SOCKET' ) !== '' )
    $params['socket'] = $env( 'TRON_ENGINE_SOCKET' );
if ( $impl === '' || $params['database'] === '' )
{
    fwrite( STDERR, "FAIL: set TRON_ENGINE_IMPL and TRON_ENGINE_DATABASE (see the header of this file)\n" );
    return 0;
}
if ( $env( 'TRON_ENGINE_SCRATCH' ) !== '1' )
{
    fwrite( STDERR, "FAIL: TRON_ENGINE_SCRATCH=1 is required: tron's tables in {$params['database']} are dropped and created again\n" );
    return 0;
}
$site = eZINI::instance( 'site.ini' );
if ( $params['database'] === (string)$site->variable( 'DatabaseSettings', 'Database' )
     && $params['server'] === (string)$site->variable( 'DatabaseSettings', 'Server' ) )
{
    fwrite( STDERR, "FAIL: {$params['database']} is this installation's own database; use a scratch one\n" );
    return 0;
}

$ezdb = eZDB::instance( $impl, $params, true );
if ( !$ezdb || !$ezdb->isConnected() )
{
    fwrite( STDERR, "FAIL: no connection to $impl {$params['server']}:{$params['port']}/{$params['database']}: "
                    . ( $ezdb ? get_class( $ezdb ) . ' ' . $ezdb->ErrorMessage : 'no handler' )
                    . '; handlers: ' . json_encode( $site->variable( 'DatabaseSettings', 'ImplementationAlias' ) )
                    . '; active extensions: ' . implode( ' ', eZExtension::activeExtensions() ) . "\n" );
    exit( 1 );
}
eZDB::setInstance( $ezdb );
$db = new tronDbKernel( $ezdb );
$driver = $db->driver();
$tables = array_keys( tronSchema::allTables() );

/** Drops tron's tables (scratch database only): the collection on MongoDB, table and sequence on Oracle. */
$drop = function ( array $list ) use ( $ezdb, $driver, $db )
{
    foreach ( $list as $t )
    {
        if ( $driver !== 'mongo' && !$db->tableExists( $t ) )
            continue;
        if ( $driver === 'mongo' )
        {
            $ezdb->getClient()->selectDatabase( $ezdb->DB )->dropCollection( $t );
            // the driver's id counter for the collection (ezsequence) starts again too, as a new table's would
            $ezdb->getClient()->selectDatabase( $ezdb->DB )->selectCollection( 'ezsequence' )->deleteOne( array( '_id' => "$t.id" ) );
            if ( property_exists( $ezdb, 'AutoIncrementFields' ) )
                $ezdb->AutoIncrementFields = array();
            continue;
        }
        $db->execute( 'DROP TABLE ' . $t . ( $driver === 'oracle' ? ' CASCADE CONSTRAINTS PURGE' : '' ) );
        // the schema layer's sequence for the id on PostgreSQL is a relation of its own: a new table counts from 1 again
        if ( $driver === 'pgsql' )
            $db->execute( 'DROP SEQUENCE IF EXISTS ' . $t . '_id_seq' );
        if ( $driver === 'oracle' && class_exists( 'eZOracleSchema' ) )
        {
            try { $db->execute( 'DROP SEQUENCE ' . eZOracleSchema::sequenceName( $t ) ); }
            catch ( tronDbException $e ) {}
        }
    }
};

$out = function ( string $s ) { echo $s, "\n"; };
$fails = 0;
$check = function ( bool $ok, string $what ) use ( &$fails, $out ) { if ( !$ok ) $fails++; $out( ( $ok ? 'PASS ' : 'FAIL ' ) . $what ); };

$t0 = microtime( true );
$drop( $tables );
$check( count( array_filter( $tables, array( $db, 'tableExists' ) ) ) === 0, "$driver: a clean start, no tron table left" );
$check( $db->hasSchemaHandler(), "$driver: the kernel has a schema handler (" . $db->capabilities()['schema_handler'] . ')' );
$first = tronSchema::install( $db );
$check( $first === array_fill_keys( $tables, 'created' ), "$driver: install creates every table of share/db_schema.dba (" . count( $tables ) . ')' );
$check( tronSchema::install( $db ) === array_fill_keys( $tables, 'present' ), "$driver: a second install changes nothing" );
$check( tronSchema::missing( $db ) === array() && tronSchema::plan( $db ) === array(), "$driver: nothing missing, nothing planned" );
// the unique index the schema layer made is enforced
$db->insert( 'tron_switch', array( 'kind' => 'tool', 'name' => 'x', 'enabled' => 0, 'changed' => 1, 'changed_by' => 1 ) );
$dup = false;
try { $db->insert( 'tron_switch', array( 'kind' => 'tool', 'name' => 'x', 'enabled' => 1, 'changed' => 2, 'changed_by' => 1 ) ); }
catch ( tronDbException $e ) { $dup = true; }
$check( $dup, "$driver: the unique index tron_switch_name refuses a second row" );
$cap = $db->capabilities();
$out( sprintf( 'engine %s, schema handler %s, transactions %s, install %.1f s', $cap['engine'], $cap['schema_handler'], $cap['transactions'], microtime( true ) - $t0 ) );

// Every test that passes on SQLite in memory (the baseline, in a process of its own) has to pass with its database on
// the engine: tron's tables empty for each test (the ones a test wrote to are dropped and created again).
require_once __DIR__ . '/../lib/testdb.php';
$baselineFile = tempnam( sys_get_temp_dir(), 'tron-baseline-' );
$tb = microtime( true );
$cmd = escapeshellarg( PHP_BINARY ) . ' bin/php/ezexec.php ' . escapeshellarg( __FILE__ ) . ' --allow-root-user';
$proc = proc_open( $cmd, array( 0 => array( 'file', '/dev/null', 'r' ), 1 => array( 'file', '/dev/null', 'w' ), 2 => array( 'file', '/dev/null', 'w' ) ), $pipes, getcwd(),
                   array_merge( getenv(), array( 'TRON_ENGINE_BASELINE_FILE' => $baselineFile ) ) );
proc_close( $proc );
$baseline = json_decode( (string)file_get_contents( $baselineFile ), true );
@unlink( $baselineFile );
if ( !is_array( $baseline ) || !$baseline )
{
    $out( 'FAIL: the baseline run on SQLite gave no results' );
    exit( 1 );
}
$out( sprintf( 'baseline on SQLite in memory: %d of %d tests pass, %.0f s', count( array_filter( $baseline ) ), count( $baseline ), microtime( true ) - $tb ) );
$argv = array( 'run.php', $env( 'TRON_ENGINE_FILTER' ) );
// The kernel's tables and those of the active extensions, empty, as in a fresh installation: inside an installation
// tron's kernel-aware parts read them (the user behind a session, classes, roles, layouts).
$kernelSchema = array();
$schemaFiles = array( eZSys::rootDir() . '/share/db_schema.dba' );
foreach ( eZExtension::activeExtensions() as $ext )
    if ( $ext !== 'tron' )
        $schemaFiles[] = eZSys::rootDir() . '/extension/' . $ext . '/share/db_schema.dba';
foreach ( $schemaFiles as $f )
{
    $part = is_readable( $f ) ? eZDbSchema::readArray( $f ) : null;
    if ( is_array( $part ) )
        $kernelSchema += $part;
}
$kernelTables = array();
if ( $kernelSchema )
{
    $tk = microtime( true );
    foreach ( $kernelSchema as $t => $def )
    {
        if ( $t === '_info' || in_array( $t, $tables, true ) || !is_array( $def ) )
            continue;
        if ( $driver === 'mongo' || !$db->tableExists( $t ) )
            $kernelTables[$t] = $def;
    }
    $drop( array_keys( $kernelTables ) );
    // one at a time: a table the engine's handler cannot make (on Oracle an index on a LOB column of some extension
    // tables) is left out and named; it is not one of tron's
    $refused = array();
    foreach ( $kernelTables as $t => $def )
    {
        try { $db->createTables( array( $t => $def, '_info' => array( 'format' => 'generic' ) ) ); }
        catch ( Throwable $e ) { $refused[] = $t; unset( $kernelTables[$t] ); }
    }
    $out( sprintf( "$driver: the kernel's and the active extensions' %d tables made empty, %.1f s", count( $kernelTables ), microtime( true ) - $tk )
          . ( $refused ? '; the handler could not make ' . implode( ', ', $refused ) : '' ) );
}

$GLOBALS['TRON_RUN_QUIET'] = true;

TronTestDb::$factory = function () use ( $db, $tables, $drop )
{
    $dirty = array();
    foreach ( $tables as $t )
    {
        $n = $db->select( 'SELECT COUNT(*) AS n FROM ' . $t );
        if ( (int)( $n[0]['n'] ?? 0 ) > 0 )
            $dirty[] = $t;
    }
    if ( $dirty )
    {
        $drop( $dirty );
        tronSchema::install( $db, $dirty );
    }
    // the kernel tables a test fills (TronAdminDataTest: the role tables) start empty again
    foreach ( array( 'ezrole', 'ezpolicy', 'ezpolicy_limitation' ) as $t )
    {
        if ( $db->tableExists( $t ) )
            $db->execute( 'DELETE FROM ' . $t . ' WHERE id > 0' );
    }
    return $db;
};
$GLOBALS['TRON_RUN_RESULTS'] = array();
$GLOBALS['TRON_RUN_MESSAGES'] = array();
$te = microtime( true );
require __DIR__ . '/../run.php';
$engine = $GLOBALS['TRON_RUN_RESULTS'];
$regressions = array();
foreach ( $baseline as $name => $ok )
{
    if ( $ok && empty( $engine[$name] ) )
        $regressions[] = $name;
}
$out( sprintf( 'on %s: %d of %d tests pass, %.0f s', $driver, count( array_filter( $engine ) ), count( $engine ), microtime( true ) - $te ) );
foreach ( $regressions as $name )
    $out( "FAIL $name passes on SQLite, not on $driver: " . substr( (string)( $GLOBALS['TRON_RUN_MESSAGES'][$name] ?? '' ), 0, 600 ) );
$check( !$regressions, "$driver: every test that passes on SQLite passes on $driver (" . count( array_filter( $baseline ) ) . ')' );

$drop( $tables );
$drop( array_keys( $kernelTables ) );
$out( $fails ? "FAIL: tron on $driver" : "PASS: tron on $driver, schema and suite" );
if ( $fails )
    exit( 1 );
return 1;
