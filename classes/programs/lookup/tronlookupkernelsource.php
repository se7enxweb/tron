<?php
/**
 * @copyright Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package tron
 */

/**
 * Lookups through the installation's database (main locations of published objects, the current version's fields)
 * and the kernel's own read check per node for the calling user. Portable SQL through eZDB (joins, LIKE on the path,
 * the language mask test with the driver's bitAnd(), the window through arrayQuery's limit and offset), which every
 * engine the kernel drives answers: MySQL, MariaDB, PostgreSQL, SQLite, Oracle, SQL Server, and MongoDB, whose
 * driver translates the joins and the bit test into aggregation pipelines.
 */
final class tronLookupKernelSource implements tronLookupSource
{
    const SCAN = 2000;

    public function available(): bool
    {
        return class_exists( 'eZDB' ) && class_exists( 'eZContentLanguage' );
    }

    public function reason(): string
    {
        return $this->available() ? '' : 'needs the Exponential kernel';
    }

    public function languages(): array
    {
        $db = eZDB::instance();
        $out = array();
        $top = eZContentLanguage::topPriorityLanguage();
        foreach ( (array)eZContentLanguage::fetchList() as $l )
        {
            $id = (int)$l->attribute( 'id' );
            $rows = $db->arrayQuery( 'SELECT COUNT(*) AS n FROM ezcontentobject WHERE status = 1 AND ' . $db->bitAnd( 'language_mask', $id ) . ' > 0' );
            $row = array( 'id' => $id, 'locale' => (string)$l->attribute( 'locale' ), 'name' => (string)$l->attribute( 'name' ), 'objects' => (int)( $rows[0]['n'] ?? 0 ) );
            if ( $top && (int)$top->attribute( 'id' ) === $id )
                array_unshift( $out, $row );
            else
                $out[] = $row;
        }
        return $out;
    }

    public function canReadNode( int $nodeId, int $userId ): bool
    {
        $n = $nodeId > 0 ? eZContentObjectTreeNode::fetch( $nodeId ) : null;
        if ( !$n instanceof eZContentObjectTreeNode )
            return false;
        $r = $n->checkAccess( 'read', false, false, false, false, $userId );
        return !is_array( $r ) && (int)$r === 1;
    }

