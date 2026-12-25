<?php
/**
 * @copyright Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package tron
 */

/**
 * The layout write units in an installation: Exponential Layouts' own services do every write, the way the layout
 * editor does them. expLayoutsCoreLayoutService creates layouts with their type's zones, drafts (a copy of zones,
 * links, blocks, parameters and collections), publishes only a draft (loadDraft(), so a published layout is never
 * copied onto itself) and discards; expLayoutsCoreZoneService links (refused unless the target is shared and has the
 * zone) and unlinks (clearLink(), which also clears the database row); expLayoutsCoreBlockService creates, changes and
 * removes blocks; expLayoutsCoreRuleService writes rules and clears the resolver cache. Positions are renumbered 0..n
 * as the editor's API does. Multi-row writes run in one database transaction.
 *
 * The block types come from expLayoutsBlockHandlerFactory: the [BlockDefinition_*] settings (view types, item view
 * types) and each handler's getParameters() with the standard design parameters, flattened ("link:link_type").
 */
final class tronLayoutEditKernelSource implements tronLayoutEditSource
{
    const CLASSES = array( 'expLayoutsLayout', 'expLayoutsZone', 'expLayoutsBlock', 'expLayoutsBlockParameter', 'expLayoutsRule', 'expLayoutsLayoutType',
                           'expLayoutsBlockHandlerFactory', 'expLayoutsCoreLayoutService', 'expLayoutsCoreZoneService', 'expLayoutsCoreBlockService',
                           'expLayoutsCoreRuleService', 'eZDB' );

    /** @var array|null */ private $blockTypes = null;

    public function available(): bool
    {
        foreach ( self::CLASSES as $c )
            if ( !class_exists( $c ) )
                return false;
        return true;
    }

    public function reason(): string
    {
        return 'Exponential Layouts (the extensions explayouts and explayouts_core) is not active here';
    }

    public function layoutTypes(): array
    {
        $out = array();
        foreach ( (array)expLayoutsLayoutType::getAvailableTypes( false ) as $t )
        {
            $id = (string)$t['identifier'];
            $out[$id] = array( 'name' => (string)$t['name'], 'group' => (string)$t['group'],
                               'zones' => array_values( array_map( 'strval', (array)expLayoutsLayoutType::getZones( $id ) ) ) );
        }
        return $out;
    }

    public function blockTypes(): array
    {
        if ( $this->blockTypes !== null )
            return $this->blockTypes;
        $groups = array( 'site' => (array)expLayoutsBlockHandlerFactory::getAvailableBlocks() );
        if ( method_exists( 'expLayoutsBlockHandlerFactory', 'blocksForGroup' ) )
            foreach ( array( 'mail', 'admin' ) as $g )
                $groups[$g] = (array)expLayoutsBlockHandlerFactory::blocksForGroup( $g );
        $in = array();
        foreach ( $groups as $g => $ids )
            foreach ( $ids as $id )
                $in[(string)$id][] = $g;
        $out = array();
        foreach ( $in as $id => $g )
        {
            try
            {
                $info = expLayoutsBlockHandlerFactory::getBlockInfo( $id );
                $handler = expLayoutsBlockHandlerFactory::get( $id );
                if ( !is_array( $info ) || !is_object( $handler ) )
                    continue;
                $defs = method_exists( $handler, 'getParameters' ) ? (array)$handler->getParameters() : array();
            }
            catch ( Throwable $e )
            {
                // a block type whose handler fails is not offered; the others are not held up by it
                continue;
            }
            if ( class_exists( 'expLayoutsStandardDesignParameters' ) )
                $defs = $defs + (array)expLayoutsStandardDesignParameters::get();
            $params = array();
            foreach ( self::flatten( $defs ) as $name => $d )
            {
                $default = $d['default'] ?? null;
                $params[$name] = array( 'type' => (string)( $d['type'] ?? 'string' ), 'name' => (string)( $d['name'] ?? $name ),
                                        'default' => is_scalar( $default ) ? $default : null,
                                        'min' => isset( $d['min'] ) ? (int)$d['min'] : null, 'max' => isset( $d['max'] ) ? (int)$d['max'] : null,
                                        'options' => isset( $d['options'] ) && is_array( $d['options'] ) ? array_map( 'strval', array_keys( $d['options'] ) ) : array() );
            }
            ksort( $params );
            $out[$id] = array( 'name' => (string)$info['name'], 'groups' => array_values( array_unique( $g ) ),
                               'view_types' => array_values( array_map( 'strval', (array)$info['view_types'] ) ),
                               'item_view_types' => array_values( array_map( 'strval', array_keys( (array)( $info['item_view_types'] ?? array() ) ) ) ),
                               'is_container' => !empty( $info['is_container'] ), 'parameters' => $params );
        }
        ksort( $out );
        return $this->blockTypes = $out;
    }

