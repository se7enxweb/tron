<?php
/**
 * @copyright Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package tron
 */

/**
 * The write units of the program "layout" (wave B, doc/programs/layout.md), with the layout editor's semantics:
 *
 *   layouts  layout_create, layout_draft_create, layout_draft_publish, layout_draft_discard, layout_delete (published
 *            and draft, for good), layout_copy, layout_update (the name), layout_shared_set
 *   zones    layout_zone_link, layout_zone_unlink (on the draft)
 *   blocks   layout_block_add, layout_block_update, layout_block_move, layout_block_remove (on the draft)
 *   rules    layout_rule_add, layout_rule_update, layout_rule_enable, layout_rule_disable, layout_rule_remove
 *
 * Every one runs only as a planned change: a dry run with tron_plan shows the exact change (a computed plan: the
 * changes, the state they depend on, the effects), then tron_apply with its plan id makes it, if the layout or rule
 * is still exactly as planned. A direct call is refused. The policy is explayouts/edit (a Language limitation is
 * fine), checked for the calling user; a block parameter that names a node is checked with that user's read access.
 *
 * Only drafts change. A published layout is never written: its blocks and zones change on its draft
 * (layout_draft_create), and publishing replaces it. Blocks of a zone linked to a shared layout belong to that shared
 * layout and are refused: unlink the zone, or draft the shared layout itself. Links are read with both halves
 * (linked layout and zone, expLayoutsZone::isLinked()) and always point at the shared layout's published row.
 *
 * The source is the environment service "layout.edit" (a tronLayoutEditSource), else the kernel's when Exponential
 * Layouts is there.
 */
final class tronLayoutEditTools
{
    const EDIT = array( 'explayouts', 'edit' );
    const TOOLS = array( 'layout_create', 'layout_draft_create', 'layout_draft_publish', 'layout_draft_discard',
                         'layout_delete', 'layout_copy', 'layout_update', 'layout_shared_set', 'layout_zone_link', 'layout_zone_unlink',
                         'layout_block_add', 'layout_block_update', 'layout_block_move', 'layout_block_remove',
                         'layout_rule_add', 'layout_rule_update', 'layout_rule_enable', 'layout_rule_disable', 'layout_rule_remove' );
    /** The longest parameter value stored (bytes) */
    const MAX_VALUE = 65536;

    /** @var array plan markers: id => WeakReference of the call context whose plan was just computed */
    private static $planned = array();