    public function missingTranslation( string $locale, int $subtreeNodeId, array $classes, int $limit, int $offset, int $userId ): array
    {
        $lang = eZContentLanguage::fetchByLocale( $locale );
        if ( !$lang instanceof eZContentLanguage )
            throw new tronToolError( "There is no language $locale here" );
        $db = eZDB::instance();
        $where = $this->scope( $subtreeNodeId, $classes ) . ' AND ' . $db->bitAnd( 'o.language_mask', (int)$lang->attribute( 'id' ) ) . ' = 0';
        $rows = $db->arrayQuery( 'SELECT t.node_id, o.id AS object_id, o.name, c.identifier AS class, o.language_mask, o.initial_language_id
            FROM ezcontentobject_tree t JOIN ezcontentobject o ON o.id = t.contentobject_id
            JOIN ezcontentclass c ON c.id = o.contentclass_id AND c.version = 0
            WHERE ' . $where . ' ORDER BY t.path_string, t.node_id', array( 'limit' => self::SCAN, 'offset' => $offset ) );
        $items = array();
        $scanned = 0;
        foreach ( $rows as $r )
        {
            $scanned++;
            if ( !$this->canReadNode( (int)$r['node_id'], $userId ) )
                continue;
            $langs = array();
            foreach ( (array)eZContentLanguage::decodeLanguageMask( (int)$r['language_mask'], true )['language_list'] as $l )
                $langs[] = is_object( $l ) ? (string)$l->attribute( 'locale' ) : (string)$l;
            $main = eZContentLanguage::fetch( (int)$r['initial_language_id'] );
            $items[] = array( 'node_id' => (int)$r['node_id'], 'object_id' => (int)$r['object_id'], 'name' => (string)$r['name'], 'class' => (string)$r['class'],
                              'languages' => $langs, 'main_language' => $main ? (string)$main->attribute( 'locale' ) : '' );
            if ( count( $items ) >= $limit )
                break;
        }
        $more = count( $items ) >= $limit ? $scanned < count( $rows ) || count( $rows ) >= self::SCAN : count( $rows ) >= self::SCAN;
        return array( 'items' => $items, 'scanned' => $scanned, 'next_offset' => $more ? $offset + $scanned : null );
    }

    public function missingMetaTitle( array $identifiers, array $datatypes, int $subtreeNodeId, array $classes, ?string $locale, int $limit, int $offset, int $userId ): array
    {
        $db = eZDB::instance();
        $conds = array();
        if ( $identifiers )
            $conds[] = 'ca.identifier IN (' . implode( ',', array_map( function ( $s ) use ( $db ) { return "'" . $db->escapeString( $s ) . "'"; }, $identifiers ) ) . ')';
        if ( $datatypes )
            $conds[] = 'ca.data_type_string IN (' . implode( ',', array_map( function ( $s ) use ( $db ) { return "'" . $db->escapeString( $s ) . "'"; }, $datatypes ) ) . ')';
        if ( !$conds )
            return array( 'items' => array(), 'scanned' => 0, 'next_offset' => null, 'fields' => array() );
        $fields = array();
        foreach ( $db->arrayQuery( 'SELECT c.identifier AS class, ca.identifier AS field FROM ezcontentclass_attribute ca
                                    JOIN ezcontentclass c ON c.id = ca.contentclass_id AND c.version = 0
                                    WHERE ca.version = 0 AND (' . implode( ' OR ', $conds ) . ') ORDER BY c.identifier, ca.identifier' ) as $r )
            if ( !$classes || in_array( (string)$r['class'], $classes, true ) )
                $fields[] = $r['class'] . '.' . $r['field'];
        $where = $this->scope( $subtreeNodeId, $classes ) . ' AND ca.version = 0 AND (' . implode( ' OR ', $conds ) . ')';
        if ( $locale !== null )
            $where .= " AND a.language_code = '" . $db->escapeString( $locale ) . "'";
        $rows = $db->arrayQuery( 'SELECT t.node_id, o.id AS object_id, o.name, c.identifier AS class, ca.identifier AS field, ca.data_type_string AS datatype,
                                         a.language_code, a.data_text
            FROM ezcontentobject_tree t JOIN ezcontentobject o ON o.id = t.contentobject_id
            JOIN ezcontentclass c ON c.id = o.contentclass_id AND c.version = 0
            JOIN ezcontentobject_attribute a ON a.contentobject_id = o.id AND a.version = o.current_version
            JOIN ezcontentclass_attribute ca ON ca.id = a.contentclassattribute_id
            WHERE ' . $where . ' ORDER BY t.path_string, t.node_id, ca.identifier, a.language_code', array( 'limit' => self::SCAN, 'offset' => $offset ) );
        $items = array();
        $scanned = 0;
        $readable = array();
        foreach ( $rows as $r )
        {
            $scanned++;
            if ( !tronLookupEmpty::metaTitle( (string)$r['datatype'], $r['data_text'] ) )
                continue;
            $nid = (int)$r['node_id'];
            if ( !isset( $readable[$nid] ) )
                $readable[$nid] = $this->canReadNode( $nid, $userId );
            if ( !$readable[$nid] )
                continue;
            $items[] = array( 'node_id' => $nid, 'object_id' => (int)$r['object_id'], 'name' => (string)$r['name'], 'class' => (string)$r['class'],
                              'field' => (string)$r['field'], 'language' => (string)$r['language_code'] );
            if ( count( $items ) >= $limit )
                break;
        }
        $more = count( $items ) >= $limit ? $scanned < count( $rows ) || count( $rows ) >= self::SCAN : count( $rows ) >= self::SCAN;
        return array( 'items' => $items, 'scanned' => $scanned, 'next_offset' => $more ? $offset + $scanned : null, 'fields' => $fields );
    }

    /** Main locations of published objects under the node (the node itself included), of the classes if given. */
    private function scope( int $subtreeNodeId, array $classes ): string
    {
        $db = eZDB::instance();
        $n = eZContentObjectTreeNode::fetch( $subtreeNodeId );
        if ( !$n instanceof eZContentObjectTreeNode )
            throw new tronToolError( "There is no node $subtreeNodeId" );
        $w = "t.path_string LIKE '" . $db->escapeString( (string)$n->attribute( 'path_string' ) ) . "%' AND t.node_id = t.main_node_id AND o.status = 1";
        if ( $classes )
            $w .= ' AND c.identifier IN (' . implode( ',', array_map( function ( $s ) use ( $db ) { return "'" . $db->escapeString( $s ) . "'"; }, $classes ) ) . ')';
        return $w;
    }
}
