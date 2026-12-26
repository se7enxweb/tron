<?php
/**
 * The database a test gets: an SQLite database in memory with tron's schema, or - when a runner on an installation
 * registered a factory (tests/kernel/engine_suite.php) - the installation's engine through the kernel, emptied of
 * tron's rows, so the same suite proves tron on MySQL, MariaDB, PostgreSQL, SQLite, Oracle, SQL Server and MongoDB.
 *
 * @copyright Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package tron
 */

if ( !class_exists( 'TronTestDb', false ) )
{
    final class TronTestDb
    {
        /** @var callable|null returns a tronDb with tron's tables present and empty */
        public static $factory = null;

        public static function fresh(): tronDb
        {
            return self::$factory ? call_user_func( self::$factory ) : tronDbPdo::sqliteMemory();
        }
    }
}
