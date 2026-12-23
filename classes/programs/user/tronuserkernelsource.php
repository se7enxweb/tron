<?php
/**
 * @copyright Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package tron
 */

/**
 * The user tree through the installation's kernel. Tree fetches run while the calling user is the request's current
 * user (the user instance cache only), so the kernel applies that user's content/read limitations itself, as in the
 * admin's user tree; a single account is checked with the object's own read check. Groups are the objects of the
 * classes in [UserSettings] GroupClasses[] (tron.ini, default user_group); users are the objects of the classes with
 * an ezuser field. From an account only login, e-mail, enabled, created and last visit are read.
 */
final class tronUserKernelSource implements tronUserSource
{
    const SCAN_MAX = 5000;

    /** @var string[] */ private $groupClasses;
    /** @var string[]|null */ private $userClasses = null;

    public function __construct( array $groupClasses = array( 'user_group' ) )
    {
        $this->groupClasses = $groupClasses ?: array( 'user_group' );
    }

    public function available(): bool
    {
        return class_exists( 'eZUser' ) && class_exists( 'eZContentObjectTreeNode' );
    }

    public function reason(): string
    {
        return $this->available() ? '' : 'needs the Exponential kernel (eZUser)';
    }

    public function rootNodeId(): int
    {
        return (int)eZINI::instance( 'content.ini' )->variable( 'NodeSettings', 'UserRootNode' ) ?: 5;
    }

    public function group( int $nodeId, int $userId ): ?array
    {
        $node = $nodeId > 0 ? eZContentObjectTreeNode::fetch( $nodeId ) : null;
        if ( !$node instanceof eZContentObjectTreeNode || !in_array( (string)$node->attribute( 'class_identifier' ), $this->groupClasses, true ) )
            return null;
        $r = $node->checkAccess( 'read', false, false, false, false, $userId );
        if ( is_array( $r ) || (int)$r !== 1 )
            return null;
        return $this->groupRow( $node, $userId );
    }

    public function groups( int $parentNodeId, bool $subtree, int $limit, int $offset, int $userId ): array
    {
        $classes = $this->groupClasses;
        return tronContentDraftKernelSource::asUser( $userId, function () use ( $parentNodeId, $subtree, $limit, $offset, $classes, $userId ) {
            $params = array( 'ClassFilterType' => 'include', 'ClassFilterArray' => $classes, 'Depth' => $subtree ? false : 1,
                             'SortBy' => array( array( 'path', true ) ), 'LoadDataMap' => false );
            $total = (int)eZContentObjectTreeNode::subTreeCountByNodeID( $params, $parentNodeId );
            $items = array();
            foreach ( (array)eZContentObjectTreeNode::subTreeByNodeID( $params + array( 'Limit' => $limit, 'Offset' => $offset ), $parentNodeId ) as $n )
                $items[] = $this->groupRow( $n, $userId );
            return array( 'total' => $total, 'items' => $items );
        } );
    }

    public function users( int $groupNodeId, bool $subtree, ?bool $enabled, int $limit, int $offset, int $userId ): array
    {
        $classes = $this->userClasses();
        if ( !$classes )
            return array( 'total' => 0, 'items' => array() );
        return tronContentDraftKernelSource::asUser( $userId, function () use ( $groupNodeId, $subtree, $enabled, $limit, $offset, $classes ) {
            $params = array( 'ClassFilterType' => 'include', 'ClassFilterArray' => $classes, 'Depth' => $subtree ? false : 1,
                             'SortBy' => array( array( 'name', true ) ), 'LoadDataMap' => false );
            if ( $enabled === null )
            {
                $total = (int)eZContentObjectTreeNode::subTreeCountByNodeID( $params, $groupNodeId );
                $nodes = (array)eZContentObjectTreeNode::subTreeByNodeID( $params + array( 'Limit' => $limit, 'Offset' => $offset ), $groupNodeId );
            }
            else
            {
                // the enabled flag is in another table: filter a bounded scan, then page
                $nodes = array();
                foreach ( (array)eZContentObjectTreeNode::subTreeByNodeID( $params + array( 'Limit' => self::SCAN_MAX ), $groupNodeId ) as $n )
                    if ( self::enabled( (int)$n->attribute( 'contentobject_id' ) ) === $enabled )
                        $nodes[] = $n;
                $total = count( $nodes );
                $nodes = array_slice( $nodes, $offset, $limit );
            }
            $items = array();
            foreach ( $nodes as $n )
            {
                $row = $this->userRow( (int)$n->attribute( 'contentobject_id' ) );
                if ( $row )
                    $items[] = $row;
            }
            return array( 'total' => $total, 'items' => $items );
        } );
    }

