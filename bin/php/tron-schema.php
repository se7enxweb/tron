#!/usr/bin/env php
<?php
/**
 * tron's engine-neutral schema (share/db_schema.dba), without an installation:
 *
 *   php bin/php/tron-schema.php --write                (re)write share/db_schema.dba from tronSchema::tables()
 *   php bin/php/tron-schema.php --check                PASS when the file equals tronSchema, FAIL otherwise
 *   php bin/php/tron-schema.php mysql|pgsql|sqlite     print tron's own CREATE statements for one engine
 *
 * On an installation `php extension/tron/bin/php/tron.php install` creates the tables through the kernel's schema
 * layer, on every engine it has a handler for (MySQL, MariaDB, PostgreSQL, SQLite, Oracle, SQL Server, MongoDB ...);
 * `tron.php install --dry-run` prints what that engine's handler would run.
 *
 * @copyright Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package tron
 */

require_once dirname( __DIR__, 2 ) . '/autoload.php';

$arg = $argv[1] ?? '';

if ( tronSchema::supports( $arg ) )
{
    echo tronSchema::sql( $arg );
    exit( 0 );
}
if ( $arg === '--write' || $arg === '--check' )
{
    $file = tronSchema::dbaPath();
    $text = tronSchema::dbaText();
    if ( (string)@file_get_contents( $file ) === $text )
    {
        echo "PASS\n";
        exit( 0 );
    }
    if ( $arg === '--check' )
    {
        fwrite( STDERR, "FAIL: stale: $file (php bin/php/tron-schema.php --write)\n" );
        exit( 1 );
    }
    if ( !is_dir( dirname( $file ) ) )
        mkdir( dirname( $file ), 0775, true );
    file_put_contents( $file, $text );
    echo "wrote $file\nPASS\n";
    exit( 0 );
}
fwrite( STDERR, "usage: tron-schema.php --write|--check|mysql|pgsql|sqlite\n" );
exit( 2 );