    public function layoutById( int $id ): ?array
    {
        return self::layoutRow( $id > 0 ? expLayoutsLayout::fetch( $id ) : null );
    }

    public function layoutByIdentifier( string $identifier, int $status ): ?array
    {
        return self::layoutRow( $identifier !== '' ? expLayoutsLayout::fetchByIdentifier( $identifier, $status ) : null );
    }

    public function zones( int $layoutId ): array
    {
        $l = expLayoutsLayout::fetch( $layoutId );
        if ( !$l instanceof expLayoutsLayout )
            return array();
        $out = array();
        foreach ( (array)expLayoutsZone::fetchByLayout( $layoutId, (int)$l->attribute( 'status' ) ) as $z )
            $out[] = self::zoneRow( $z );
        return $out;
    }

    public function blocks( int $zoneId ): array
    {
        $z = expLayoutsZone::fetch( $zoneId );
        if ( !$z instanceof expLayoutsZone )
            return array();
        $rows = array();
        foreach ( (array)expLayoutsBlock::fetchByZone( $zoneId, (int)$z->attribute( 'status' ) ) as $b )
            $rows[] = self::blockRow( $b );
        usort( $rows, function ( $a, $b ) { return array( $a['parent_id'], $a['position'], $a['id'] ) <=> array( $b['parent_id'], $b['position'], $b['id'] ); } );
        return $rows;
    }

    public function block( int $blockId ): ?array
    {
        $b = $blockId > 0 ? expLayoutsBlock::fetch( $blockId ) : null;
        return $b instanceof expLayoutsBlock ? self::blockRow( $b ) : null;
    }

    public function linkingZones( int $layoutId ): array
    {
        $out = array();
        $list = eZPersistentObject::fetchObjectList( expLayoutsZone::definition(), null, array( 'linked_layout_id' => $layoutId ), array( 'id' => 'asc' ), null, true );
        foreach ( (array)$list as $z )
        {
            if ( (int)$z->attribute( 'layout_id' ) === $layoutId || !$z->isLinked() )
                continue;
            $l = expLayoutsLayout::fetch( (int)$z->attribute( 'layout_id' ) );
            if ( $l instanceof expLayoutsLayout )
                $out[] = array( 'layout_id' => (int)$l->attribute( 'id' ), 'identifier' => (string)$l->attribute( 'identifier' ),
                                'status' => (int)$l->attribute( 'status' ), 'zone' => (string)$z->attribute( 'identifier' ) );
        }
        return $out;
    }

    public function rules(): array
    {
        $out = array();
        foreach ( (array)expLayoutsRule::fetchAll() as $r )
            $out[] = self::ruleRow( $r );
        return $out;
    }

    public function rule( int $ruleId ): ?array
    {
        $r = $ruleId > 0 ? expLayoutsRule::fetch( $ruleId ) : null;
        return $r instanceof expLayoutsRule ? self::ruleRow( $r ) : null;
    }

    public function ruleTypes(): array
    {
        $fallbackTargets = array( 'path', 'path_prefix', 'path_info_prefix', 'path_regex', 'node', 'subtree', 'route' );
        $fallbackConditions = array( 'siteaccess', 'class', 'content_type', 'query_parameter', 'route_parameter', 'time' );
        return array( 'targets' => defined( 'expLayoutsResolver::TARGET_TYPES' ) ? array_values( (array)constant( 'expLayoutsResolver::TARGET_TYPES' ) ) : $fallbackTargets,
                      'conditions' => defined( 'expLayoutsResolver::CONDITION_TYPES' ) ? array_values( (array)constant( 'expLayoutsResolver::CONDITION_TYPES' ) ) : $fallbackConditions );
    }

    public function nextPriority(): int
    {
        return (int)expLayoutsRule::nextPriority();
    }

    public function canReadNode( int $nodeId, int $userId ): bool
    {
        $node = $nodeId > 0 && class_exists( 'eZContentObjectTreeNode' ) ? eZContentObjectTreeNode::fetch( $nodeId ) : null;
        if ( !$node instanceof eZContentObjectTreeNode )
            return false;
        $r = $node->checkAccess( 'read', false, false, false, false, $userId );
        return $r === true || $r === 1;
    }

