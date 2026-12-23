<?php
/**
 * @copyright Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package tron
 */

/**
 * Where the programs "seo" and "translation" look content up: the installation's kernel (tronLookupKernelSource), or
 * an array in tests (tronLookupArraySource). Lookups page through candidates in tree order with a cursor: offset
 * counts candidates, not results, because results the calling user may not read are left out after the scan.
 * Each answer gives next_offset (null at the end).
 */
interface tronLookupSource
{
    public function available(): bool;

    public function reason(): string;

    /** The languages: list of array( id, locale, name, objects ), the default first. */
    public function languages(): array;

    /** Whether the node is there and the user may read it. */
    public function canReadNode( int $nodeId, int $userId ): bool;

    /**
     * Published objects under the node (main locations) without a translation in $locale.
     * @return array( 'items' => list of array( node_id, object_id, name, class, languages, main_language ), 'next_offset' => int|null, 'scanned' => int )
     */
    public function missingTranslation( string $locale, int $subtreeNodeId, array $classes, int $limit, int $offset, int $userId ): array;

    /**
     * Published objects under the node (main locations) whose meta title field is empty: fields by identifier
     * ($identifiers) or datatype ($datatypes); $locale null: every translation.
     * @return array( 'items' => list of array( node_id, object_id, name, class, field, language ), 'next_offset' => int|null, 'scanned' => int,
     *                'fields' => list of "class.field" checked )
     */
    public function missingMetaTitle( array $identifiers, array $datatypes, int $subtreeNodeId, array $classes, ?string $locale, int $limit, int $offset, int $userId ): array;
}