    public static function register( tronRegistry $registry, tronEnvironment $env ): void
    {
        $source = $env->has( 'layout.edit' ) ? $env->get( 'layout.edit' ) : null;
        if ( $source === null && class_exists( 'expLayoutsLayout' ) && class_exists( 'expLayoutsCoreLayoutService' ) )
            $source = new tronLayoutEditKernelSource();
        if ( !$source instanceof tronLayoutEditSource || !$source->available() )
        {
            foreach ( self::TOOLS as $t )
                $registry->unavailable( $t, $source instanceof tronLayoutEditSource ? $source->reason() : 'needs Exponential Layouts (explayouts, explayouts_core) in an Exponential installation, or a layout edit source' );
            return;
        }

        $layoutId = array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 2147483647, 'description' => 'The layout: the id of its published or draft row (or give identifier).' );
        $identifier = array( 'type' => 'string', 'pattern' => '^[A-Za-z0-9_.-]{1,150}$', 'description' => 'The layout identifier (or give layout_id).' );
        $zone = array( 'type' => 'string', 'pattern' => '^[A-Za-z0-9_.-]{1,100}$', 'description' => 'A zone identifier of the layout (layout_read lists them).' );
        $blockId = array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 2147483647, 'description' => 'A block of the layout\'s draft (layout_read draft=true lists them).' );
        $ruleId = array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 2147483647, 'description' => 'The rule (layout_rule_list lists them).' );
        $position = array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 1000, 'description' => '1 is first; default: last.' );
        $params = array( 'type' => 'object', 'maxProperties' => 100, 'description' => 'name => value, checked against the block type\'s parameters (layout_block_definitions): text as text, integers within their range, a checkbox true/false, a select one of its options, a multiselect a list of them, a node a node id you may read.' );
        $pair = array( 'type' => 'object', 'additionalProperties' => false, 'required' => array( 'type', 'value' ), 'properties' => array(
            'type' => array( 'type' => 'string', 'pattern' => '^[a-z_]{1,50}$' ), 'value' => array( 'type' => 'string', 'maxLength' => 1000 ) ) );
        $targets = array( 'type' => 'array', 'minItems' => 1, 'maxItems' => 20, 'items' => $pair,
                          'description' => 'What pages the rule names: path (a URL alias without leading slash, e.g. Fit-Healthy), path_prefix, path_info_prefix (with leading slash), path_regex, node, subtree (node ids), route, module, module_view.' );
        $conditions = array( 'type' => 'array', 'maxItems' => 20, 'items' => $pair,
                             'description' => 'Further conditions, all must hold: siteaccess, class, query_parameter, route_parameter, time.' );
        $layoutProps = array( 'layout_id' => $layoutId, 'identifier' => $identifier );

        $define = function ( string $unit, array $d ) use ( $registry, $source ) {
            $plan = $d['plan'];
            $run = $d['run'];
            unset( $d['plan'], $d['run'] );
            $d['policy'] = self::EDIT;
            $d['limitedOk'] = true;
            $d['idempotent'] = false;
            $d['plan'] = function ( array $a, tronCallContext $ctx ) use ( $plan, $source ) {
                $p = $plan( $source, $a, $ctx );
                self::mark( $ctx, $a );
                return array( 'changes' => $p['changes'], 'state' => $p['state'], 'effects' => $p['effects'] );
            };
            $name = tronUnitCatalog::byId( $unit )['tool'] ?? $unit;
            $d['handler'] = function ( array $a, tronCallContext $ctx ) use ( $plan, $run, $source, $name ) {
                $p = $plan( $source, $a, $ctx );
                if ( !self::marked( $ctx, $a ) )
                    throw new tronToolError( "$name runs only as a planned change: make a dry run with tron_plan, read it, then tron_apply it with its plan id." );
                return $run( $source, $a, $ctx, $p );
            };
            $registry->tool( tronTool::define( tronUnitProgram::writeUnit( $unit, $d ) ) );
        };

        // ---------------------------------------------------------------- layouts

        $define( 'layout.create', array(
            'title' => 'Create a layout', 'destructive' => false,
            'description' => 'Makes a new layout of a layout type (explayouts.ini [LayoutType_*]) as a draft, with the zones of its type and no blocks. Add blocks with layout_block_add, publish it with layout_draft_publish; a rule (layout_rule_add) then gives pages the published layout.',
            'inputSchema' => array( 'type' => 'object', 'additionalProperties' => false, 'required' => array( 'identifier', 'name', 'layout_type' ), 'properties' => array(
                'identifier' => array( 'type' => 'string', 'pattern' => '^[a-z0-9][a-z0-9_]{0,99}$', 'description' => 'The new layout\'s identifier: a-z, 0-9 and _.' ),
                'name' => array( 'type' => 'string', 'minLength' => 1, 'maxLength' => 255 ),
                'layout_type' => array( 'type' => 'string', 'pattern' => '^[A-Za-z0-9_]{1,100}$', 'description' => 'A layout type, e.g. layout_2 (layout_types: see the error of an unknown one, or explayouts.ini).' ),
                'shared' => array( 'type' => 'boolean', 'default' => false, 'description' => 'A shared layout\'s zones can be linked into other layouts (a header and footer).' ),
            ) ),
            'plan' => function ( tronLayoutEditSource $s, array $a, tronCallContext $ctx ) {
                $ident = (string)$a['identifier'];
                foreach ( array( tronLayoutEditSource::PUBLISHED, tronLayoutEditSource::DRAFT ) as $st )
                    if ( $s->layoutByIdentifier( $ident, $st ) )
                        throw new tronToolError( "There is a layout '$ident' already" );
                $types = $s->layoutTypes();
                $type = (string)$a['layout_type'];
                if ( !isset( $types[$type] ) )
                    throw new tronToolError( "There is no layout type '$type'", array( 'layout_types' => array_keys( $types ) ) );
                $changes = array( array( 'kind' => 'layout', 'op' => 'create', 'target' => "layout $ident", 'status' => 'draft', 'name' => (string)$a['name'],
                                         'layout_type' => $type, 'shared' => (bool)$a['shared'] ) );
                foreach ( (array)$types[$type]['zones'] as $z )
                    $changes[] = array( 'kind' => 'zone', 'op' => 'create', 'target' => "layout $ident", 'zone' => (string)$z );
                $effects = array( "a new layout draft with the " . count( (array)$types[$type]['zones'] ) . " zones of $type and no blocks; no page shows it until it is published and a rule gives it to pages" );
                if ( $types[$type]['group'] !== 'site' )
                    $effects[] = "$type is a layout type of the group {$types[$type]['group']}: never resolved for a site page";
                return array( 'changes' => $changes, 'state' => array( 'identifier' => $ident, 'exists' => false, 'zones' => array_values( (array)$types[$type]['zones'] ) ),
                              'effects' => $effects );
            },
            'run' => function ( tronLayoutEditSource $s, array $a, tronCallContext $ctx, array $p ) {
                $row = $s->createLayout( (string)$a['identifier'], (string)$a['name'], (string)$a['layout_type'], (bool)$a['shared'] );
                return self::layoutOut( $s, 'create', $row, $p['changes'] );
            },
        ) );

        $define( 'layout.draft_create', array(
            'title' => 'Open a layout draft', 'destructive' => false,
            'description' => 'Makes a draft of a published layout: a copy of its zones, links, blocks, parameters and collections, which the zone and block units change. The published layout stays as it is until layout_draft_publish. A layout has at most one draft.',
            'inputSchema' => array( 'type' => 'object', 'additionalProperties' => false, 'properties' => $layoutProps ),
            'plan' => function ( tronLayoutEditSource $s, array $a, tronCallContext $ctx ) {
                $l = self::layout( $s, $a );
                if ( $l['draft'] )
                    throw new tronToolError( "The layout '{$l['identifier']}' has a draft already (id {$l['draft']['id']}); change it with the zone and block units, publish or discard it" );
                if ( !$l['published'] )
                    throw new tronToolError( "The layout '{$l['identifier']}' has no published version" );
                $snap = self::snapshot( $s, $l['published'] );
                $effects = array( 'a draft of the layout with ' . $snap['counts']['zones'] . ' zones and ' . $snap['counts']['blocks'] . ' blocks, copied from the published layout; the published layout stays as it is until layout_draft_publish' );
                if ( $l['published']['shared'] )
                    $effects[] = 'this layout is shared: publishing its draft later changes the zones linked to it in ' . count( $s->linkingZones( (int)$l['published']['id'] ) ) . ' zone(s) of other layouts';
                return array( 'changes' => array( array( 'kind' => 'layout', 'op' => 'create_draft', 'target' => "layout {$l['identifier']}", 'from_layout_id' => (int)$l['published']['id'] ) ),
                              'state' => array( 'published' => $snap['hash'], 'draft' => null ), 'effects' => $effects );
            },
            'run' => function ( tronLayoutEditSource $s, array $a, tronCallContext $ctx, array $p ) {
                $l = self::layout( $s, $a );
                return self::layoutOut( $s, 'create_draft', $s->createDraft( (int)$l['published']['id'] ), $p['changes'] );
            },
        ) );

        $define( 'layout.draft_publish', array(
            'title' => 'Publish a layout draft', 'destructive' => false,
            'description' => 'Publishes the layout\'s draft: its zones and blocks become the published layout (the published row keeps its id, so its rules stay), the draft is gone, and the resolver cache is cleared. A shared layout\'s new zones show in every zone linked to it.',
            'inputSchema' => array( 'type' => 'object', 'additionalProperties' => false, 'properties' => $layoutProps ),
            'plan' => function ( tronLayoutEditSource $s, array $a, tronCallContext $ctx ) {
                $l = self::draftLayout( $s, $a );
                $draft = self::snapshot( $s, $l['draft'] );
                $pub = $l['published'] ? self::snapshot( $s, $l['published'] ) : null;
                $changes = array( array( 'kind' => 'layout', 'op' => 'publish', 'target' => "layout {$l['identifier']}", 'draft_id' => (int)$l['draft']['id'],
                                         'published_id' => $l['published'] ? (int)$l['published']['id'] : null ) );
                foreach ( self::zoneDiff( $pub, $draft ) as $c )
                    $changes[] = $c;
                foreach ( $draft['zones'] as $z )
                    if ( $z['linked_layout_id'] > 0 && $z['linked_zone'] !== '' )
                    {
                        $t = $s->layoutById( (int)$z['linked_layout_id'] );
                        if ( !$t || $t['status'] !== tronLayoutEditSource::PUBLISHED || !$t['shared'] )
                            throw new tronToolError( "The zone '{$z['identifier']}' links to layout {$z['linked_layout_id']}, which is not a published shared layout any more: unlink it (layout_zone_unlink) or link it again first" );
                    }
                $effects = array( $pub ? 'the published layout (id ' . $l['published']['id'] . ') takes the zones and blocks of the draft; the draft row is removed' : 'the draft becomes the published layout (id ' . $l['draft']['id'] . ')',
                                  'the resolver cache and the template block caches are cleared, so pages show the new layout at once' );
                $rules = array();
                foreach ( $s->rules() as $r )
                    if ( $r['enabled'] && $l['published'] && (int)$r['layout_id'] === (int)$l['published']['id'] )
                        $rules[] = (int)$r['id'];
                if ( $rules )
                    $effects[] = 'pages given this layout by the enabled rule(s) ' . implode( ', ', $rules ) . ' show it';
                if ( $l['draft']['shared'] && $l['published'] )
                {
                    $linking = $s->linkingZones( (int)$l['published']['id'] );
                    if ( $linking )
                        $effects[] = 'this layout is shared: ' . count( $linking ) . ' zone(s) of other layouts linked to it show the new blocks (' . implode( ', ', array_map( function ( $z ) { return $z['identifier'] . '/' . $z['zone']; }, array_slice( $linking, 0, 10 ) ) ) . ')';
                }
                return array( 'changes' => $changes, 'state' => array( 'draft' => $draft['hash'], 'published' => $pub ? $pub['hash'] : null ), 'effects' => $effects );
            },
            'run' => function ( tronLayoutEditSource $s, array $a, tronCallContext $ctx, array $p ) {
                $l = self::draftLayout( $s, $a );
                return self::layoutOut( $s, 'publish', $s->publishDraft( (int)$l['draft']['id'] ), $p['changes'] );
            },
        ) );

        $define( 'layout.draft_discard', array(
            'title' => 'Discard a layout draft', 'destructive' => true,
            'description' => 'Removes the layout\'s draft and every change on it. The published layout stays as it is; a layout that was never published is removed with its draft (its rules are disabled).',
            'inputSchema' => array( 'type' => 'object', 'additionalProperties' => false, 'properties' => $layoutProps ),
            'plan' => function ( tronLayoutEditSource $s, array $a, tronCallContext $ctx ) {
                $l = self::draftLayout( $s, $a );
                $snap = self::snapshot( $s, $l['draft'] );
                $changes = array( array( 'kind' => 'layout', 'op' => 'delete', 'target' => "layout {$l['identifier']}", 'layout_id' => (int)$l['draft']['id'], 'status' => 'draft',
                                         'zones' => $snap['counts']['zones'], 'blocks' => $snap['counts']['blocks'] ) );
                $effects = array( $l['published'] ? 'the published layout (id ' . $l['published']['id'] . ') stays as it is' : 'the layout was never published: it is removed with its draft' );
                if ( !$l['published'] )
                    foreach ( $s->rules() as $r )
                        if ( (int)$r['layout_id'] === (int)$l['draft']['id'] && $r['enabled'] )
                            $changes[] = array( 'kind' => 'rule', 'op' => 'update', 'target' => 'rule ' . $r['id'], 'field' => 'enabled', 'from' => true, 'to' => false );
                return array( 'changes' => $changes, 'state' => array( 'draft' => $snap['hash'], 'published' => $l['published'] ? (int)$l['published']['id'] : null ), 'effects' => $effects );
            },
            'run' => function ( tronLayoutEditSource $s, array $a, tronCallContext $ctx, array $p ) {
                $l = self::draftLayout( $s, $a );
                $s->discardDraft( (int)$l['draft']['id'] );
                $out = array( 'op' => 'discard', 'layout_id' => $l['published'] ? (int)$l['published']['id'] : (int)$l['draft']['id'], 'identifier' => $l['identifier'],
                              'status' => 'discarded', 'changes' => $p['changes'] );
                if ( $l['published'] )
                    $out['layout'] = self::shape( $s, $s->layoutById( (int)$l['published']['id'] ) );
                return $out;
            },
        ) );

        $define( 'layout.delete', array(
            'title' => 'Delete a layout', 'destructive' => true,
            'description' => 'Removes a layout for good: its published row and its draft, with their zones, blocks, block parameters, translations and collections, through the installation\'s own layout delete (the resolver cache is cleared). Refused while rules point to it (with_rules=true removes them in the same plan), while zones of other layouts link to it (unlink_zones=true unlinks them in the same plan), and for a layout the resolver falls back to (DefaultLayout).',
            'inputSchema' => array( 'type' => 'object', 'additionalProperties' => false, 'properties' => $layoutProps + array(
                'with_rules' => array( 'type' => 'boolean', 'default' => false, 'description' => 'Remove the rules that point to the layout, in the same plan.' ),
                'unlink_zones' => array( 'type' => 'boolean', 'default' => false, 'description' => 'Unlink the zones of other layouts that link to it (they show their own blocks again), in the same plan.' ),
            ) ),
            'plan' => function ( tronLayoutEditSource $s, array $a, tronCallContext $ctx ) {
                $l = self::layout( $s, $a );
                $defaults = $s->defaultLayouts();
                if ( isset( $defaults[$l['identifier']] ) )
                    throw new tronToolError( "The layout '{$l['identifier']}' is the layout the resolver falls back to ({$defaults[$l['identifier']]}); name another layout there first" );
                $rows = array_values( array_filter( array( $l['draft'], $l['published'] ) ) );
                $ids = array_map( function ( $r ) { return (int)$r['id']; }, $rows );
                $rules = array();
                foreach ( $s->rules() as $r )
                    if ( in_array( (int)$r['layout_id'], $ids, true ) )
                        $rules[] = $r;
                if ( $rules && !$a['with_rules'] )
                    throw new tronToolError( "The layout '{$l['identifier']}' is given to pages by the rule(s) " . implode( ', ', array_column( $rules, 'id' ) )
                                             . ': give them another layout (layout_rule_update), remove them, or delete with with_rules=true to remove them in the same plan',
                                             array( 'rules' => array_map( 'intval', array_column( $rules, 'id' ) ) ) );
                $linking = array();
                foreach ( $ids as $id )
                    foreach ( $s->linkingZones( $id ) as $z )
                        if ( (string)$z['identifier'] !== $l['identifier'] )
                            $linking[] = $z;
                if ( $linking && !$a['unlink_zones'] )
                    throw new tronToolError( "The shared layout '{$l['identifier']}' is linked from " . count( $linking ) . ' zone(s) of other layouts ('
                                             . implode( ', ', array_map( function ( $z ) { return $z['identifier'] . '/' . $z['zone']; }, array_slice( $linking, 0, 20 ) ) )
                                             . '): unlink them first (layout_zone_unlink on their drafts), or delete with unlink_zones=true to unlink them in the same plan',
                                             array( 'linked_from' => $linking ) );
                $changes = array();
                $state = array();
                $enabled = array();
                foreach ( $rules as $r )
                {
                    $changes[] = array( 'kind' => 'rule', 'op' => 'remove', 'target' => 'rule ' . $r['id'], 'layout_id' => (int)$r['layout_id'], 'enabled' => $r['enabled'],
                                        'targets' => self::plainPairs( $r['targets'] ) );
                    if ( $r['enabled'] )
                        $enabled[] = (int)$r['id'];
                }
                foreach ( $linking as $z )
                    $changes[] = array( 'kind' => 'zone', 'op' => 'unlink', 'target' => "layout {$z['identifier']}", 'layout_id' => (int)$z['layout_id'], 'zone' => (string)$z['zone'] );
                foreach ( $rows as $row )
                {
                    $snap = self::snapshot( $s, $row );
                    $blockIds = array();
                    foreach ( $snap['zones'] as $z )
                        foreach ( $z['blocks'] as $b )
                            $blockIds[] = (int)$b['id'];
                    $changes[] = array( 'kind' => 'layout', 'op' => 'delete', 'target' => "layout {$l['identifier']}", 'layout_id' => (int)$row['id'],
                                        'status' => $row['status'] === tronLayoutEditSource::PUBLISHED ? 'published' : 'draft',
                                        'zones' => $snap['counts']['zones'], 'blocks' => $snap['counts']['blocks'] ) + $s->blockData( $blockIds );
                    $state[] = $snap['hash'];
                }
                $effects = array( 'the layout ' . $l['identifier'] . ' is removed for good (' . implode( ' and ', array_map( function ( $r ) { return ( $r['status'] === tronLayoutEditSource::PUBLISHED ? 'published' : 'draft' ) . ' ' . $r['id']; }, $rows ) )
                                  . '); the resolver cache and the template block caches are cleared' );
                if ( $enabled )
                    $effects[] = 'the pages of the enabled rule(s) ' . implode( ', ', $enabled ) . ' get the next matching rule\'s layout, or the default layout';
                if ( $linking )
                    $effects[] = count( $linking ) . ' zone(s) of other layouts are unlinked and show their own blocks again';
                return array( 'changes' => $changes, 'state' => array( 'rows' => $state, 'rules' => array_map( function ( $r ) { return self::ruleHash( $r ); }, $rules ), 'linking' => $linking ), 'effects' => $effects );
            },
            'run' => function ( tronLayoutEditSource $s, array $a, tronCallContext $ctx, array $p ) {
                $l = self::layout( $s, $a );
                foreach ( $p['changes'] as $c )
                    if ( $c['kind'] === 'rule' )
                        $s->removeRule( (int)substr( $c['target'], 5 ) );
                foreach ( $p['changes'] as $c )
                    if ( $c['kind'] === 'zone' )
                        foreach ( $s->zones( (int)$c['layout_id'] ) as $z )
                            if ( (string)$z['identifier'] === (string)$c['zone'] && self::link( $z ) !== null )
                                $s->unlinkZone( (int)$z['id'] );
                foreach ( array( $l['draft'], $l['published'] ) as $row )
                    if ( $row )
                        $s->deleteLayout( (int)$row['id'] );
                return array( 'op' => 'delete', 'layout_id' => (int)( $l['published']['id'] ?? $l['draft']['id'] ), 'identifier' => $l['identifier'], 'status' => 'deleted',
                              'changes' => $p['changes'] );
            },
        ) );

        $define( 'layout.copy', array(
            'title' => 'Copy a layout', 'destructive' => false,
            'description' => 'Copies a published layout to a new layout, as a draft with a new identifier and name: its zones, zone links, blocks, parameters and collections. Change the draft with the zone and block units and publish it with layout_draft_publish. Rules are not copied.',
            'inputSchema' => array( 'type' => 'object', 'additionalProperties' => false, 'required' => array( 'new_identifier', 'name' ), 'properties' => $layoutProps + array(
                'new_identifier' => array( 'type' => 'string', 'pattern' => '^[a-z0-9][a-z0-9_]{0,99}$', 'description' => 'The copy\'s identifier: a-z, 0-9 and _.' ),
                'name' => array( 'type' => 'string', 'minLength' => 1, 'maxLength' => 255 ),
                'shared' => array( 'type' => 'boolean', 'default' => false, 'description' => 'Whether the copy is a shared layout (default: not shared, also for a copy of a shared layout).' ),
            ) ),
            'plan' => function ( tronLayoutEditSource $s, array $a, tronCallContext $ctx ) {
                $l = self::layout( $s, $a );
                if ( !$l['published'] )
                    throw new tronToolError( "The layout '{$l['identifier']}' has no published version to copy; publish it first, or copy another layout" );
                $new = (string)$a['new_identifier'];
                foreach ( array( tronLayoutEditSource::PUBLISHED, tronLayoutEditSource::DRAFT ) as $st )
                    if ( $s->layoutByIdentifier( $new, $st ) )
                        throw new tronToolError( "There is a layout '$new' already" );
                $snap = self::snapshot( $s, $l['published'] );
                $linked = array();
                foreach ( $snap['zones'] as $z )
                    if ( ( $k = self::link( $z ) ) !== null )
                    {
                        $t = $s->layoutById( $k['layout_id'] );
                        $linked[] = $z['identifier'] . ' -> ' . ( $t ? $t['identifier'] : $k['layout_id'] ) . '/' . $k['zone'];
                    }
                $changes = array( array( 'kind' => 'layout', 'op' => 'copy', 'target' => "layout $new", 'from_layout_id' => (int)$l['published']['id'], 'from' => $l['identifier'],
                                         'status' => 'draft', 'name' => (string)$a['name'], 'shared' => (bool)$a['shared'],
                                         'zones' => $snap['counts']['zones'], 'blocks' => $snap['counts']['blocks'], 'linked_zones' => $linked ) );
                return array( 'changes' => $changes, 'state' => array( 'source' => $snap['hash'], 'exists' => false ),
                              'effects' => array( "a new layout draft $new with the zones, links and blocks of {$l['identifier']}; no page shows it until it is published and a rule gives it to pages; rules are not copied" ) );
            },
            'run' => function ( tronLayoutEditSource $s, array $a, tronCallContext $ctx, array $p ) {
                $l = self::layout( $s, $a );
                $row = $s->copyLayout( (int)$l['published']['id'], (string)$a['new_identifier'], (string)$a['name'], (bool)$a['shared'] );
                return self::layoutOut( $s, 'copy', $row, $p['changes'] );
            },
        ) );

        $define( 'layout.update', array(
            'title' => 'Rename a layout', 'destructive' => false,
            'description' => 'Changes the name of the layout\'s draft (the name editors see). The published layout takes it when the draft is published. The identifier never changes: rules and DefaultLayout settings name it.',
            'inputSchema' => array( 'type' => 'object', 'additionalProperties' => false, 'required' => array( 'name' ), 'properties' => $layoutProps + array(
                'name' => array( 'type' => 'string', 'minLength' => 1, 'maxLength' => 255 ),
            ) ),
            'plan' => function ( tronLayoutEditSource $s, array $a, tronCallContext $ctx ) {
                $l = self::draftLayout( $s, $a );
                $name = (string)$a['name'];
                if ( (string)$l['draft']['name'] === $name )
                    throw new tronToolError( "Nothing to change: the draft of '{$l['identifier']}' is named '$name' already" );
                return array( 'changes' => array( array( 'kind' => 'layout', 'op' => 'update', 'target' => "layout {$l['identifier']}", 'layout_id' => (int)$l['draft']['id'],
                                                         'field' => 'name', 'from' => (string)$l['draft']['name'], 'to' => $name ) ),
                              'state' => array( 'draft' => self::snapshot( $s, $l['draft'] )['hash'] ),
                              'effects' => array( 'the draft is renamed; the published layout takes the name when the draft is published' ) );
            },
            'run' => function ( tronLayoutEditSource $s, array $a, tronCallContext $ctx, array $p ) {
                $l = self::draftLayout( $s, $a );
                $s->updateLayout( (int)$l['draft']['id'], array( 'name' => (string)$a['name'] ) );
                return self::layoutOut( $s, 'update', $s->layoutById( (int)$l['draft']['id'] ), $p['changes'] );
            },
        ) );

        $define( 'layout.shared_set', array(
            'title' => 'Mark a layout shared or not shared', 'destructive' => false,
            'description' => 'Marks the layout\'s draft as a shared layout (its zones can be linked into other layouts: a header, a footer) or not shared. The published layout takes it when the draft is published. Not shared is refused while zones of other layouts link to the layout.',
            'inputSchema' => array( 'type' => 'object', 'additionalProperties' => false, 'required' => array( 'shared' ), 'properties' => $layoutProps + array(
                'shared' => array( 'type' => 'boolean' ),
            ) ),
            'plan' => function ( tronLayoutEditSource $s, array $a, tronCallContext $ctx ) {
                $l = self::draftLayout( $s, $a );
                $shared = (bool)$a['shared'];
                if ( (bool)$l['draft']['shared'] === $shared )
                    throw new tronToolError( "Nothing to change: the draft of '{$l['identifier']}' is " . ( $shared ? 'shared' : 'not shared' ) . ' already' );
                $linking = $l['published'] ? $s->linkingZones( (int)$l['published']['id'] ) : array();
                if ( !$shared && $linking )
                    throw new tronToolError( "The layout '{$l['identifier']}' is linked from " . count( $linking ) . ' zone(s) of other layouts ('
                                             . implode( ', ', array_map( function ( $z ) { return $z['identifier'] . '/' . $z['zone']; }, array_slice( $linking, 0, 20 ) ) )
                                             . '): unlink them first (layout_zone_unlink on their drafts)', array( 'linked_from' => $linking ) );
                return array( 'changes' => array( array( 'kind' => 'layout', 'op' => 'update', 'target' => "layout {$l['identifier']}", 'layout_id' => (int)$l['draft']['id'],
                                                         'field' => 'shared', 'from' => !$shared, 'to' => $shared ) ),
                              'state' => array( 'draft' => self::snapshot( $s, $l['draft'] )['hash'], 'linking' => $linking ),
                              'effects' => array( $shared ? 'once published, other layouts can link their zones to this layout\'s zones (layout_zone_link)'
                                                          : 'once published, the layout is no longer offered for zone links' ) );
            },
            'run' => function ( tronLayoutEditSource $s, array $a, tronCallContext $ctx, array $p ) {
                $l = self::draftLayout( $s, $a );
                $s->updateLayout( (int)$l['draft']['id'], array( 'shared' => (bool)$a['shared'] ) );
                return self::layoutOut( $s, 'shared_set', $s->layoutById( (int)$l['draft']['id'] ), $p['changes'] );
            },
        ) );

        // ---------------------------------------------------------------- zones

        $define( 'zone.link', array(
            'title' => 'Link a zone to a shared layout', 'destructive' => false,
            'description' => 'Makes a zone of the layout\'s draft show the blocks of a zone of a published shared layout (a header, a footer), as the layout editor\'s "link zone" does. The zone\'s own blocks stay stored but are not shown while it is linked.',
            'inputSchema' => array( 'type' => 'object', 'additionalProperties' => false, 'required' => array( 'zone', 'shared_layout' ), 'properties' => $layoutProps + array(
                'zone' => $zone,
                'shared_layout' => array( 'type' => array( 'string', 'integer' ), 'description' => 'The shared layout: its identifier or the id of its published row (layout_list shared=true).' ),
                'shared_zone' => $zone + array( 'description' => 'The zone of the shared layout; default: the same identifier as zone.' ),
            ) ),
            'plan' => function ( tronLayoutEditSource $s, array $a, tronCallContext $ctx ) {
                $l = self::draftLayout( $s, $a );
                $snap = self::snapshot( $s, $l['draft'] );
                $z = self::zone( $snap, (string)$a['zone'], $l['identifier'] );
                $ref = (string)$a['shared_layout'];
                $target = ctype_digit( $ref ) ? $s->layoutById( (int)$ref ) : $s->layoutByIdentifier( $ref, tronLayoutEditSource::PUBLISHED );
                if ( $target && $target['status'] !== tronLayoutEditSource::PUBLISHED )
                    $target = $s->layoutByIdentifier( (string)$target['identifier'], tronLayoutEditSource::PUBLISHED );
                if ( !$target )
                    throw new tronToolError( "There is no published layout '$ref'" );
                if ( !$target['shared'] )
                    throw new tronToolError( "The layout '{$target['identifier']}' is not shared; only a shared layout's zones can be linked" );
                if ( (string)$target['identifier'] === $l['identifier'] )
                    throw new tronToolError( 'A layout cannot link to itself' );
                $sharedZone = (string)( $a['shared_zone'] ?? $a['zone'] );
                $found = false;
                foreach ( $s->zones( (int)$target['id'] ) as $tz )
                    $found = $found || (string)$tz['identifier'] === $sharedZone;
                if ( !$found )
                    throw new tronToolError( "The shared layout '{$target['identifier']}' has no zone '$sharedZone'",
                                             array( 'zones' => array_column( $s->zones( (int)$target['id'] ), 'identifier' ) ) );
                $from = self::link( $z );
                $to = array( 'layout_id' => (int)$target['id'], 'zone' => $sharedZone );
                if ( $from === $to )
                    throw new tronToolError( "Nothing to change: the zone '{$z['identifier']}' links to {$target['identifier']}/$sharedZone already" );
                $own = count( $z['blocks'] );
                return array( 'changes' => array( array( 'kind' => 'zone', 'op' => 'link', 'target' => "layout {$l['identifier']} zone {$z['identifier']}", 'from' => $from, 'to' => $to + array( 'layout_identifier' => (string)$target['identifier'] ) ) ),
                              'state' => array( 'draft' => $snap['hash'], 'shared' => array( (int)$target['id'], (int)$target['modified'] ) ),
                              'effects' => array( "the zone shows the blocks of {$target['identifier']}/$sharedZone, and every change published to that shared layout"
                                                  . ( $own ? "; its $own own block(s) stay stored but are not shown while it is linked" : '' ), 'the published layout changes only when the draft is published' ),
                              'zone_id' => (int)$z['id'], 'to' => $to );
            },
            'run' => function ( tronLayoutEditSource $s, array $a, tronCallContext $ctx, array $p ) {
                $s->linkZone( $p['zone_id'], $p['to']['layout_id'], $p['to']['zone'] );
                return self::layoutOut( $s, 'zone_link', self::draftLayout( $s, $a )['draft'], $p['changes'] );
            },
        ) );

        $define( 'zone.unlink', array(
            'title' => 'Unlink a zone', 'destructive' => false,
            'description' => 'Makes a linked zone of the layout\'s draft show its own blocks again instead of the shared layout\'s.',
            'inputSchema' => array( 'type' => 'object', 'additionalProperties' => false, 'required' => array( 'zone' ), 'properties' => $layoutProps + array( 'zone' => $zone ) ),
            'plan' => function ( tronLayoutEditSource $s, array $a, tronCallContext $ctx ) {
                $l = self::draftLayout( $s, $a );
                $snap = self::snapshot( $s, $l['draft'] );
                $z = self::zone( $snap, (string)$a['zone'], $l['identifier'] );
                $from = self::link( $z );
                if ( $from === null )
                    throw new tronToolError( "Nothing to change: the zone '{$z['identifier']}' is not linked" );
                return array( 'changes' => array( array( 'kind' => 'zone', 'op' => 'unlink', 'target' => "layout {$l['identifier']} zone {$z['identifier']}", 'from' => $from, 'to' => null ) ),
                              'state' => array( 'draft' => $snap['hash'] ),
                              'effects' => array( 'the zone shows its own ' . count( $z['blocks'] ) . ' block(s) again', 'the published layout changes only when the draft is published' ),
                              'zone_id' => (int)$z['id'] );
            },
            'run' => function ( tronLayoutEditSource $s, array $a, tronCallContext $ctx, array $p ) {
                $s->unlinkZone( $p['zone_id'] );
                return self::layoutOut( $s, 'zone_unlink', self::draftLayout( $s, $a )['draft'], $p['changes'] );
            },
        ) );

        // ---------------------------------------------------------------- blocks

        $define( 'block.add', array(
            'title' => 'Add a block', 'destructive' => false,
            'description' => 'Adds a block of a block type (layout_block_definitions) at the top level of a zone of the layout\'s draft, with a view type, an item view type and parameters checked against the block type. A zone linked to a shared layout is refused: its blocks belong to the shared layout.',
            'inputSchema' => array( 'type' => 'object', 'additionalProperties' => false, 'required' => array( 'zone', 'definition' ), 'properties' => $layoutProps + array(
                'zone' => $zone,
                'definition' => array( 'type' => 'string', 'pattern' => '^[A-Za-z0-9_.-]{1,100}$', 'description' => 'The block type, e.g. title, html, list.' ),
                'name' => array( 'type' => 'string', 'maxLength' => 255, 'description' => 'The block\'s name in the editor.' ),
                'view_type' => array( 'type' => 'string', 'pattern' => '^[A-Za-z0-9_.-]{1,100}$', 'description' => 'One of the block type\'s view types; default: default, else its first.' ),
                'item_view_type' => array( 'type' => 'string', 'pattern' => '^[A-Za-z0-9_.-]{0,100}$' ),
                'parameters' => $params, 'position' => $position,
            ) ),
            'plan' => function ( tronLayoutEditSource $s, array $a, tronCallContext $ctx ) {
                $l = self::draftLayout( $s, $a );
                $snap = self::snapshot( $s, $l['draft'] );
                $z = self::zone( $snap, (string)$a['zone'], $l['identifier'] );
                self::notLinked( $s, $z );
                $types = $s->blockTypes();
                $def = (string)$a['definition'];
                $bt = self::blockType( $s, $types, $def, (string)$l['draft']['layout_type'] );
                $view = isset( $a['view_type'] ) ? (string)$a['view_type'] : ( in_array( 'default', $bt['view_types'], true ) || !$bt['view_types'] ? 'default' : (string)$bt['view_types'][0] );
                self::viewType( $bt, $def, $view );
                $item = (string)( $a['item_view_type'] ?? '' );
                self::itemViewType( $bt, $def, $item );
                $values = self::parameters( $s, $bt, $def, (array)( $a['parameters'] ?? array() ), $ctx->principal->userId, false );
                $top = self::topLevel( $z['blocks'] );
                $pos = isset( $a['position'] ) ? min( (int)$a['position'], count( $top ) + 1 ) : count( $top ) + 1;
                return array( 'changes' => array( array( 'kind' => 'block', 'op' => 'add', 'target' => "layout {$l['identifier']} zone {$z['identifier']}", 'definition' => $def,
                                                         'name' => (string)( $a['name'] ?? '' ), 'view_type' => $view, 'item_view_type' => $item, 'position' => $pos,
                                                         'parameters' => $values ) ),
                              'state' => array( 'draft' => $snap['hash'] ),
                              'effects' => array( "a new {$bt['name']} block at position $pos of {$z['identifier']}" . ( $pos <= count( $top ) ? '; the blocks from there on move down one' : '' ),
                                                  'parameters not given use the block type\'s defaults', 'the published layout changes only when the draft is published' ),
                              'zone_id' => (int)$z['id'], 'view' => $view, 'item' => $item, 'values' => $values, 'position' => $pos );
            },
            'run' => function ( tronLayoutEditSource $s, array $a, tronCallContext $ctx, array $p ) {
                $id = $s->addBlock( $p['zone_id'], (string)$a['definition'], (string)( $a['name'] ?? '' ), $p['view'], $p['item'], $p['values'], $p['position'] - 1 );
                return array( 'block_id' => $id ) + self::layoutOut( $s, 'block_add', self::draftLayout( $s, $a )['draft'], $p['changes'] );
            },
        ) );

        $define( 'block.update', array(
            'title' => 'Change a block', 'destructive' => false,
            'description' => 'Changes a block of a layout draft: its name, view type, item view type and parameters (a parameter given as null goes back to the block type\'s default). Only what differs is changed.',
            'inputSchema' => array( 'type' => 'object', 'additionalProperties' => false, 'required' => array( 'block_id' ), 'properties' => array(
                'block_id' => $blockId,
                'name' => array( 'type' => 'string', 'maxLength' => 255 ),
                'view_type' => array( 'type' => 'string', 'pattern' => '^[A-Za-z0-9_.-]{1,100}$' ),
                'item_view_type' => array( 'type' => 'string', 'pattern' => '^[A-Za-z0-9_.-]{0,100}$' ),
                'parameters' => $params,
            ) ),
            'plan' => function ( tronLayoutEditSource $s, array $a, tronCallContext $ctx ) {
                list( $b, $l, $snap ) = self::draftBlock( $s, (int)$a['block_id'] );
                $bt = self::blockType( $s, $s->blockTypes(), (string)$b['definition'], (string)$l['layout_type'] );
                $changes = array();
                $attrs = array();
                foreach ( array( 'name', 'view_type', 'item_view_type' ) as $f )
                {
                    if ( !isset( $a[$f] ) )
                        continue;
                    $v = (string)$a[$f];
                    if ( $f === 'view_type' )
                        self::viewType( $bt, (string)$b['definition'], $v );
                    if ( $f === 'item_view_type' )
                        self::itemViewType( $bt, (string)$b['definition'], $v );
                    if ( $v !== (string)$b[$f] )
                    {
                        $attrs[$f] = $v;
                        $changes[] = array( 'kind' => 'block', 'op' => 'update', 'target' => 'block ' . $b['id'], 'field' => $f, 'from' => (string)$b[$f], 'to' => $v );
                    }
                }
                $values = self::parameters( $s, $bt, (string)$b['definition'], (array)( $a['parameters'] ?? array() ), $ctx->principal->userId, true );
                $set = array();
                foreach ( $values as $k => $v )
                {
                    $from = array_key_exists( $k, $b['parameters'] ) ? (string)$b['parameters'][$k] : null;
                    if ( $v === $from )
                        continue;
                    $set[$k] = $v;
                    $changes[] = array( 'kind' => 'parameter', 'op' => $v === null ? 'reset' : 'set', 'target' => 'block ' . $b['id'], 'field' => $k, 'from' => $from, 'to' => $v );
                }
                if ( !$changes )
                    throw new tronToolError( 'Nothing to change: every given value equals the block\'s' );
                return array( 'changes' => $changes, 'state' => array( 'draft' => $snap['hash'] ),
                              'effects' => array( 'the published layout changes only when the draft is published' ), 'attrs' => $attrs, 'set' => $set );
            },
            'run' => function ( tronLayoutEditSource $s, array $a, tronCallContext $ctx, array $p ) {
                $b = $s->block( (int)$a['block_id'] );
                $s->updateBlock( (int)$a['block_id'], $p['attrs'], $p['set'] );
                return array( 'block_id' => (int)$a['block_id'] ) + self::layoutOut( $s, 'block_update', $s->layoutById( (int)$b['layout_id'] ), $p['changes'] );
            },
        ) );

        $define( 'block.move', array(
            'title' => 'Move a block', 'destructive' => false,
            'description' => 'Moves a top-level block of a layout draft to another position in its zone, or to a zone of the same draft (default position: last). A linked zone is refused.',
            'inputSchema' => array( 'type' => 'object', 'additionalProperties' => false, 'required' => array( 'block_id' ), 'properties' => array(
                'block_id' => $blockId, 'zone' => $zone + array( 'description' => 'The zone to move it to; default: its own.' ), 'position' => $position,
            ) ),
            'plan' => function ( tronLayoutEditSource $s, array $a, tronCallContext $ctx ) {
                list( $b, $l, $snap ) = self::draftBlock( $s, (int)$a['block_id'] );
                if ( (int)$b['parent_id'] > 0 )
                    throw new tronToolError( "Block {$b['id']} is inside block {$b['parent_id']}; only top-level blocks move between positions and zones here" );
                $fromZone = null;
                foreach ( $snap['zones'] as $z )
                    if ( (int)$z['id'] === (int)$b['zone_id'] )
                        $fromZone = $z;
                $toZone = isset( $a['zone'] ) ? self::zone( $snap, (string)$a['zone'], (string)$l['identifier'] ) : $fromZone;
                self::notLinked( $s, $toZone );
                $fromTop = self::topLevel( $fromZone['blocks'] );
                $fromPos = (int)array_search( (int)$b['id'], array_map( 'intval', array_column( $fromTop, 'id' ) ), true ) + 1;
                $same = (int)$toZone['id'] === (int)$fromZone['id'];
                $count = count( self::topLevel( $toZone['blocks'] ) ) + ( $same ? 0 : 1 );
                $pos = isset( $a['position'] ) ? min( (int)$a['position'], $count ) : $count;
                if ( $same && $pos === $fromPos )
                    throw new tronToolError( "Nothing to change: block {$b['id']} is at position $pos of {$fromZone['identifier']} already" );
                return array( 'changes' => array( array( 'kind' => 'block', 'op' => 'move', 'target' => 'block ' . $b['id'],
                                                         'from' => array( 'zone' => (string)$fromZone['identifier'], 'position' => $fromPos ),
                                                         'to' => array( 'zone' => (string)$toZone['identifier'], 'position' => $pos ) ) ),
                              'state' => array( 'draft' => $snap['hash'] ),
                              'effects' => array( 'the other blocks of the zone(s) close up and make room', 'the published layout changes only when the draft is published' ),
                              'zone_id' => (int)$toZone['id'], 'position' => $pos );
            },
            'run' => function ( tronLayoutEditSource $s, array $a, tronCallContext $ctx, array $p ) {
                $b = $s->block( (int)$a['block_id'] );
                $s->moveBlock( (int)$a['block_id'], $p['zone_id'], $p['position'] - 1 );
                return array( 'block_id' => (int)$a['block_id'] ) + self::layoutOut( $s, 'block_move', $s->layoutById( (int)$b['layout_id'] ), $p['changes'] );
            },
        ) );

        $define( 'block.remove', array(
            'title' => 'Remove a block', 'destructive' => true,
            'description' => 'Removes a block from a layout draft, with its child blocks, parameters and collections. The published layout keeps it until the draft is published.',
            'inputSchema' => array( 'type' => 'object', 'additionalProperties' => false, 'required' => array( 'block_id' ), 'properties' => array( 'block_id' => $blockId ) ),
            'plan' => function ( tronLayoutEditSource $s, array $a, tronCallContext $ctx ) {
                list( $b, $l, $snap ) = self::draftBlock( $s, (int)$a['block_id'] );
                $children = 0;
                foreach ( $snap['zones'] as $z )
                    if ( (int)$z['id'] === (int)$b['zone_id'] )
                        $children = count( self::descendants( $z['blocks'], (int)$b['id'] ) );
                return array( 'changes' => array( array( 'kind' => 'block', 'op' => 'remove', 'target' => 'block ' . $b['id'], 'definition' => (string)$b['definition'],
                                                         'name' => (string)$b['name'], 'children' => $children ) ),
                              'state' => array( 'draft' => $snap['hash'] ),
                              'effects' => array( 'the block' . ( $children ? " and its $children child block(s)" : '' ) . ' are removed from the draft with their parameters and collections',
                                                  'the published layout keeps it until the draft is published' ) );
            },
            'run' => function ( tronLayoutEditSource $s, array $a, tronCallContext $ctx, array $p ) {
                $b = $s->block( (int)$a['block_id'] );
                $s->removeBlock( (int)$a['block_id'] );
                return self::layoutOut( $s, 'block_remove', $s->layoutById( (int)$b['layout_id'] ), $p['changes'] );
            },
        ) );

        // ---------------------------------------------------------------- rules

        $define( 'rule.add', array(
            'title' => 'Add a layout rule', 'destructive' => false,
            'description' => 'Adds a rule that gives pages a published layout: its targets (which pages), conditions (all must hold) and priority (default: above every rule). The rule is disabled unless enabled=true; enable it later with layout_rule_enable. Check what it would do with layout_rule_resolve.',
            'inputSchema' => array( 'type' => 'object', 'additionalProperties' => false, 'required' => array( 'targets' ), 'properties' => $layoutProps + array(
                'targets' => $targets, 'conditions' => $conditions,
                'priority' => array( 'type' => 'integer', 'minimum' => -100000, 'maximum' => 100000, 'description' => 'Higher is tried first; default: above every existing rule.' ),
                'enabled' => array( 'type' => 'boolean', 'default' => false ),
            ) ),
            'plan' => function ( tronLayoutEditSource $s, array $a, tronCallContext $ctx ) {
                $l = self::layout( $s, $a );
                if ( !$l['published'] )
                    throw new tronToolError( "The layout '{$l['identifier']}' has no published version; a rule gives pages a published layout, so publish it first (layout_draft_publish)" );
                $targets = self::pairs( $s, (array)$a['targets'], 'targets' );
                $conditions = self::pairs( $s, (array)( $a['conditions'] ?? array() ), 'conditions' );
                $priority = isset( $a['priority'] ) ? (int)$a['priority'] : $s->nextPriority();
                $enabled = (bool)$a['enabled'];
                $effects = array( $enabled ? 'the resolver tries the rule from now on (the resolver cache is cleared): pages it names get the layout ' . $l['identifier']
                                           : 'the rule is stored disabled: no page changes until layout_rule_enable' );
                $shadow = array();
                foreach ( $s->rules() as $r )
                    if ( $r['enabled'] && (int)$r['priority'] >= $priority )
                        $shadow[] = (int)$r['id'];
                if ( $shadow )
                    $effects[] = 'enabled rules tried before it (priority at least ' . $priority . '): ' . implode( ', ', array_slice( $shadow, 0, 20 ) );
                return array( 'changes' => array( array( 'kind' => 'rule', 'op' => 'add', 'target' => "layout {$l['identifier']}", 'layout_id' => (int)$l['published']['id'],
                                                         'priority' => $priority, 'enabled' => $enabled, 'targets' => $targets, 'conditions' => $conditions ) ),
                              'state' => array( 'layout' => (int)$l['published']['id'], 'rules' => self::rulesHash( $s ), 'next' => $s->nextPriority() ),
                              'effects' => $effects, 'layout_id' => (int)$l['published']['id'], 'priority' => $priority, 'targets' => $targets, 'conditions' => $conditions );
            },
            'run' => function ( tronLayoutEditSource $s, array $a, tronCallContext $ctx, array $p ) {
                $id = $s->addRule( $p['layout_id'], $p['priority'], (bool)$a['enabled'], $p['targets'], $p['conditions'] );
                return self::ruleOut( $s, 'add', $id, $p['changes'] );
            },
        ) );

        $define( 'rule.update', array(
            'title' => 'Change a layout rule', 'destructive' => false,
            'description' => 'Changes a rule: the layout it gives (a published layout), its priority, its targets or its conditions (each list replaces the rule\'s). Whether it is enabled changes only with layout_rule_enable and layout_rule_disable.',
            'inputSchema' => array( 'type' => 'object', 'additionalProperties' => false, 'required' => array( 'rule_id' ), 'properties' => array(
                'rule_id' => $ruleId,
                'layout' => array( 'type' => array( 'string', 'integer' ), 'description' => 'The layout to give: its identifier or the id of its published row.' ),
                'priority' => array( 'type' => 'integer', 'minimum' => -100000, 'maximum' => 100000 ),
                'targets' => $targets, 'conditions' => $conditions,
            ) ),
            'plan' => function ( tronLayoutEditSource $s, array $a, tronCallContext $ctx ) {
                $r = self::rule( $s, (int)$a['rule_id'] );
                $changes = array();
                $attrs = array();
                $t = null;
                $c = null;
                if ( isset( $a['layout'] ) )
                {
                    $ref = (string)$a['layout'];
                    $l = ctype_digit( $ref ) ? $s->layoutById( (int)$ref ) : $s->layoutByIdentifier( $ref, tronLayoutEditSource::PUBLISHED );
                    if ( $l && $l['status'] !== tronLayoutEditSource::PUBLISHED )
                        $l = $s->layoutByIdentifier( (string)$l['identifier'], tronLayoutEditSource::PUBLISHED );
                    if ( !$l )
                        throw new tronToolError( "There is no published layout '$ref'; a rule gives pages a published layout" );
                    if ( (int)$l['id'] !== (int)$r['layout_id'] )
                    {
                        $attrs['layout_id'] = (int)$l['id'];
                        $changes[] = array( 'kind' => 'rule', 'op' => 'update', 'target' => 'rule ' . $r['id'], 'field' => 'layout_id', 'from' => (int)$r['layout_id'], 'to' => (int)$l['id'] );
                    }
                }
                if ( isset( $a['priority'] ) && (int)$a['priority'] !== (int)$r['priority'] )
                {
                    $attrs['priority'] = (int)$a['priority'];
                    $changes[] = array( 'kind' => 'rule', 'op' => 'update', 'target' => 'rule ' . $r['id'], 'field' => 'priority', 'from' => (int)$r['priority'], 'to' => (int)$a['priority'] );
                }
                if ( isset( $a['targets'] ) )
                {
                    $t = self::pairs( $s, (array)$a['targets'], 'targets' );
                    if ( $t !== self::plainPairs( $r['targets'] ) )
                        $changes[] = array( 'kind' => 'rule', 'op' => 'update', 'target' => 'rule ' . $r['id'], 'field' => 'targets', 'from' => self::plainPairs( $r['targets'] ), 'to' => $t );
                    else
                        $t = null;
                }
                if ( isset( $a['conditions'] ) )
                {
                    $c = self::pairs( $s, (array)$a['conditions'], 'conditions' );
                    if ( $c !== self::plainPairs( $r['conditions'] ) )
                        $changes[] = array( 'kind' => 'rule', 'op' => 'update', 'target' => 'rule ' . $r['id'], 'field' => 'conditions', 'from' => self::plainPairs( $r['conditions'] ), 'to' => $c );
                    else
                        $c = null;
                }
                if ( !$changes )
                    throw new tronToolError( 'Nothing to change: every given value equals the rule\'s' );
                return array( 'changes' => $changes, 'state' => array( 'rule' => self::ruleHash( $r ) ),
                              'effects' => array( $r['enabled'] ? 'the rule is enabled: the resolver cache is cleared and pages it names follow the change at once' : 'the rule is disabled: no page changes until it is enabled' ),
                              'attrs' => $attrs, 'targets' => $t, 'conditions' => $c );
            },
            'run' => function ( tronLayoutEditSource $s, array $a, tronCallContext $ctx, array $p ) {
                $s->updateRule( (int)$a['rule_id'], $p['attrs'], $p['targets'], $p['conditions'] );
                return self::ruleOut( $s, 'update', (int)$a['rule_id'], $p['changes'] );
            },
        ) );

        foreach ( array( 'enable' => true, 'disable' => false ) as $verb => $on )
        {
            $define( 'rule.' . $verb, array(
                'title' => ucfirst( $verb ) . ' a layout rule', 'destructive' => false,
                'description' => $on ? 'Enables a disabled rule: the resolver tries it from now on, in the order of its priority (the resolver cache is cleared). Its layout must be published. layout_rule_resolve shows which layout a page gets.'
                                     : 'Disables an enabled rule: the resolver passes it over from now on (the resolver cache is cleared), and the pages it named get the next matching rule or the default layout.',
                'inputSchema' => array( 'type' => 'object', 'additionalProperties' => false, 'required' => array( 'rule_id' ), 'properties' => array( 'rule_id' => $ruleId ) ),
                'plan' => function ( tronLayoutEditSource $s, array $a, tronCallContext $ctx ) use ( $on ) {
                    $r = self::rule( $s, (int)$a['rule_id'] );
                    if ( $r['enabled'] === $on )
                        throw new tronToolError( "Nothing to change: rule {$r['id']} is " . ( $on ? 'enabled' : 'disabled' ) . ' already' );
                    $l = $s->layoutById( (int)$r['layout_id'] );
                    if ( $on && ( !$l || $l['status'] !== tronLayoutEditSource::PUBLISHED ) )
                        throw new tronToolError( "Rule {$r['id']} gives layout {$r['layout_id']}, which is not a published layout; point it at one (layout_rule_update) first" );
                    $targets = implode( ', ', array_map( function ( $t ) { return $t['type'] . ' ' . $t['value']; }, $r['targets'] ) );
                    return array( 'changes' => array( array( 'kind' => 'rule', 'op' => 'update', 'target' => 'rule ' . $r['id'], 'field' => 'enabled', 'from' => !$on, 'to' => $on ) ),
                                  'state' => array( 'rule' => self::ruleHash( $r ) ),
                                  'effects' => array( ( $on ? 'pages named by ' : 'pages named by ' ) . ( $targets !== '' ? $targets : 'no target' )
                                                      . ( $on ? ' get the layout ' . ( $l ? $l['identifier'] : $r['layout_id'] ) . ' where no rule of higher priority matches first'
                                                              : ' get the next matching rule\'s layout, or the default layout' ), 'the resolver cache and the template block caches are cleared' ) );
                },
                'run' => function ( tronLayoutEditSource $s, array $a, tronCallContext $ctx, array $p ) use ( $on, $verb ) {
                    $s->setRuleEnabled( (int)$a['rule_id'], $on );
                    return self::ruleOut( $s, $verb, (int)$a['rule_id'], $p['changes'] );
                },
            ) );
        }

        $define( 'rule.remove', array(
            'title' => 'Remove a layout rule', 'destructive' => true,
            'description' => 'Removes a rule with its targets and conditions. To stop a rule for a while, disable it instead (layout_rule_disable).',
            'inputSchema' => array( 'type' => 'object', 'additionalProperties' => false, 'required' => array( 'rule_id' ), 'properties' => array( 'rule_id' => $ruleId ) ),
            'plan' => function ( tronLayoutEditSource $s, array $a, tronCallContext $ctx ) {
                $r = self::rule( $s, (int)$a['rule_id'] );
                return array( 'changes' => array( array( 'kind' => 'rule', 'op' => 'remove', 'target' => 'rule ' . $r['id'], 'layout_id' => (int)$r['layout_id'], 'priority' => (int)$r['priority'],
                                                         'enabled' => $r['enabled'], 'targets' => self::plainPairs( $r['targets'] ), 'conditions' => self::plainPairs( $r['conditions'] ) ) ),
                              'state' => array( 'rule' => self::ruleHash( $r ) ),
                              'effects' => array( $r['enabled'] ? 'the rule is enabled: the pages it named get the next matching rule\'s layout, or the default layout (the resolver cache is cleared)' : 'the rule is disabled: no page changes' ) );
            },
            'run' => function ( tronLayoutEditSource $s, array $a, tronCallContext $ctx, array $p ) {
                $r = $s->rule( (int)$a['rule_id'] );
                $s->removeRule( (int)$a['rule_id'] );
                return array( 'op' => 'remove', 'rule_id' => (int)$a['rule_id'], 'layout_id' => (int)$r['layout_id'], 'enabled' => false, 'changes' => $p['changes'], 'rule' => null );
            },
        ) );
    }

    // ------------------------------------------------------------------------------------------------- helpers

    private static function mark( tronCallContext $ctx, array $a ): void
    {
        foreach ( self::$planned as $k => $ref )
            if ( $ref->get() === null )
                unset( self::$planned[$k] );
        self::$planned[spl_object_id( $ctx ) . ':' . tronRowDiff::hash( $a )] = WeakReference::create( $ctx );
    }

    /** Whether the plan of exactly these arguments was computed for this very call context (tron_apply does that). */
    private static function marked( tronCallContext $ctx, array $a ): bool
    {
        $k = spl_object_id( $ctx ) . ':' . tronRowDiff::hash( $a );
        $ok = isset( self::$planned[$k] ) && self::$planned[$k]->get() === $ctx;
        unset( self::$planned[$k] );
        return $ok;
    }

    /** The layout a call names (layout_id or identifier): array( identifier, published row or null, draft row or null ). */
    private static function layout( tronLayoutEditSource $s, array $a ): array
    {
        if ( isset( $a['layout_id'] ) )
        {
            $row = $s->layoutById( (int)$a['layout_id'] );
            if ( !$row )
                throw new tronToolError( "There is no layout {$a['layout_id']}" );
            $ident = (string)$row['identifier'];
        }
        else if ( isset( $a['identifier'] ) )
            $ident = (string)$a['identifier'];
        else
            throw new tronToolError( 'Give layout_id or identifier' );
        $pub = $s->layoutByIdentifier( $ident, tronLayoutEditSource::PUBLISHED );
        $draft = $s->layoutByIdentifier( $ident, tronLayoutEditSource::DRAFT );
        if ( !$pub && !$draft )
            throw new tronToolError( "There is no layout '$ident'" );
        return array( 'identifier' => $ident, 'published' => $pub, 'draft' => $draft );
    }

    /** The layout with its draft; without one, the error says how to make it. */
    private static function draftLayout( tronLayoutEditSource $s, array $a ): array
    {
        $l = self::layout( $s, $a );
        if ( !$l['draft'] )
            throw new tronToolError( "The layout '{$l['identifier']}' has no draft; only a draft changes"
                                     . ( !empty( $l['published']['shared'] ) ? ' (it is a shared layout: its published blocks are never written directly)' : '' )
                                     . '. Make one with layout_draft_create.' );
        return $l;
    }

    /** A block of a draft, with its layout row and the draft's snapshot. Published blocks and linked zones are refused. */
    private static function draftBlock( tronLayoutEditSource $s, int $blockId ): array
    {
        $b = $s->block( $blockId );
        $l = $b ? $s->layoutById( (int)$b['layout_id'] ) : null;
        if ( !$b || !$l )
            throw new tronToolError( "There is no block $blockId" );
        if ( $l['status'] !== tronLayoutEditSource::DRAFT )
        {
            $draft = $s->layoutByIdentifier( (string)$l['identifier'], tronLayoutEditSource::DRAFT );
            throw new tronToolError( "Block $blockId belongs to the published layout '{$l['identifier']}'" . ( $l['shared'] ? ', a shared layout,' : '' )
                                     . ' and published blocks are never written directly; '
                                     . ( $draft ? "its draft (id {$draft['id']}) has its own copy: find it with layout_read draft=true" : 'make a draft with layout_draft_create, then use the draft\'s block (layout_read draft=true)' ) );
        }
        $snap = self::snapshot( $s, $l );
        foreach ( $snap['zones'] as $z )
            if ( (int)$z['id'] === (int)$b['zone_id'] )
                self::notLinked( $s, $z );
        return array( $b, $l, $snap );
    }

    private static function rule( tronLayoutEditSource $s, int $ruleId ): array
    {
        $r = $s->rule( $ruleId );
        if ( !$r )
            throw new tronToolError( "There is no rule $ruleId" );
        return $r;
    }

    /**
     * A layout row with its zones and blocks, and a fingerprint of all of it (the state a plan depends on):
     * array( row, zones (each with blocks), counts, hash ).
     */
    private static function snapshot( tronLayoutEditSource $s, array $row ): array
    {
        $zones = array();
        $blocks = 0;
        foreach ( $s->zones( (int)$row['id'] ) as $z )
        {
            $z['blocks'] = array_values( $s->blocks( (int)$z['id'] ) );
            $blocks += count( $z['blocks'] );
            $zones[] = $z;
        }
        $snap = array( 'row' => $row, 'zones' => $zones, 'counts' => array( 'zones' => count( $zones ), 'blocks' => $blocks ) );
        $snap['hash'] = tronRowDiff::hash( array( $row, $zones ) );
        return $snap;
    }

    private static function zone( array $snap, string $identifier, string $layout ): array
    {
        foreach ( $snap['zones'] as $z )
            if ( (string)$z['identifier'] === $identifier )
                return $z;
        throw new tronToolError( "The layout '$layout' has no zone '$identifier'", array( 'zones' => array_column( $snap['zones'], 'identifier' ) ) );
    }

    /** A zone's link (both halves, as expLayoutsZone::isLinked()), or null. */
    private static function link( array $z ): ?array
    {
        return (int)$z['linked_layout_id'] > 0 && (string)$z['linked_zone'] !== '' ? array( 'layout_id' => (int)$z['linked_layout_id'], 'zone' => (string)$z['linked_zone'] ) : null;
    }

    private static function notLinked( tronLayoutEditSource $s, array $z ): void
    {
        $link = self::link( $z );
        if ( $link === null )
            return;
        $t = $s->layoutById( $link['layout_id'] );
        throw new tronToolError( "The zone '{$z['identifier']}' is linked to the shared layout '" . ( $t ? $t['identifier'] : $link['layout_id'] ) . "' (zone {$link['zone']}): its blocks belong to that shared layout. "
                                 . 'Unlink the zone first (layout_zone_unlink), or change the shared layout on its own draft.' );
    }

    private static function topLevel( array $blocks ): array
    {
        $top = array_values( array_filter( $blocks, function ( $b ) { return (int)$b['parent_id'] === 0; } ) );
        usort( $top, function ( $x, $y ) { return array( (int)$x['position'], (int)$x['id'] ) <=> array( (int)$y['position'], (int)$y['id'] ); } );
        return $top;
    }

    private static function descendants( array $blocks, int $id ): array
    {
        $out = array();
        foreach ( $blocks as $b )
            if ( (int)$b['parent_id'] === $id )
                $out = array_merge( $out, array( (int)$b['id'] ), self::descendants( $blocks, (int)$b['id'] ) );
        return $out;
    }

    /** What publishing changes per zone: links and block counts from the published layout to the draft. */
    private static function zoneDiff( ?array $pub, array $draft ): array
    {
        $before = array();
        foreach ( $pub ? $pub['zones'] : array() as $z )
            $before[(string)$z['identifier']] = $z;
        $out = array();
        foreach ( $draft['zones'] as $z )
        {
            $id = (string)$z['identifier'];
            $b = $before[$id] ?? null;
            unset( $before[$id] );
            $from = $b ? array( 'link' => self::link( $b ), 'blocks' => count( $b['blocks'] ), 'fingerprint' => tronRowDiff::hash( self::blockKeys( $b['blocks'] ) ) ) : null;
            $to = array( 'link' => self::link( $z ), 'blocks' => count( $z['blocks'] ), 'fingerprint' => tronRowDiff::hash( self::blockKeys( $z['blocks'] ) ) );
            if ( $from !== $to )
            {
                unset( $to['fingerprint'] );
                if ( $from )
                    unset( $from['fingerprint'] );
                $out[] = array( 'kind' => 'zone', 'op' => $from ? 'update' : 'create', 'target' => 'zone ' . $id, 'from' => $from, 'to' => $to );
            }
        }
        foreach ( $before as $id => $z )
            $out[] = array( 'kind' => 'zone', 'op' => 'delete', 'target' => 'zone ' . $id, 'from' => array( 'link' => self::link( $z ), 'blocks' => count( $z['blocks'] ) ), 'to' => null );
        return $out;
    }

    /** The blocks of a zone without their row ids (a draft's rows are copies with ids of their own). */
    private static function blockKeys( array $blocks ): array
    {
        $out = array();
        foreach ( $blocks as $b )
            $out[] = array( $b['definition'], $b['name'], $b['view_type'], $b['item_view_type'], (int)$b['position'], (string)$b['placeholder'], (int)$b['parent_id'] > 0, $b['parameters'] );
        return $out;
    }

    private static function blockType( tronLayoutEditSource $s, array $types, string $def, string $layoutType ): array
    {
        if ( !isset( $types[$def] ) )
            throw new tronToolError( "There is no block type '$def'", array( 'block_types' => array_keys( $types ) ) );
        $lt = $s->layoutTypes();
        $group = isset( $lt[$layoutType] ) ? (string)$lt[$layoutType]['group'] : 'site';
        if ( !in_array( $group, (array)$types[$def]['groups'], true ) )
            throw new tronToolError( "The block type '$def' is not offered for layouts of the group $group (its groups: " . implode( ', ', (array)$types[$def]['groups'] ) . ')' );
        return $types[$def];
    }

    private static function viewType( array $bt, string $def, string $view ): void
    {
        if ( $bt['view_types'] && !in_array( $view, $bt['view_types'], true ) )
            throw new tronToolError( "The block type '$def' has no view type '$view'", array( 'view_types' => array_values( $bt['view_types'] ) ) );
    }

    private static function itemViewType( array $bt, string $def, string $item ): void
    {
        if ( $item !== '' && !in_array( $item, (array)$bt['item_view_types'], true ) )
            throw new tronToolError( "The block type '$def' has no item view type '$item'", array( 'item_view_types' => array_values( (array)$bt['item_view_types'] ) ) );
    }

    /**
     * Parameter values checked against the block type's parameters, in their stored form (strings; a checkbox 1/0, a
     * multiselect a JSON list). $reset: null is allowed and means "back to the default". Sorted by name.
     */
    public static function parameters( tronLayoutEditSource $s, array $bt, string $def, array $given, int $userId, bool $reset ): array
    {
        $out = array();
        foreach ( $given as $name => $value )
        {
            $name = (string)$name;
            if ( !isset( $bt['parameters'][$name] ) )
                throw new tronToolError( "The block type '$def' has no parameter '$name'", array( 'parameters' => array_keys( (array)$bt['parameters'] ) ) );
            $p = $bt['parameters'][$name];
            $type = (string)( $p['type'] ?? 'string' );
            if ( $value === null )
            {
                if ( !$reset )
                    throw new tronToolError( "The parameter '$name' is null; give a value or leave it out" );
                $out[$name] = null;
                continue;
            }
            $options = array_map( 'strval', (array)( $p['options'] ?? array() ) );
            switch ( $type )
            {
                case 'checkbox':
                case 'boolean':
                case 'compound_checkbox':
                    if ( !is_bool( $value ) && !in_array( $value, array( 0, 1, '0', '1', '' ), true ) )
                        throw new tronToolError( "The parameter '$name' is a checkbox: true or false" );
                    $out[$name] = $value === true || $value === 1 || $value === '1' ? '1' : '0';
                    break;
                case 'integer':
                    if ( !( is_int( $value ) || ( is_string( $value ) && preg_match( '/^-?\d{1,18}$/', $value ) ) ) )
                        throw new tronToolError( "The parameter '$name' is an integer" );
                    $v = (int)$value;
                    if ( ( isset( $p['min'] ) && $v < (int)$p['min'] ) || ( isset( $p['max'] ) && $v > (int)$p['max'] ) )
                        throw new tronToolError( "The parameter '$name' is from " . ( $p['min'] ?? '-' ) . ' to ' . ( $p['max'] ?? '-' ) . ", not $v" );
                    $out[$name] = (string)$v;
                    break;
                case 'select':
                    if ( !is_scalar( $value ) || ( $options && !in_array( (string)$value, $options, true ) ) )
                        throw new tronToolError( "The parameter '$name' is one of: " . implode( ', ', array_map( function ( $o ) { return $o === '' ? '""' : $o; }, $options ) ) );
                    $out[$name] = (string)$value;
                    break;
                case 'multiselect':
                    if ( !is_array( $value ) || ( $value !== array() && array_keys( $value ) !== range( 0, count( $value ) - 1 ) ) )
                        throw new tronToolError( "The parameter '$name' is a list of: " . implode( ', ', $options ) );
                    foreach ( $value as $v )
                        if ( !is_scalar( $v ) || ( $options && !in_array( (string)$v, $options, true ) ) )
                            throw new tronToolError( "The parameter '$name' is a list of: " . implode( ', ', $options ) );
                    $out[$name] = json_encode( array_values( array_map( 'strval', $value ) ) );
                    break;
                case 'browse':
                    if ( !( is_int( $value ) || ( is_string( $value ) && ctype_digit( $value ) ) ) )
                        throw new tronToolError( "The parameter '$name' is a node id" );
                    if ( (int)$value > 0 && !$s->canReadNode( (int)$value, $userId ) )
                        throw new tronToolError( "There is no node $value (the parameter '$name' names a node you may read)" );
                    $out[$name] = (int)$value > 0 ? (string)(int)$value : '';
                    break;
                default:
                    if ( !is_scalar( $value ) || is_bool( $value ) )
                        throw new tronToolError( "The parameter '$name' is text" );
                    $v = (string)$value;
                    if ( strlen( $v ) > self::MAX_VALUE )
                        throw new tronToolError( "The parameter '$name' is longer than " . self::MAX_VALUE . ' bytes' );
                    $out[$name] = $v;
            }
        }
        ksort( $out );
        return $out;
    }

    /** Rule targets or conditions checked: type known to the resolver, value of the right form. */
    private static function pairs( tronLayoutEditSource $s, array $pairs, string $kind ): array
    {
        $known = (array)( $s->ruleTypes()[$kind] ?? array() );
        $out = array();
        foreach ( $pairs as $p )
        {
            $type = (string)$p['type'];
            $value = trim( (string)$p['value'] );
            $what = $kind === 'targets' ? 'target' : 'condition';
            if ( !in_array( $type, $known, true ) )
                throw new tronToolError( "There is no $what type '$type'", array( $kind => $known ) );
            if ( $kind === 'targets' && $value === '' )
                throw new tronToolError( "The $type target has no value" );
            if ( in_array( $type, array( 'node', 'subtree' ), true ) && !ctype_digit( $value ) )
                throw new tronToolError( "The $type target is a node id, not '$value'" );
            if ( in_array( $type, array( 'path', 'path_prefix' ), true ) && $value[0] === '/' )
                throw new tronToolError( "The $type target is compared with the path without its leading slash: write '" . ltrim( $value, '/' ) . "'" );
            if ( $type === 'path_regex' && @preg_match( '#' . str_replace( '#', '\#', $value ) . '#', '' ) === false )
                throw new tronToolError( "The path_regex target '$value' is not a regular expression" );
            $out[] = array( 'type' => $type, 'value' => $value );
        }
        return $out;
    }

    private static function plainPairs( array $pairs ): array
    {
        return array_map( function ( $p ) { return array( 'type' => (string)$p['type'], 'value' => (string)$p['value'] ); }, array_values( $pairs ) );
    }

    private static function ruleHash( array $r ): string
    {
        return tronRowDiff::hash( array( (int)$r['id'], (int)$r['layout_id'], (int)$r['priority'], (bool)$r['enabled'], self::plainPairs( $r['targets'] ), self::plainPairs( $r['conditions'] ) ) );
    }

    private static function rulesHash( tronLayoutEditSource $s ): string
    {
        return tronRowDiff::hash( array_map( array( __CLASS__, 'ruleHash' ), $s->rules() ) );
    }

    /** The answer of a layout write: the operation, the layout row, the changes as planned, the layout afterwards. */
    private static function layoutOut( tronLayoutEditSource $s, string $op, array $row, array $changes ): array
    {
        return array( 'op' => $op, 'layout_id' => (int)$row['id'], 'identifier' => (string)$row['identifier'],
                      'status' => $row['status'] === tronLayoutEditSource::PUBLISHED ? 'published' : 'draft', 'changes' => $changes,
                      'layout' => self::shape( $s, $row ) );
    }

    private static function ruleOut( tronLayoutEditSource $s, string $op, int $id, array $changes ): array
    {
        $r = $s->rule( $id );
        return array( 'op' => $op, 'rule_id' => $id, 'layout_id' => (int)$r['layout_id'], 'enabled' => (bool)$r['enabled'], 'changes' => $changes,
                      'rule' => array( 'id' => $id, 'priority' => (int)$r['priority'], 'enabled' => (bool)$r['enabled'], 'layout_id' => (int)$r['layout_id'],
                                       'targets' => self::plainPairs( $r['targets'] ), 'conditions' => self::plainPairs( $r['conditions'] ) ) );
    }

    /** A layout row as the answers show it: zones with their link and their own top-level blocks (positions from 1). */
    public static function shape( tronLayoutEditSource $s, array $row ): array
    {
        $zones = array();
        foreach ( $s->zones( (int)$row['id'] ) as $z )
        {
            $blocks = array();
            foreach ( self::topLevel( $s->blocks( (int)$z['id'] ) ) as $i => $b )
                $blocks[] = array( 'id' => (int)$b['id'], 'definition' => (string)$b['definition'], 'name' => (string)$b['name'], 'view_type' => (string)$b['view_type'],
                                   'item_view_type' => (string)$b['item_view_type'], 'position' => $i + 1, 'parameters' => (object)$b['parameters'] );
            $zones[] = array( 'identifier' => (string)$z['identifier'], 'linked' => self::link( $z ), 'blocks' => $blocks );
        }
        return array( 'id' => (int)$row['id'], 'identifier' => (string)$row['identifier'], 'name' => (string)$row['name'], 'layout_type' => (string)$row['layout_type'],
                      'shared' => (bool)$row['shared'], 'status' => $row['status'] === tronLayoutEditSource::PUBLISHED ? 'published' : 'draft', 'zones' => $zones );
    }
}
