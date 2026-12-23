<?php
/**
 * @copyright Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package tron
 */

/**
 * Drafts in an array, for tests, behaving as the kernel does: a new object gets version 1 as a draft and no node
 * until it is published; a new version copies the current one; publishing archives the previous published version
 * and gives a new object its node under the parent; discarding the only version of a never published object removes
 * the object. Grants: user id => '*' or a list (read: object ids, create: parent node ids, edit: object ids);
 * $held objects refuse publishing to users without a publish grant.
 */
final class tronContentDraftArraySource implements tronContentDraftSource
{
    /** @var array */ public $objects = array();
    /** @var array */ public $nodes = array();
    /** @var array */ private $classes;
    /** @var array */ private $languages;
    /** @var array */ private $grants;
    /** @var array */ private $held;
    /** @var callable */ private $clock;
    /** @var int */ private $nextObject = 500;
    /** @var int */ private $nextNode = 900;
    /** @var string[] workflows that defer publishing, by class */ public $deferClasses = array();

    public function __construct( array $classes, array $nodes, array $objects, array $grants, array $languages = array( 'eng-GB', 'ger-DE' ), array $held = array(), ?callable $clock = null )
    {
        $this->classes = $classes;
        foreach ( $nodes as $n )
            $this->nodes[(int)$n['node_id']] = $n;
        foreach ( $objects as $o )
            $this->objects[(int)$o['object_id']] = $o;
        $this->grants = $grants + array( 'read' => array(), 'create' => array(), 'edit' => array(), 'publish' => array() );
        $this->languages = $languages;
        $this->held = $held;
        $this->clock = $clock ?: function () { return time(); };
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
        return $this->languages;
    }

    public function classInfo( string $identifier ): ?array
    {
        return $this->classes[$identifier] ?? null;
    }

    public function node( int $nodeId ): ?array
    {
        return $this->nodes[$nodeId] ?? null;
    }

    public function canReadNode( int $nodeId, int $userId ): bool
    {
        return isset( $this->nodes[$nodeId] ) && $this->canReadObject( (int)$this->nodes[$nodeId]['object_id'], $userId );
    }

    public function canCreate( int $parentNodeId, string $classIdentifier, string $language, int $userId ): bool
    {
        return isset( $this->nodes[$parentNodeId], $this->classes[$classIdentifier] ) && self::allows( $this->grants['create'][$userId] ?? array(), $parentNodeId );
    }

    public function object( int $objectId ): ?array
    {
        if ( !isset( $this->objects[$objectId] ) )
            return null;
        $o = $this->objects[$objectId];
        unset( $o['versions'] );
        return $o;
    }

    public function canReadObject( int $objectId, int $userId ): bool
    {
        return isset( $this->objects[$objectId] ) && self::allows( $this->grants['read'][$userId] ?? array(), $objectId );
    }

    public function canEdit( int $objectId, string $language, int $userId ): bool
    {
        return isset( $this->objects[$objectId] ) && self::allows( $this->grants['edit'][$userId] ?? array(), $objectId );
    }

    public function version( int $objectId, int $version ): ?array
    {
        $v = $this->objects[$objectId]['versions'][$version] ?? null;
        if ( !$v )
            return null;
        $o = $this->objects[$objectId];
        return $v + array( 'object_id' => $objectId, 'version' => $version, 'class' => $o['class'], 'published' => (bool)$o['published'],
                           'current_version' => (int)$o['current_version'], 'parent_node_ids' => $o['parent_node_ids'] ?? array() );
    }

    public function createObject( int $parentNodeId, string $classIdentifier, string $language, int $userId ): array
    {
        $id = $this->nextObject++;
        $attrs = array();
        foreach ( $this->classes[$classIdentifier]['attributes'] as $k => $x )
            $attrs[$k] = $x + array( 'value' => '', 'editable' => in_array( $x['type'], self::EDITABLE, true ) );
        $this->objects[$id] = array( 'object_id' => $id, 'class' => $classIdentifier, 'name' => '', 'published' => false, 'current_version' => 1,
                                     'language' => $language, 'modified' => 0, 'parent_node_ids' => array( $parentNodeId ),
                                     'versions' => array( 1 => array( 'status' => 'draft', 'creator_id' => $userId, 'language' => $language, 'name' => '',
                                                                      'modified' => $this->now(), 'attributes' => $attrs ) ) );
        // the object is readable and editable by its creator, as the Owner limitation would allow
        foreach ( array( 'read', 'edit' ) as $g )
            if ( isset( $this->grants[$g][$userId] ) && is_array( $this->grants[$g][$userId] ) )
                $this->grants[$g][$userId][] = $id;
        return $this->version( $id, 1 );
    }

