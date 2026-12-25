<?php
/**
 * @copyright Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package tron
 */

/**
 * Exponential Layouts in arrays, for tests, behaving as the kernel does: a new layout is a draft with its type's
 * zones; a draft copies the published layout's zones and blocks into rows of its own; publishing keeps the published
 * row's id and gives it the draft's zones and blocks (a layout never published keeps the draft's id); discarding the
 * draft of a layout never published removes it and disables its rules; a rule's default priority is 10 above the
 * highest. It is also the read source of the layout units (tronUnitLayoutSource), so a test reads what it wrote.
 *
 * Rows as tronLayoutEditSource describes them. $nodes: user id => '*' or the node ids the user may read;
 * $paths: node id => URL alias.
 */
final class tronLayoutEditArraySource implements tronLayoutEditSource, tronUnitLayoutSource
{
    /** @var array id => layout row */ public $layouts = array();
    /** @var array id => zone */ public $zones = array();
    /** @var array id => block */ public $blocks = array();
    /** @var array id => rule */ public $rules = array();
    /** @var string[] what was written, in order (for the tests) */ public $log = array();
    /** @var array */ private $types;
    /** @var array */ private $blockTypes;
    /** @var array */ private $nodes;
    /** @var array */ private $paths;
    /** @var callable */ private $clock;
    /** @var int */ private $next = 1000;