    // ------------------------------------------------------------------ writes

    public function createLayout( string $identifier, string $name, string $layoutType, bool $shared ): array
    {
        $l = self::atomically( function () use ( $identifier, $name, $layoutType, $shared ) {
            return ( new expLayoutsCoreLayoutService() )->create( $identifier, $name, $layoutType, $shared );
        } );
        if ( !$l instanceof expLayoutsLayout || (string)$l->attribute( 'identifier' ) !== $identifier )
            throw new tronToolError( "The layout '$identifier' could not be created" );
        return self::layoutRow( $l );
    }

    public function createDraft( int $publishedId ): array
    {
        $d = ( new expLayoutsCoreLayoutService() )->createDraft( $publishedId );
        if ( !$d instanceof expLayoutsLayout || (int)$d->attribute( 'status' ) !== self::DRAFT )
            throw new tronToolError( "No draft could be made of layout $publishedId" );
        return self::layoutRow( $d );
    }

    public function publishDraft( int $draftId ): array
    {
        $service = new expLayoutsCoreLayoutService();
        if ( !$service->loadDraft( $draftId ) )
            throw new tronToolError( "Layout $draftId has no draft" );
        $p = $service->publish( $draftId );
        if ( !$p instanceof expLayoutsLayout )
            throw new tronToolError( "The draft $draftId could not be published" );
        return self::layoutRow( expLayoutsLayout::fetch( (int)$p->attribute( 'id' ) ) ?: $p );
    }

    public function discardDraft( int $draftId ): void
    {
        $service = new expLayoutsCoreLayoutService();
        $draft = expLayoutsLayout::fetch( $draftId );
        if ( !$draft instanceof expLayoutsLayout || (int)$draft->attribute( 'status' ) !== self::DRAFT )
            throw new tronToolError( "Layout $draftId is not a draft" );
        $published = expLayoutsLayout::fetchByIdentifier( (string)$draft->attribute( 'identifier' ), self::PUBLISHED );
        // discard() keeps a draft that has no published layout; a layout never published goes with its draft
        if ( $published )
            $service->discard( $draftId );
        else
            $service->delete( $draftId );
    }

    public function linkZone( int $zoneId, int $linkedLayoutId, string $linkedZone ): void
    {
        if ( !( new expLayoutsCoreZoneService() )->link( $zoneId, $linkedLayoutId, $linkedZone ) )
            throw new tronToolError( "Zone $zoneId could not be linked to layout $linkedLayoutId zone $linkedZone" );
        self::touch( (int)expLayoutsZone::fetch( $zoneId )->attribute( 'layout_id' ) );
    }

    public function unlinkZone( int $zoneId ): void
    {
        $z = expLayoutsZone::fetch( $zoneId );
        if ( !$z instanceof expLayoutsZone )
            throw new tronToolError( "There is no zone $zoneId" );
        expLayoutsCoreZoneService::clearLink( $z );
        self::touch( (int)$z->attribute( 'layout_id' ) );
    }

    public function addBlock( int $zoneId, string $definition, string $name, string $viewType, string $itemViewType, array $parameters, int $position ): int
    {
        return (int)self::atomically( function () use ( $zoneId, $definition, $name, $viewType, $itemViewType, $parameters, $position ) {
            $z = expLayoutsZone::fetch( $zoneId );
            $service = new expLayoutsCoreBlockService();
            $b = $service->create( $zoneId, (int)$z->attribute( 'layout_id' ), $definition, $name, $viewType );
            $b->setAttribute( 'status', (int)$z->attribute( 'status' ) );
            $b->setAttribute( 'item_view_type', $itemViewType );
            $b->store();
            foreach ( $parameters as $k => $v )
                expLayoutsBlockParameter::set( (int)$b->attribute( 'id' ), (string)$k, (string)$v );
            self::place( (int)$b->attribute( 'id' ), $zoneId, $position );
            self::touch( (int)$z->attribute( 'layout_id' ) );
            return (int)$b->attribute( 'id' );
        } );
    }