    public function createVersion( int $objectId, string $language, int $userId ): array
    {
        $o = &$this->objects[$objectId];
        $n = max( array_keys( $o['versions'] ) ) + 1;
        $copy = $o['versions'][(int)$o['current_version']];
        $o['versions'][$n] = array( 'status' => 'draft', 'creator_id' => $userId, 'language' => $language, 'modified' => $this->now() ) + $copy;
        return $this->version( $objectId, $n );
    }

    public function setValues( int $objectId, int $version, array $values, int $userId ): array
    {
        $v = &$this->objects[$objectId]['versions'][$version];
        foreach ( $values as $k => $s )
            $v['attributes'][$k]['value'] = (string)$s;
        $v['modified'] = $this->now();
        $first = reset( $v['attributes'] );
        $v['name'] = (string)( $v['attributes']['title']['value'] ?? $v['attributes']['name']['value'] ?? ( $first['value'] ?? '' ) );
        return $this->version( $objectId, $version );
    }

    public function publishRefusal( int $objectId, int $userId ): ?string
    {
        if ( in_array( $objectId, $this->held, true ) && !self::allows( $this->grants['publish'][$userId] ?? array(), $objectId ) )
            return "object $objectId is held for review, and you may not publish it (content/publish)";
        return null;
    }

    public function publish( int $objectId, int $version, int $userId ): array
    {
        $o = &$this->objects[$objectId];
        if ( in_array( $o['class'], $this->deferClasses, true ) )
        {
            $o['versions'][$version]['status'] = 'pending';
            return array( 'status' => 'deferred', 'node_id' => null, 'message' => 'a workflow holds the version' );
        }
        foreach ( $o['versions'] as $n => $v )
            if ( $v['status'] === 'published' )
                $o['versions'][$n]['status'] = 'archived';
        $o['versions'][$version]['status'] = 'published';
        $o['current_version'] = $version;
        $o['name'] = $o['versions'][$version]['name'];
        $o['modified'] = $this->now();
        if ( empty( $o['node_id'] ) )
        {
            $o['node_id'] = $this->nextNode++;
            $this->nodes[$o['node_id']] = array( 'node_id' => $o['node_id'], 'object_id' => $objectId, 'name' => $o['name'], 'class' => $o['class'] );
        }
        $o['published'] = true;
        return array( 'status' => 'published', 'node_id' => (int)$o['node_id'], 'message' => '' );
    }

    public function discard( int $objectId, int $version, int $userId ): array
    {
        $published = (bool)$this->objects[$objectId]['published'];
        unset( $this->objects[$objectId]['versions'][$version] );
        if ( !$published && !$this->objects[$objectId]['versions'] )
        {
            unset( $this->objects[$objectId] );
            return array( 'object_removed' => true );
        }
        return array( 'object_removed' => false );
    }

    public function drafts( int $userId, ?int $objectId ): array
    {
        $out = array();
        foreach ( $this->objects as $id => $o )
            foreach ( $o['versions'] as $n => $v )
                if ( $v['status'] === 'draft' && (int)$v['creator_id'] === $userId && ( $objectId === null || $objectId === $id ) )
                    $out[] = $this->version( $id, $n );
        usort( $out, function ( $a, $b ) { return array( $b['modified'], $b['object_id'], $b['version'] ) <=> array( $a['modified'], $a['object_id'], $a['version'] ); } );
        return $out;
    }

    private function now(): int
    {
        return (int)call_user_func( $this->clock );
    }

    private static function allows( $grant, int $id ): bool
    {
        return $grant === '*' || in_array( $id, (array)$grant, true );
    }
}
