<?php
/**
 * @copyright Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package tron
 */

/**
 * A connection that creates tables through the kernel's schema layer (eZDbSchema and the handler of its engine), so
 * share/db_schema.dba installs on every engine the kernel has a handler for. tronDbKernel implements it.
 */
interface tronDbSchemaCreator
{
    /** Whether the engine has a schema handler (dbschema.ini [SchemaSettings] SchemaHandlerClasses). */
    public function hasSchemaHandler(): bool;

    /** Creates the tables of an engine-neutral schema (eZDbSchema's array format, _info format generic). */
    public function createTables( array $schema ): void;

    /** @return string[] the statements the handler would run for that schema (a description on a document database) */
    public function schemaStatements( array $schema ): array;
}