    public function updateBlock( int $blockId, array $attributes, array $parameters ): void
    {
        self::atomically( function () use ( $blockId, $attributes, $parameters ) {
            $b = expLayoutsBlock::fetch( $blockId );
            foreach ( $attributes as $k => $v )
                if ( in_array( $k, array( 'name', 'view_type', 'item_view_type' ), true ) )
                    $b->setAttribute( $k, (string)$v );
            if ( $attributes )
                $b->store();
            foreach ( $parameters as $k => $v )
            {
                if ( $v !== null )
                {
                    expLayoutsBlockParameter::set( $blockId, (string)$k, (string)$v );
                    continue;
                }
                foreach ( (array)expLayoutsBlockParameter::fetchByBlock( $blockId ) as $p )
                    if ( (string)$p->attribute( 'name' ) === (string)$k )
                        $p->remove();
            }
            self::touch( (int)$b->attribute( 'layout_id' ) );
            return true;
        } );
    }

    public function moveBlock( int $blockId, int $zoneId, int $position ): void
    {
        self::atomically( function () use ( $blockId, $zoneId, $position ) {
            $b = expLayoutsBlock::fetch( $blockId );
            $from = (int)$b->attribute( 'zone_id' );
            if ( $from !== $zoneId )
            {
                // the block and everything inside it change zone
                foreach ( array_merge( array( $blockId ), self::below( $blockId, (int)$b->attribute( 'status' ) ) ) as $id )
                {
                    $x = expLayoutsBlock::fetch( $id );
                    $x->setAttribute( 'zone_id', $zoneId );
                    $x->store();
                }
            }
            self::place( $blockId, $zoneId, $position );
            if ( $from !== $zoneId )
                self::renumber( $from );
            self::touch( (int)$b->attribute( 'layout_id' ) );
            return true;
        } );
    }

    public function removeBlock( int $blockId ): void
    {
        self::atomically( function () use ( $blockId ) {
            $b = expLayoutsBlock::fetch( $blockId );
            $zone = (int)$b->attribute( 'zone_id' );
            $service = new expLayoutsCoreBlockService();
            foreach ( array_reverse( self::below( $blockId, (int)$b->attribute( 'status' ) ) ) as $id )
                $service->delete( $id );
            $service->delete( $blockId );
            self::renumber( $zone );
            self::touch( (int)$b->attribute( 'layout_id' ) );
            return true;
        } );
    }

    public function addRule( int $layoutId, int $priority, bool $enabled, array $targets, array $conditions ): int
    {
        $service = new expLayoutsCoreRuleService();
        $rule = self::atomically( function () use ( $service, $layoutId, $priority, $enabled, $targets, $conditions ) {
            $r = $service->create( $layoutId, $priority, $enabled ? 1 : 0 );
            $service->setTargets( (int)$r->attribute( 'id' ), $targets );
            $service->setConditions( (int)$r->attribute( 'id' ), $conditions );
            return $r;
        } );
        return (int)$rule->attribute( 'id' );
    }

    public function updateRule( int $ruleId, array $attributes, ?array $targets, ?array $conditions ): void
    {
        $service = new expLayoutsCoreRuleService();
        self::atomically( function () use ( $service, $ruleId, $attributes, $targets, $conditions ) {
            if ( $attributes )
                $service->update( $ruleId, $attributes );
            if ( $targets !== null )
                $service->setTargets( $ruleId, $targets );
            if ( $conditions !== null )
                $service->setConditions( $ruleId, $conditions );
            return true;
        } );
    }

    public function setRuleEnabled( int $ruleId, bool $enabled ): void
    {
        $service = new expLayoutsCoreRuleService();
        if ( $enabled )
            $service->enable( $ruleId );
        else
            $service->disable( $ruleId );
    }

    public function removeRule( int $ruleId ): void
    {
        ( new expLayoutsCoreRuleService() )->delete( $ruleId );
    }

    // ------------------------------------------------------------------ helpers

    public function defaultLayouts(): array
    {
        $ini = eZINI::instance( 'explayouts.ini' );
        $out = array();
        foreach ( array( 'ResolverSettings', 'AdminLayoutSettings' ) as $group )
        {
            $v = $ini->hasVariable( $group, 'DefaultLayout' ) ? trim( (string)$ini->variable( $group, 'DefaultLayout' ) ) : '';
            if ( $v !== '' )
                $out[$v] = "explayouts.ini [$group] DefaultLayout";
        }
        return $out;
    }

