<?php
/**
 * @copyright Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package tron
 */

/**
 * Content in an array for the lookup tests: nodes (list of array( node_id, object_id, name, class, path, languages,
 * main_language, fields => identifier => array( datatype, values => locale => stored ) )) in tree order, languages
 * (list of array( id, locale, name )) and read grants (user id => '*' or a list of subtree node ids).
 */
final class tronLookupArraySource implements tronLookupSource
{
    const SCAN = 2000;

    /** @var array */ private $nodes;
    /** @var array */ private $languages;
    /** @var array */ private $read;

    public function __construct( array $nodes, array $languages, array $read )
    {
        $this->nodes = array_values( $nodes );
        $this->languages = $languages;
        $this->read = $read;
    }

    public function available(): bool
    {
        return true;
    }

    public function reason(): string
    {
        return '';
    }

    public function languages(): array
    {
        $out = array();
        foreach ( $this->languages as $l )
        {
            $n = 0;
            foreach ( $this->nodes as $x )
                $n += (int)in_array( $l['locale'], $x['languages'], true );
            $out[] = $l + array( 'objects' => $n );
        }
        return $out;
    }

    public function canReadNode( int $nodeId, int $userId ): bool
    {
        foreach ( $this->nodes as $x )
            if ( (int)$x['node_id'] === $nodeId )
                return $this->may( $x['path'], $userId );
        return false;
    }

    public function missingTranslation( string $locale, int $subtreeNodeId, array $classes, int $limit, int $offset, int $userId ): array
    {
        if ( !in_array( $locale, array_column( $this->languages, 'locale' ), true ) )
            throw new tronToolError( "There is no language $locale here" );
        $rows = array_values( array_filter( $this->scope( $subtreeNodeId, $classes ), function ( $x ) use ( $locale ) { return !in_array( $locale, $x['languages'], true ); } ) );
        return $this->page( $rows, $limit, $offset, $userId, function ( $x ) {
            return array( array( 'node_id' => $x['node_id'], 'object_id' => $x['object_id'], 'name' => $x['name'], 'class' => $x['class'],
                                 'languages' => $x['languages'], 'main_language' => $x['main_language'] ) );
        } ) + array();
    }

    public function missingMetaTitle( array $identifiers, array $datatypes, int $subtreeNodeId, array $classes, ?string $locale, int $limit, int $offset, int $userId ): array
    {
        $fields = array();
        $rows = array();
        foreach ( $this->scope( $subtreeNodeId, $classes ) as $x )
            foreach ( $x['fields'] as $f => $d )
                if ( in_array( $f, $identifiers, true ) || in_array( $d['datatype'], $datatypes, true ) )
                {
                    $fields[$x['class'] . '.' . $f] = true;
                    foreach ( $d['values'] as $lang => $stored )
                        if ( $locale === null || $locale === $lang )
                            $rows[] = array( 'x' => $x, 'field' => $f, 'datatype' => $d['datatype'], 'language' => $lang, 'stored' => $stored );
                }
        $r = $this->page( $rows, $limit, $offset, $userId, function ( $row ) {
            if ( !tronLookupEmpty::metaTitle( $row['datatype'], $row['stored'] ) )
                return array();
            $x = $row['x'];
            return array( array( 'node_id' => $x['node_id'], 'object_id' => $x['object_id'], 'name' => $x['name'], 'class' => $x['class'],
                                 'field' => $row['field'], 'language' => $row['language'] ) );
        } );
        ksort( $fields );
        return $r + array( 'fields' => array_keys( $fields ) );
    }

    private function page( array $rows, int $limit, int $offset, int $userId, callable $emit ): array
    {
        $slice = array_slice( $rows, $offset, self::SCAN );
        $items = array();
        $scanned = 0;
        foreach ( $slice as $row )
        {
            $scanned++;
            $path = isset( $row['x'] ) ? $row['x']['path'] : $row['path'];
            if ( !$this->may( $path, $userId ) )
                continue;
            foreach ( $emit( $row ) as $item )
                $items[] = $item;
            if ( count( $items ) >= $limit )
                break;
        }
        $more = count( $items ) >= $limit ? $scanned < count( $slice ) || count( $slice ) >= self::SCAN : count( $slice ) >= self::SCAN;
        return array( 'items' => $items, 'scanned' => $scanned, 'next_offset' => $more ? $offset + $scanned : null );
    }

    private function scope( int $subtreeNodeId, array $classes ): array
    {
        $root = null;
        foreach ( $this->nodes as $x )
            if ( (int)$x['node_id'] === $subtreeNodeId )
                $root = $x;
        if ( !$root )
            throw new tronToolError( "There is no node $subtreeNodeId" );
        return array_values( array_filter( $this->nodes, function ( $x ) use ( $root, $classes ) {
            return strpos( $x['path'], $root['path'] ) === 0 && ( !$classes || in_array( $x['class'], $classes, true ) );
        } ) );
    }

    private function may( string $path, int $userId ): bool
    {
        $g = $this->read[$userId] ?? array();
        if ( $g === '*' )
            return true;
        foreach ( (array)$g as $sub )
            if ( strpos( $path, '/' . (int)$sub . '/' ) !== false )
                return true;
        return false;
    }
}
