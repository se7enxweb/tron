<?php
/**
 * @copyright Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package tron
 */

/**
 * Where the class write tools work: the installation's kernel (tronClassEditKernelSource), or an array in tests
 * (tronClassEditArraySource). Like the class editor, every change goes to the class's draft (its temporary version);
 * publish() makes the draft the defined class.
 *
 * A class is array( id, identifier, name, groups (names), is_container, always_available, object_name_pattern,
 * url_alias_pattern, modifier_id, modified, attributes ), attributes a list of array( id, identifier, name, datatype,
 * required, searchable, translatable, information_collector, category, description, placement ) in placement order.
 */
interface tronClassEditSource
{
    const FLAGS = array( 'required', 'searchable', 'translatable', 'information_collector' );

    public function available(): bool;

    public function reason(): string;

    /** array( id, identifier, defined => class|null, draft => class|null ) by identifier or id, or null. */
    public function find( string $ref ): ?array;

    /** The class groups: list of array( id, name ). */
    public function groups(): array;

    /** The datatypes a field can have. */
    public function datatypes(): array;

    /** The installation's languages, the default first. */
    public function languages(): array;

    public function objectCount( int $classId ): int;

    /** Seconds another user's class draft stays locked ([ClassSettings] DraftTimeout). */
    public function lockTimeout(): int;

    /** Whether a defined class other than $exceptId has this identifier. */
    public function identifierTaken( string $identifier, int $exceptId ): bool;

    /** A new class as a draft: $s has identifier, name, group_id, language and the class settings. */
    public function create( array $s, int $userId ): array;

    /** A draft copied from the defined class. */
    public function draftFrom( int $classId, int $userId ): array;

    public function addField( int $classId, array $f, string $language, int $userId ): array;

    public function updateField( int $classId, string $identifier, array $changes, string $language, int $userId ): array;

    public function removeField( int $classId, string $identifier, int $userId ): array;

    /** Makes the draft the defined class (objects of the class get new fields, lose removed ones). Returns it. */
    public function publish( int $classId, int $userId ): array;

    public function discard( int $classId, int $userId ): void;
}