    public function blockData( array $blockIds ): array
    {
        $n = array( 'parameters' => 0, 'translations' => 0, 'collections' => 0, 'items' => 0 );
        $ids = implode( ',', array_map( 'intval', $blockIds ) );
        if ( $ids === '' )
            return $n;
        $db = eZDB::instance();
        $count = function ( string $sql ) use ( $db ) {
            $r = $db->arrayQuery( $sql );
            return (int)( $r[0]['n'] ?? 0 );
        };
        $n['parameters'] = $count( "SELECT COUNT(*) AS n FROM explayouts_block_parameter WHERE block_id IN ($ids)" );
        if ( class_exists( 'expLayoutsBlockParameterTranslation' ) )
            $n['translations'] = $count( "SELECT COUNT(*) AS n FROM explayouts_block_parameter_translation WHERE block_id IN ($ids)" );
        $n['collections'] = $count( "SELECT COUNT(*) AS n FROM explayouts_collection WHERE block_id IN ($ids)" );
        $n['items'] = $count( "SELECT COUNT(*) AS n FROM explayouts_collection_item i INNER JOIN explayouts_collection c ON c.id = i.collection_id WHERE c.block_id IN ($ids)" );
        return $n;
    }

    public function deleteLayout( int $layoutId ): void
    {
        // the installation's own delete: zones, blocks, parameters, collections, links to it cleared, its rules
        // disabled, the resolver cache and the template block caches cleared, the publish hooks told
        if ( !( new expLayoutsCoreLayoutService() )->delete( $layoutId ) )
            throw new tronToolError( "Layout $layoutId could not be deleted" );
    }

    public function copyLayout( int $layoutId, string $identifier, string $name, bool $shared ): array
    {
        $c = self::atomically( function () use ( $layoutId, $identifier, $name, $shared ) {
            $service = new expLayoutsCoreLayoutService();
            $copy = $service->copy( $layoutId );
            if ( !$copy instanceof expLayoutsLayout )
                return null;
            // copy() names the copy <identifier>_<time> and "<name> (copy)": the caller's identifier and name instead
            return $service->update( (int)$copy->attribute( 'id' ), array( 'identifier' => $identifier, 'name' => $name, 'shared' => $shared, 'status' => self::DRAFT ) );
        } );
        if ( !$c instanceof expLayoutsLayout || (string)$c->attribute( 'identifier' ) !== $identifier )
            throw new tronToolError( "Layout $layoutId could not be copied" );
        return self::layoutRow( $c );
    }

    public function updateLayout( int $draftId, array $attributes ): void
    {
        $d = expLayoutsLayout::fetch( $draftId );
        if ( !$d instanceof expLayoutsLayout || (int)$d->attribute( 'status' ) !== self::DRAFT )
            throw new tronToolError( "Layout $draftId is not a draft" );
        $set = array();
        foreach ( array( 'name', 'shared' ) as $f )
            if ( array_key_exists( $f, $attributes ) )
                $set[$f] = $attributes[$f];
        ( new expLayoutsCoreLayoutService() )->update( $draftId, $set );
    }

    private static function atomically( callable $work )
    {
        $db = eZDB::instance();
        $db->begin();
        try
        {
            $r = $work();
        }
        catch ( Throwable $e )
        {
            $db->rollback();
            throw $e;
        }
        $db->commit();
        return $r;
    }

    private static function layoutRow( $l ): ?array
    {
        if ( !$l instanceof expLayoutsLayout )
            return null;
        return array( 'id' => (int)$l->attribute( 'id' ), 'identifier' => (string)$l->attribute( 'identifier' ), 'name' => (string)$l->attribute( 'name' ),
                      'layout_type' => (string)$l->attribute( 'layout_type' ), 'shared' => (int)$l->attribute( 'shared' ) === 1,
                      'status' => (int)$l->attribute( 'status' ), 'modified' => (int)$l->attribute( 'modified' ) );
    }

    private static function zoneRow( expLayoutsZone $z ): array
    {
        $linked = $z->isLinked();
        return array( 'id' => (int)$z->attribute( 'id' ), 'layout_id' => (int)$z->attribute( 'layout_id' ), 'identifier' => (string)$z->attribute( 'identifier' ),
                      'position' => (int)$z->attribute( 'position' ),
                      'linked_layout_id' => $linked ? (int)$z->attribute( 'linked_layout_id' ) : 0,
                      'linked_zone' => $linked ? (string)$z->attribute( 'linked_zone_identifier' ) : '' );
    }