    public function __construct( array $layoutTypes, array $blockTypes, array $layouts, array $zones, array $blocks, array $rules,
                                 array $nodes = array(), array $paths = array(), ?callable $clock = null )
    {
        $this->types = $layoutTypes;
        $this->blockTypes = $blockTypes;
        foreach ( $layouts as $l )
            $this->layouts[(int)$l['id']] = $l + array( 'modified' => 0, 'shared' => false );
        foreach ( $zones as $z )
            $this->zones[(int)$z['id']] = $z + array( 'linked_layout_id' => 0, 'linked_zone' => '', 'position' => 0 );
        foreach ( $blocks as $b )
            $this->blocks[(int)$b['id']] = $b + array( 'parent_id' => 0, 'placeholder' => '', 'position' => 0, 'name' => '', 'view_type' => 'default',
                                                        'item_view_type' => '', 'parameters' => array() );
        foreach ( $rules as $r )
            $this->rules[(int)$r['id']] = $r + array( 'conditions' => array(), 'targets' => array() );
        $this->nodes = $nodes;
        $this->paths = $paths;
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

    // ------------------------------------------------------------------ tronLayoutEditSource: reads

    public function layoutTypes(): array
    {
        return $this->types;
    }

    public function blockTypes(): array
    {
        return $this->blockTypes;
    }

    public function layoutById( int $id ): ?array
    {
        return $this->layouts[$id] ?? null;
    }

    public function layoutByIdentifier( string $identifier, int $status ): ?array
    {
        foreach ( $this->layouts as $l )
            if ( (string)$l['identifier'] === $identifier && (int)$l['status'] === $status )
                return $l;
        return null;
    }

    public function zones( int $layoutId ): array
    {
        $out = array_values( array_filter( $this->zones, function ( $z ) use ( $layoutId ) { return (int)$z['layout_id'] === $layoutId; } ) );
        usort( $out, function ( $a, $b ) { return array( (int)$a['position'], (int)$a['id'] ) <=> array( (int)$b['position'], (int)$b['id'] ); } );
        return $out;
    }

    public function blocks( int $zoneId ): array
    {
        $out = array_values( array_filter( $this->blocks, function ( $b ) use ( $zoneId ) { return (int)$b['zone_id'] === $zoneId; } ) );
        usort( $out, function ( $a, $b ) { return array( (int)$a['parent_id'], (int)$a['position'], (int)$a['id'] ) <=> array( (int)$b['parent_id'], (int)$b['position'], (int)$b['id'] ); } );
        return $out;
    }

    public function block( int $blockId ): ?array
    {
        return $this->blocks[$blockId] ?? null;
    }

    public function linkingZones( int $layoutId ): array
    {
        $out = array();
        foreach ( $this->zones as $z )
            if ( (int)$z['linked_layout_id'] === $layoutId && (int)$z['layout_id'] !== $layoutId && isset( $this->layouts[(int)$z['layout_id']] ) )
            {
                $l = $this->layouts[(int)$z['layout_id']];
                $out[] = array( 'layout_id' => (int)$l['id'], 'identifier' => (string)$l['identifier'], 'status' => (int)$l['status'], 'zone' => (string)$z['identifier'] );
            }
        return $out;
    }

    public function rules(): array
    {
        $out = array();
        foreach ( $this->rules as $r )
        {
            $l = $this->layouts[(int)$r['layout_id']] ?? null;
            $out[] = array( 'id' => (int)$r['id'], 'layout_id' => (int)$r['layout_id'], 'layout_identifier' => $l ? (string)$l['identifier'] : '',
                            'priority' => (int)$r['priority'], 'enabled' => (bool)$r['enabled'],
                            'targets' => array_values( $r['targets'] ), 'conditions' => array_values( $r['conditions'] ) );
        }
        usort( $out, function ( $a, $b ) { return array( $b['priority'], $b['id'] ) <=> array( $a['priority'], $a['id'] ); } );
        return $out;
    }

    public function rule( int $ruleId ): ?array
    {
        foreach ( $this->rules() as $r )
            if ( $r['id'] === $ruleId )
                return $r;
        return null;
    }

    public function ruleTypes(): array
    {
        return array( 'targets' => array( 'path', 'path_prefix', 'path_info_prefix', 'path_regex', 'node', 'subtree', 'route', 'module', 'module_view' ),
                      'conditions' => array( 'siteaccess', 'class', 'content_type', 'ibexa_content_type', 'query_parameter', 'route_parameter', 'time' ) );
    }

    public function nextPriority(): int
    {
        $max = 0;
        foreach ( $this->rules as $r )
            $max = max( $max, (int)$r['priority'] );
        return $max + 10;
    }

    public function canReadNode( int $nodeId, int $userId ): bool
    {
        $g = $this->nodes[$userId] ?? array();
        return $g === '*' || in_array( $nodeId, (array)$g, true );
    }

    // ------------------------------------------------------------------ tronLayoutEditSource: writes

    public function createLayout( string $identifier, string $name, string $layoutType, bool $shared ): array
    {
        $id = ++$this->next;
        $this->layouts[$id] = array( 'id' => $id, 'identifier' => $identifier, 'name' => $name, 'layout_type' => $layoutType, 'shared' => $shared,
                                     'status' => self::DRAFT, 'modified' => $this->now() );
        foreach ( array_values( (array)( $this->types[$layoutType]['zones'] ?? array() ) ) as $i => $z )
            $this->zones[++$this->next] = array( 'id' => $this->next, 'layout_id' => $id, 'identifier' => (string)$z, 'position' => $i, 'linked_layout_id' => 0, 'linked_zone' => '' );
        $this->log[] = "create layout $identifier";
        return $this->layouts[$id];
    }

    public function createDraft( int $publishedId ): array
    {
        $p = $this->layouts[$publishedId];
        $id = ++$this->next;
        $this->layouts[$id] = array( 'id' => $id, 'status' => self::DRAFT, 'modified' => $this->now() ) + $p;
        $this->copyContent( $publishedId, $id );
        $this->log[] = "draft {$p['identifier']}";
        return $this->layouts[$id];
    }

    public function publishDraft( int $draftId ): array
    {
        $d = $this->layouts[$draftId];
        $pub = $this->layoutByIdentifier( (string)$d['identifier'], self::PUBLISHED );
        if ( !$pub )
        {
            $this->layouts[$draftId]['status'] = self::PUBLISHED;
            $this->layouts[$draftId]['modified'] = $this->now();
            $this->log[] = "publish {$d['identifier']}";
            return $this->layouts[$draftId];
        }
        $pid = (int)$pub['id'];
        $this->clearContent( $pid );
        $this->copyContent( $draftId, $pid );
        $this->clearContent( $draftId );
        unset( $this->layouts[$draftId] );
        foreach ( array( 'name', 'layout_type', 'shared' ) as $f )
            $this->layouts[$pid][$f] = $d[$f];
        $this->layouts[$pid]['modified'] = $this->now();
        $this->log[] = "publish {$d['identifier']}";
        return $this->layouts[$pid];
    }

    public function discardDraft( int $draftId ): void
    {
        $d = $this->layouts[$draftId];
        $this->clearContent( $draftId );
        unset( $this->layouts[$draftId] );
        if ( !$this->layoutByIdentifier( (string)$d['identifier'], self::PUBLISHED ) )
            foreach ( $this->rules as $id => $r )
                if ( (int)$r['layout_id'] === $draftId )
                    $this->rules[$id]['enabled'] = false;
        $this->log[] = "discard {$d['identifier']}";
    }

    public function linkZone( int $zoneId, int $linkedLayoutId, string $linkedZone ): void
    {
        $this->zones[$zoneId]['linked_layout_id'] = $linkedLayoutId;
        $this->zones[$zoneId]['linked_zone'] = $linkedZone;
        $this->touch( (int)$this->zones[$zoneId]['layout_id'] );
        $this->log[] = "link zone $zoneId";
    }

    public function unlinkZone( int $zoneId ): void
    {
        $this->zones[$zoneId]['linked_layout_id'] = 0;
        $this->zones[$zoneId]['linked_zone'] = '';
        $this->touch( (int)$this->zones[$zoneId]['layout_id'] );
        $this->log[] = "unlink zone $zoneId";
    }

    public function addBlock( int $zoneId, string $definition, string $name, string $viewType, string $itemViewType, array $parameters, int $position ): int
    {
        $id = ++$this->next;
        $this->blocks[$id] = array( 'id' => $id, 'zone_id' => $zoneId, 'layout_id' => (int)$this->zones[$zoneId]['layout_id'], 'parent_id' => 0, 'placeholder' => '',
                                    'position' => 0, 'definition' => $definition, 'name' => $name, 'view_type' => $viewType, 'item_view_type' => $itemViewType,
                                    'parameters' => $parameters );
        $this->place( $id, $zoneId, $position );
        $this->log[] = "add block $id";
        return $id;
    }

    public function updateBlock( int $blockId, array $attributes, array $parameters ): void
    {
        foreach ( $attributes as $k => $v )
            $this->blocks[$blockId][$k] = (string)$v;
        foreach ( $parameters as $k => $v )
        {
            if ( $v === null )
                unset( $this->blocks[$blockId]['parameters'][$k] );
            else
                $this->blocks[$blockId]['parameters'][$k] = (string)$v;
        }
        $this->touch( (int)$this->blocks[$blockId]['layout_id'] );
        $this->log[] = "update block $blockId";
    }

    public function moveBlock( int $blockId, int $zoneId, int $position ): void
    {
        $from = (int)$this->blocks[$blockId]['zone_id'];
        foreach ( $this->blocks as $id => $b )
            if ( $id === $blockId || in_array( $id, $this->below( $blockId ), true ) )
                $this->blocks[$id]['zone_id'] = $zoneId;
        $this->place( $blockId, $zoneId, $position );
        $this->renumber( $from );
        $this->log[] = "move block $blockId";
    }

    public function removeBlock( int $blockId ): void
    {
        $zone = (int)$this->blocks[$blockId]['zone_id'];
        foreach ( $this->below( $blockId ) as $id )
            unset( $this->blocks[$id] );
        $layout = (int)$this->blocks[$blockId]['layout_id'];
        unset( $this->blocks[$blockId] );
        $this->renumber( $zone );
        $this->touch( $layout );
        $this->log[] = "remove block $blockId";
    }

    public function addRule( int $layoutId, int $priority, bool $enabled, array $targets, array $conditions ): int
    {
        $id = ++$this->next;
        $this->rules[$id] = array( 'id' => $id, 'layout_id' => $layoutId, 'priority' => $priority, 'enabled' => $enabled, 'targets' => $targets, 'conditions' => $conditions );
        $this->log[] = "add rule $id";
        return $id;
    }

    public function updateRule( int $ruleId, array $attributes, ?array $targets, ?array $conditions ): void
    {
        foreach ( $attributes as $k => $v )
            $this->rules[$ruleId][$k] = (int)$v;
        if ( $targets !== null )
            $this->rules[$ruleId]['targets'] = $targets;
        if ( $conditions !== null )
            $this->rules[$ruleId]['conditions'] = $conditions;
        $this->log[] = "update rule $ruleId";
    }

    public function setRuleEnabled( int $ruleId, bool $enabled ): void
    {
        $this->rules[$ruleId]['enabled'] = $enabled;
        $this->log[] = ( $enabled ? 'enable' : 'disable' ) . " rule $ruleId";
    }

    public function removeRule( int $ruleId ): void
    {
        unset( $this->rules[$ruleId] );
        $this->log[] = "remove rule $ruleId";
    }

    // ------------------------------------------------------------------ tronUnitLayoutSource: the read units

    /** @var array identifier => setting (the resolver's fallback layouts) */
    public $defaults = array();

    public function defaultLayouts(): array
    {
        return $this->defaults;
    }

    public function blockData( array $blockIds ): array
    {
        $n = array( 'parameters' => 0, 'translations' => 0, 'collections' => 0, 'items' => 0 );
        foreach ( $blockIds as $id )
            if ( isset( $this->blocks[(int)$id] ) )
            {
                $b = $this->blocks[(int)$id];
                $n['parameters'] += count( (array)$b['parameters'] );
                $n['collections'] += (int)( $b['collections'] ?? 0 );
                $n['items'] += (int)( $b['items'] ?? 0 );
            }
        return $n;
    }

    public function deleteLayout( int $layoutId ): void
    {
        $l = $this->layouts[$layoutId];
        $this->clearContent( $layoutId );
        unset( $this->layouts[$layoutId] );
        foreach ( $this->rules as $id => $r )
            if ( (int)$r['layout_id'] === $layoutId )
                $this->rules[$id]['enabled'] = false;
        foreach ( $this->zones as $id => $z )
            if ( (int)$z['linked_layout_id'] === $layoutId )
            {
                $this->zones[$id]['linked_layout_id'] = 0;
                $this->zones[$id]['linked_zone'] = '';
            }
        $this->log[] = "delete {$l['identifier']} $layoutId";
    }

    public function copyLayout( int $layoutId, string $identifier, string $name, bool $shared ): array
    {
        $p = $this->layouts[$layoutId];
        $id = ++$this->next;
        $this->layouts[$id] = array( 'id' => $id, 'identifier' => $identifier, 'name' => $name, 'shared' => $shared, 'status' => self::DRAFT, 'modified' => $this->now() ) + $p;
        $this->copyContent( $layoutId, $id );
        $this->log[] = "copy {$p['identifier']} to $identifier";
        return $this->layouts[$id];
    }

    public function updateLayout( int $draftId, array $attributes ): void
    {
        foreach ( array( 'name', 'shared' ) as $f )
            if ( array_key_exists( $f, $attributes ) )
                $this->layouts[$draftId][$f] = $f === 'shared' ? (bool)$attributes[$f] : (string)$attributes[$f];
        $this->touch( $draftId );
        $this->log[] = "update layout $draftId";
    }

    public function layouts(): array
    {
        $out = array();
        foreach ( $this->layouts as $l )
            $out[] = array( 'id' => (int)$l['id'], 'identifier' => (string)$l['identifier'], 'name' => (string)$l['name'], 'layout_type' => (string)$l['layout_type'],
                            'shared' => (bool)$l['shared'], 'status' => (int)$l['status'] === self::PUBLISHED ? 'published' : 'draft',
                            'zones' => count( $this->zones( (int)$l['id'] ) ), 'modified' => (int)$l['modified'] );
        usort( $out, function ( $a, $b ) { return $a['id'] <=> $b['id']; } );
        return $out;
    }

    public function layout( string $layout, bool $draft ): ?array
    {
        $status = $draft ? self::DRAFT : self::PUBLISHED;
        $l = ctype_digit( $layout ) ? $this->layoutById( (int)$layout ) : $this->layoutByIdentifier( $layout, $status );
        if ( $l && (int)$l['status'] !== $status )
            $l = $this->layoutByIdentifier( (string)$l['identifier'], $status );
        if ( !$l )
            return null;
        $zones = array();
        foreach ( $this->zones( (int)$l['id'] ) as $z )
        {
            $source = $z;
            $seen = array();
            while ( (int)$source['linked_layout_id'] > 0 && (string)$source['linked_zone'] !== '' && !isset( $seen[$source['id']] ) )
            {
                $seen[$source['id']] = true;
                $next = null;
                foreach ( $this->zones( (int)$source['linked_layout_id'] ) as $c )
                    if ( (string)$c['identifier'] === (string)$source['linked_zone'] )
                        $next = $c;
                if ( !$next )
                    break;
                $source = $next;
            }
            $sl = $this->layouts[(int)$source['layout_id']] ?? null;
            $blocks = array();
            foreach ( $this->blocks( (int)$source['id'] ) as $b )
                if ( (int)$b['parent_id'] === 0 )
                    $blocks[] = array( 'id' => (int)$b['id'], 'definition' => (string)$b['definition'], 'name' => (string)$b['name'], 'view_type' => (string)$b['view_type'],
                                       'item_view_type' => (string)$b['item_view_type'], 'position' => (int)$b['position'], 'placeholder' => (string)$b['placeholder'],
                                       'parameters' => $b['parameters'], 'children' => array() );
            $zones[] = array( 'identifier' => (string)$z['identifier'],
                              'linked' => (int)$z['linked_layout_id'] > 0 && (string)$z['linked_zone'] !== '' ? array( 'layout_id' => (int)$z['linked_layout_id'], 'zone' => (string)$z['linked_zone'] ) : null,
                              'source' => array( 'layout_id' => (int)$source['layout_id'], 'layout_identifier' => $sl ? (string)$sl['identifier'] : '', 'zone' => (string)$source['identifier'] ),
                              'blocks' => $blocks );
        }
        return array( 'id' => (int)$l['id'], 'identifier' => (string)$l['identifier'], 'name' => (string)$l['name'], 'layout_type' => (string)$l['layout_type'],
                      'shared' => (bool)$l['shared'], 'status' => $status === self::PUBLISHED ? 'published' : 'draft', 'modified' => (int)$l['modified'], 'zones' => $zones );
    }

    /** The rules tried in order; targets path, path_prefix, node and subtree (as the node's own id) match, conditions always hold. */
    public function resolve( string $path ): array
    {
        $path = ltrim( $path, '/' );
        $node = null;
        foreach ( $this->paths as $n => $p )
            if ( $p === $path )
                $node = (int)$n;
        $tried = array();
        $answer = null;
        foreach ( $this->rules() as $r )
        {
            if ( !$r['enabled'] )
                continue;
            $match = false;
            foreach ( $r['targets'] as $t )
            {
                $v = (string)$t['value'];
                $match = $match || ( $t['type'] === 'path' && $path === $v ) || ( $t['type'] === 'path_prefix' && strpos( $path, $v ) === 0 )
                       || ( in_array( $t['type'], array( 'node', 'subtree' ), true ) && $node !== null && (int)$v === $node );
            }
            $row = array( 'rule_id' => $r['id'], 'priority' => $r['priority'], 'layout_id' => $r['layout_id'], 'targets_match' => $match,
                          'conditions' => array_map( function ( $c ) { return $c + array( 'matched' => true ); }, $r['conditions'] ), 'matched' => $match );
            if ( $match )
            {
                $l = $this->layouts[$r['layout_id']] ?? null;
                if ( !$l || (int)$l['status'] !== self::PUBLISHED )
                    $row['note'] = 'its layout is not published: passed over';
                else
                    $answer = array( 'rule_id' => $r['id'], 'layout' => $l );
            }
            $tried[] = $row;
            if ( $answer )
                break;
        }
        return array( 'path' => $path, 'node_id' => $node, 'layout_id' => $answer ? (int)$answer['layout']['id'] : 0,
                      'layout_identifier' => $answer ? (string)$answer['layout']['identifier'] : '', 'source' => $answer ? 'rule' : 'none',
                      'rule_id' => $answer ? $answer['rule_id'] : 0, 'request_dependent' => false, 'tried' => $tried );
    }

    public function pathOfNode( int $nodeId ): ?string
    {
        return $this->paths[$nodeId] ?? null;
    }

    public function blockDefinitions(): array
    {
        $out = array();
        foreach ( $this->blockTypes as $id => $t )
            $out[] = array( 'identifier' => (string)$id, 'name' => (string)$t['name'], 'view_types' => array_values( $t['view_types'] ),
                            'parameters' => array_keys( (array)$t['parameters'] ) );
        return $out;
    }

    // ------------------------------------------------------------------ helpers

    private function now(): int
    {
        return (int)call_user_func( $this->clock );
    }

    private function touch( int $layoutId ): void
    {
        if ( isset( $this->layouts[$layoutId] ) )
            $this->layouts[$layoutId]['modified'] = $this->now();
    }

    /** The ids of every block below a block. */
    private function below( int $blockId ): array
    {
        $out = array();
        foreach ( $this->blocks as $id => $b )
            if ( (int)$b['parent_id'] === $blockId )
                $out = array_merge( $out, array( (int)$id ), $this->below( (int)$id ) );
        return $out;
    }

    /** Puts a top-level block at $position of its zone's top level and renumbers it 0..n. */
    private function place( int $blockId, int $zoneId, int $position ): void
    {
        $top = array();
        foreach ( $this->blocks( $zoneId ) as $b )
            if ( (int)$b['parent_id'] === 0 && (int)$b['id'] !== $blockId )
                $top[] = (int)$b['id'];
        array_splice( $top, max( 0, min( $position, count( $top ) ) ), 0, array( $blockId ) );
        foreach ( $top as $i => $id )
            $this->blocks[$id]['position'] = $i;
        $this->touch( (int)$this->zones[$zoneId]['layout_id'] );
    }

    private function renumber( int $zoneId ): void
    {
        $i = 0;
        foreach ( $this->blocks( $zoneId ) as $b )
            if ( (int)$b['parent_id'] === 0 )
                $this->blocks[(int)$b['id']]['position'] = $i++;
    }

    private function clearContent( int $layoutId ): void
    {
        foreach ( $this->zones( $layoutId ) as $z )
        {
            foreach ( $this->blocks( (int)$z['id'] ) as $b )
                unset( $this->blocks[(int)$b['id']] );
            unset( $this->zones[(int)$z['id']] );
        }
    }

    private function copyContent( int $from, int $to ): void
    {
        foreach ( $this->zones( $from ) as $z )
        {
            $zid = ++$this->next;
            $this->zones[$zid] = array( 'id' => $zid, 'layout_id' => $to ) + $z;
            $map = array();
            foreach ( $this->blocks( (int)$z['id'] ) as $b )
            {
                $bid = ++$this->next;
                $map[(int)$b['id']] = $bid;
                $this->blocks[$bid] = array( 'id' => $bid, 'zone_id' => $zid, 'layout_id' => $to ) + $b;
            }
            foreach ( $map as $old => $new )
                if ( (int)$this->blocks[$new]['parent_id'] > 0 )
                    $this->blocks[$new]['parent_id'] = $map[(int)$this->blocks[$new]['parent_id']] ?? 0;
        }
    }
}
