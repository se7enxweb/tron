<?php
/**
 * @copyright Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package tron
 */

/**
 * Where the draft tools of the program "content" work: the installation's kernel (tronContentDraftKernelSource), or
 * an array in tests (tronContentDraftArraySource).
 *
 * A version is array( object_id, version, status, creator_id, language, name, class, published (whether the object
 * has a published version), current_version (the object's), modified, parent_node_ids, attributes ), attributes
 * being identifier => array( type, value (the datatype's string form, toString()), editable, required, options
 * (ezselection: the option names), multiple (ezselection) ). status is one of draft, published, pending, archived,
 * rejected, internal_draft, repeat, queued.
 */
interface tronContentDraftSource
{
    /** The datatypes the draft tools set (tronContentValues knows each one's input). */
    const EDITABLE = array( 'ezstring', 'eztext', 'ezxmltext', 'ezinteger', 'ezfloat', 'ezboolean', 'ezdate', 'ezdatetime',
                            'ezurl', 'ezemail', 'ezkeyword', 'ezselection', 'ezobjectrelation', 'ezobjectrelationlist' );

    public function available(): bool;

    public function reason(): string;

    /** The installation's languages (locales), the default first. */
    public function languages(): array;

    /** array( id, identifier, name, attributes => identifier => array( type, required, options, multiple ) ) or null. */
    public function classInfo( string $identifier ): ?array;

    /** array( node_id, object_id, name, class ) or null. */
    public function node( int $nodeId ): ?array;

    public function canReadNode( int $nodeId, int $userId ): bool;

    /** The kernel's content/create check of a class under a node in a language, for the user. */
    public function canCreate( int $parentNodeId, string $classIdentifier, string $language, int $userId ): bool;

    /** array( object_id, class, name, published, current_version, language, modified ) or null. */
    public function object( int $objectId ): ?array;

    public function canReadObject( int $objectId, int $userId ): bool;

    /** The kernel's content/edit check of the object in a language, for the user. */
    public function canEdit( int $objectId, string $language, int $userId ): bool;

    public function version( int $objectId, int $version ): ?array;

    /** A new object under the node, its first version a draft owned by the user. Returns that version. */
    public function createObject( int $parentNodeId, string $classIdentifier, string $language, int $userId ): array;

    /** A new draft version of an existing object in the language, owned by the user. Returns it. */
    public function createVersion( int $objectId, string $language, int $userId ): array;

    /** Sets attribute values (identifier => string form) on a draft. Returns the version afterwards. */
    public function setValues( int $objectId, int $version, array $values, int $userId ): array;

    /** Why publishing the object is refused for the user beyond content/edit (review hold), or null. */
    public function publishRefusal( int $objectId, int $userId ): ?string;

    /** Publishes a draft through the publish operation. array( status: published|deferred, node_id, message ). */
    public function publish( int $objectId, int $version, int $userId ): array;

    /** Removes a draft; an object without any published version goes with it. array( object_removed => bool ). */
    public function discard( int $objectId, int $version, int $userId ): array;

    /** The user's drafts, newest first: version arrays without attributes. */
    public function drafts( int $userId, ?int $objectId ): array;
}