    private static function blockRow( expLayoutsBlock $b ): array
    {
        $params = array_map( 'strval', (array)$b->parameters() );
        ksort( $params );
        return array( 'id' => (int)$b->attribute( 'id' ), 'zone_id' => (int)$b->attribute( 'zone_id' ), 'layout_id' => (int)$b->attribute( 'layout_id' ),
                      'parent_id' => (int)$b->attribute( 'parent_id' ), 'placeholder' => (string)$b->attribute( 'placeholder' ),
                      'position' => (int)$b->attribute( 'position' ), 'definition' => (string)$b->attribute( 'definition_identifier' ),
                      'name' => (string)$b->attribute( 'name' ), 'view_type' => (string)$b->attribute( 'view_type' ),
                      'item_view_type' => (string)$b->attribute( 'item_view_type' ), 'parameters' => $params );
    }

    private static function ruleRow( expLayoutsRule $r ): array
    {
        $lid = (int)$r->attribute( 'layout_id' );
        $l = expLayoutsLayout::fetch( $lid );
        $pairs = function ( $rows, string $t, string $v ) {
            $out = array();
            foreach ( (array)$rows as $x )
                $out[] = array( 'type' => (string)$x->attribute( $t ), 'value' => (string)$x->attribute( $v ) );
            return $out;
        };
        return array( 'id' => (int)$r->attribute( 'id' ), 'layout_id' => $lid, 'layout_identifier' => $l ? (string)$l->attribute( 'identifier' ) : '',
                      'priority' => (int)$r->attribute( 'priority' ), 'enabled' => (int)$r->attribute( 'enabled' ) === 1,
                      'targets' => $pairs( $r->targets(), 'target_type', 'target_value' ),
                      'conditions' => $pairs( $r->conditions(), 'condition_type', 'condition_value' ) );
    }

    /** The ids of every block inside a block, depth first. */
    private static function below( int $blockId, int $status ): array
    {
        $out = array();
        foreach ( (array)expLayoutsBlock::fetchChildren( $blockId, $status ) as $c )
            $out = array_merge( $out, array( (int)$c->attribute( 'id' ) ), self::below( (int)$c->attribute( 'id' ), $status ) );
        return $out;
    }

    /** The top-level blocks of a zone row, by position. */
    private static function top( int $zoneId ): array
    {
        $z = expLayoutsZone::fetch( $zoneId );
        $out = array();
        foreach ( (array)expLayoutsBlock::fetchByZone( $zoneId, $z ? (int)$z->attribute( 'status' ) : null ) as $b )
            if ( (int)$b->attribute( 'parent_id' ) <= 0 && (string)$b->attribute( 'definition_identifier' ) !== '' )
                $out[] = $b;
        return $out;
    }

    /** Puts a top-level block at $position (0 first) of a zone and renumbers the zone's top level 0..n. */
    private static function place( int $blockId, int $zoneId, int $position ): void
    {
        $target = null;
        $others = array();
        foreach ( self::top( $zoneId ) as $b )
        {
            if ( (int)$b->attribute( 'id' ) === $blockId )
                $target = $b;
            else
                $others[] = $b;
        }
        if ( $target === null )
            $target = expLayoutsBlock::fetch( $blockId );
        array_splice( $others, max( 0, min( $position, count( $others ) ) ), 0, array( $target ) );
        self::write( $others );
    }

    private static function renumber( int $zoneId ): void
    {
        self::write( self::top( $zoneId ) );
    }

    private static function write( array $ordered ): void
    {
        foreach ( $ordered as $i => $b )
            if ( (int)$b->attribute( 'position' ) !== $i )
            {
                $b->setAttribute( 'position', $i );
                $b->store();
            }
    }

    private static function touch( int $layoutId ): void
    {
        $l = expLayoutsLayout::fetch( $layoutId );
        if ( $l instanceof expLayoutsLayout )
        {
            $l->setAttribute( 'modified', time() );
            $l->store();
        }
    }

    /** Handler parameters as stored: a compound parameter's children by their own names. */
    private static function flatten( array $defs ): array
    {
        $flat = array();
        foreach ( $defs as $name => $d )
        {
            if ( !is_array( $d ) )
                continue;
            $children = isset( $d['children'] ) && is_array( $d['children'] ) ? $d['children'] : array();
            unset( $d['children'] );
            $flat[(string)$name] = $d;
            foreach ( self::flatten( $children ) as $c => $cd )
                $flat[$c] = $cd;
        }
        return $flat;
    }
}