    public function user( ?int $id, ?string $login, int $userId ): ?array
    {
        $u = $id !== null ? eZUser::fetch( $id ) : eZUser::fetchByName( (string)$login );
        if ( !$u instanceof eZUser )
            return null;
        $o = eZContentObject::fetch( (int)$u->attribute( 'contentobject_id' ) );
        if ( !$o instanceof eZContentObject )
            return null;
        $r = $o->checkAccess( 'read', false, false, false, false, $userId );
        if ( is_array( $r ) || (int)$r !== 1 )
            return null;
        return $this->userRow( (int)$o->attribute( 'id' ) );
    }

    private function groupRow( eZContentObjectTreeNode $n, int $userId ): array
    {
        $nodeId = (int)$n->attribute( 'node_id' );
        $classes = $this->groupClasses;
        $userClasses = $this->userClasses();
        $counts = tronContentDraftKernelSource::asUser( $userId, function () use ( $nodeId, $classes, $userClasses ) {
            $g = (int)eZContentObjectTreeNode::subTreeCountByNodeID( array( 'ClassFilterType' => 'include', 'ClassFilterArray' => $classes, 'Depth' => 1 ), $nodeId );
            $u = $userClasses ? (int)eZContentObjectTreeNode::subTreeCountByNodeID( array( 'ClassFilterType' => 'include', 'ClassFilterArray' => $userClasses, 'Depth' => 1 ), $nodeId ) : 0;
            return array( $g, $u );
        } );
        return array( 'id' => (int)$n->attribute( 'contentobject_id' ), 'node_id' => $nodeId, 'parent_node_id' => (int)$n->attribute( 'parent_node_id' ),
                      'name' => (string)$n->attribute( 'name' ), 'groups' => $counts[0], 'users' => $counts[1] );
    }

    private function userRow( int $objectId ): ?array
    {
        $u = eZUser::fetch( $objectId );
        $o = eZContentObject::fetch( $objectId );
        if ( !$u instanceof eZUser || !$o instanceof eZContentObject )
            return null;
        $groups = array();
        foreach ( (array)$o->parentNodeIDArray() as $pid )
        {
            $p = eZContentObjectTreeNode::fetch( (int)$pid );
            if ( $p instanceof eZContentObjectTreeNode )
                $groups[] = array( 'id' => (int)$p->attribute( 'contentobject_id' ), 'name' => (string)$p->attribute( 'name' ) );
        }
        $last = method_exists( $u, 'lastVisit' ) ? (int)$u->lastVisit() : 0;
        return array( 'id' => $objectId, 'node_id' => (int)$o->attribute( 'main_node_id' ) ?: null, 'login' => (string)$u->attribute( 'login' ),
                      'name' => (string)$o->attribute( 'name' ), 'email' => (string)$u->attribute( 'email' ), 'enabled' => self::enabled( $objectId ),
                      'groups' => $groups, 'created' => (int)$o->attribute( 'published' ), 'last_visit' => $last );
    }

    private static function enabled( int $objectId ): bool
    {
        $s = eZUserSetting::fetch( $objectId );
        return $s instanceof eZUserSetting && (int)$s->attribute( 'is_enabled' ) === 1;
    }

    private function userClasses(): array
    {
        if ( $this->userClasses === null )
        {
            $this->userClasses = array();
            foreach ( (array)eZContentClassAttribute::fetchFilteredList( array( 'data_type_string' => 'ezuser', 'version' => eZContentClass::VERSION_STATUS_DEFINED ) ) as $a )
            {
                $c = eZContentClass::fetch( (int)$a->attribute( 'contentclass_id' ) );
                if ( $c instanceof eZContentClass )
                    $this->userClasses[] = (string)$c->attribute( 'identifier' );
            }
            $this->userClasses = array_values( array_unique( $this->userClasses ) );
        }
        return $this->userClasses;
    }
}
