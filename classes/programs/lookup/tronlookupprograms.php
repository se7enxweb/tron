<?php
/**
 * @copyright Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package tron
 */

/**
 * What the programs "seo" and "translation" share: their source (the environment service "lookup.source", else the
 * kernel's), the schemas of a cursor page, and the gate (content/read, limited is fine: every node is checked
 * against the kernel's read check for the calling user).
 */
final class tronLookupPrograms
{
    const POLICY = array( 'content', 'read' );

    /** @return tronLookupSource|null */
    public static function source( tronEnvironment $env )
    {
        if ( $env->has( 'lookup.source' ) )
        {
            $s = $env->get( 'lookup.source' );
            return $s instanceof tronLookupSource ? $s : null;
        }
        if ( class_exists( 'eZDB' ) && class_exists( 'eZContentObjectTreeNode' ) )
        {
            $s = new tronLookupKernelSource();
            $env->set( 'lookup.source', $s );
            return $s;
        }
        return null;
    }

    public static function unavailable( tronRegistry $registry, $source, array $tools ): bool
    {
        if ( $source instanceof tronLookupSource && $source->available() )
            return false;
        foreach ( $tools as $t )
            $registry->unavailable( $t, $source instanceof tronLookupSource ? $source->reason() : 'needs the Exponential kernel or a lookup source' );
        return true;
    }

    public static function scopeProperties(): array
    {
        return array(
            'subtree_node_id' => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 2147483647, 'default' => 2, 'description' => 'Look under this node (itself included); default 2, the content top.' ),
            'classes' => array( 'type' => 'array', 'maxItems' => 50, 'items' => array( 'type' => 'string', 'pattern' => '^[a-z0-9_]{1,100}$' ), 'description' => 'Only objects of these class identifiers.' ),
            'limit' => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 200, 'default' => 50 ),
            'offset' => array( 'type' => 'integer', 'minimum' => 0, 'maximum' => 10000000, 'default' => 0, 'description' => 'The next_offset of the previous page; 0 to start.' ),
        );
    }

    public static function pageSchema( array $item, array $extra = array() ): array
    {
        return array( 'type' => 'object', 'required' => array( 'items', 'next_offset', 'scanned' ), 'properties' => array(
            'items' => array( 'type' => 'array', 'items' => $item ), 'next_offset' => array( 'type' => array( 'integer', 'null' ) ),
            'scanned' => array( 'type' => 'integer' ) ) + $extra );
    }

    /** The subtree must be one the caller may read: an unreadable node answers like a missing one. */
    public static function checkScope( tronLookupSource $s, array $a, int $userId ): void
    {
        if ( !$s->canReadNode( (int)$a['subtree_node_id'], $userId ) )
            throw new tronToolError( "There is no node {$a['subtree_node_id']}" );
    }
}
