<?php
/**
 * @copyright Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package tron
 */

/**
 * A user tree in an array, for tests: groups (node_id => array( id, node_id, parent_node_id, name, path )), users
 * (id => array( id, node_id, parent_node_id, login, name, email, enabled, created, last_visit, path, password_hash ))
 * and read grants (user id => '*' or a list of subtree node ids). The password_hash is there to prove no answer
 * carries it.
 */
final class tronUserArraySource implements tronUserSource
{
    /** @var array */ private $groups = array();
    /** @var array */ private $users = array();
    /** @var array */ private $read;

    public function __construct( array $groups, array $users, array $read )
    {
        foreach ( $groups as $g )
            $this->groups[(int)$g['node_id']] = $g;
        foreach ( $users as $u )
            $this->users[(int)$u['id']] = $u;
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

    public function rootNodeId(): int
    {
        return 5;
    }

    public function group( int $nodeId, int $userId ): ?array
    {
        return isset( $this->groups[$nodeId] ) && $this->may( $this->groups[$nodeId]['path'], $userId ) ? $this->groupRow( $this->groups[$nodeId], $userId ) : null;
    }

    public function groups( int $parentNodeId, bool $subtree, int $limit, int $offset, int $userId ): array
    {
        $out = array();
        foreach ( $this->groups as $g )
            if ( $this->under( $g, $parentNodeId, $subtree ) && $this->may( $g['path'], $userId ) )
                $out[] = $this->groupRow( $g, $userId );
        return array( 'total' => count( $out ), 'items' => array_slice( $out, $offset, $limit ) );
    }

    public function users( int $groupNodeId, bool $subtree, ?bool $enabled, int $limit, int $offset, int $userId ): array
    {
        $out = array();
        foreach ( $this->users as $u )
            if ( $this->under( $u, $groupNodeId, $subtree ) && $this->may( $u['path'], $userId ) && ( $enabled === null || (bool)$u['enabled'] === $enabled ) )
                $out[] = $this->userRow( $u );
        usort( $out, function ( $a, $b ) { return strcmp( $a['name'], $b['name'] ) ?: $a['id'] <=> $b['id']; } );
        return array( 'total' => count( $out ), 'items' => array_slice( $out, $offset, $limit ) );
    }

    public function user( ?int $id, ?string $login, int $userId ): ?array
    {
        foreach ( $this->users as $u )
            if ( ( $id !== null && (int)$u['id'] === $id ) || ( $login !== null && strcasecmp( (string)$u['login'], $login ) === 0 ) )
                return $this->may( $u['path'], $userId ) ? $this->userRow( $u ) : null;
        return null;
    }

    private function groupRow( array $g, int $userId ): array
    {
        $groups = $users = 0;
        foreach ( $this->groups as $x )
            $groups += (int)( (int)$x['parent_node_id'] === (int)$g['node_id'] && $this->may( $x['path'], $userId ) );
        foreach ( $this->users as $x )
            $users += (int)( (int)$x['parent_node_id'] === (int)$g['node_id'] && $this->may( $x['path'], $userId ) );
        return array( 'id' => (int)$g['id'], 'node_id' => (int)$g['node_id'], 'parent_node_id' => (int)$g['parent_node_id'], 'name' => (string)$g['name'],
                      'groups' => $groups, 'users' => $users );
    }

    private function userRow( array $u ): array
    {
        $g = $this->groups[(int)$u['parent_node_id']] ?? null;
        $row = $u;
        unset( $row['password_hash'], $row['path'] );
        $row['groups'] = $g ? array( array( 'id' => (int)$g['id'], 'name' => (string)$g['name'] ) ) : array();
        return $row;
    }

    private function under( array $x, int $nodeId, bool $subtree ): bool
    {
        return $subtree ? strpos( (string)$x['path'], '/' . $nodeId . '/' ) !== false && (int)$x['node_id'] !== $nodeId : (int)$x['parent_node_id'] === $nodeId;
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
