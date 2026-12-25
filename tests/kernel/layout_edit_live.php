<?php
/**
 * The layout write units on a real installation with Exponential Layouts, as a real user through the real policy check:
 *
 *   TRON_PROOF_USER=<a throwaway administrator's login> [TRON_PROOF_DENIED=anonymous] \
 *       php bin/php/ezexec.php <tron>/tests/kernel/layout_edit_live.php --allow-root-user
 *
 * Run from a clone of tron (outside the installation), its classes and program manifests are put in front of the
 * installed ones, so a branch can be proven before it is released.
 *
 * What it does, and leaves behind nothing of: a layout created as a draft (each dry run leaves the layout tables
 * unchanged), a zone linked to a shared layout where one has a zone of the same name, a block added (a direct call
 * refused, the planned one applied), the draft published, a rule added and enabled for a made-up path, the rule
 * resolved to the new layout, a draft of the published layout made and discarded; then the rule and the layout
 * removed (the rule with layout_rule_remove, the layout with the installation's own layout service). The denied user
 * is refused every write. Prints PASS/FAIL per check; exit 1 on a failure.
 *
 * @copyright Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package tron
 */

// This tree's classes first, before the installed copy's (whose loader may be the one already defined)
$tronClasses = array();
foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( dirname( __DIR__, 2 ) . '/classes', FilesystemIterator::SKIP_DOTS ) ) as $f )
    if ( substr( $f->getFilename(), -4 ) === '.php' )
        $tronClasses[strtolower( substr( $f->getFilename(), 0, -4 ) )] = $f->getPathname();
spl_autoload_register( function ( $class ) use ( $tronClasses ) {
    $k = strtolower( $class );
    if ( strncmp( $k, 'tron', 4 ) === 0 && isset( $tronClasses[$k] ) )
        require_once $tronClasses[$k];
}, true, true );
if ( class_exists( 'tronFactory', false ) )
    echo "NOTE tronFactory was loaded before this script; the installed copy's classes are in use\n";

$fails = 0;
$passes = 0;
$check = function ( bool $ok, string $what ) use ( &$fails, &$passes ) {
    echo ( $ok ? 'PASS ' : 'FAIL ' ) . $what . "\n";
    $ok ? $passes++ : $fails++;
};
if ( !class_exists( 'expLayoutsCoreLayoutService' ) )
{
    echo "FAIL: Exponential Layouts (explayouts, explayouts_core) is not active here\n";
    return 1;
}
$users = new tronKernelUserDirectory();
$admin = $users->byLogin( (string)getenv( 'TRON_PROOF_USER' ) );
$denied = $users->byLogin( (string)( getenv( 'TRON_PROOF_DENIED' ) ?: 'anonymous' ) );
if ( !$admin || !$denied )
{
    echo "FAIL: set TRON_PROOF_USER (and TRON_PROOF_DENIED) to existing logins\n";
    return 1;
}
$server = tronKernel::server( function ( $level, $message ) { echo "      [log] $level $message\n"; } );
$db = tronKernel::db();
$session = function ( array $u ) { return new tronSession( new tronPrincipal( (int)$u['id'], $u['login'] ), 'stdio', false, '2025-11-25', 'proof' ); };
$call = function ( array $u, string $tool, array $args = array() ) use ( $server, $session ) {
    $r = $server->handle( array( 'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => array( 'name' => $tool, 'arguments' => (object)$args ) ), $session( $u ) );
    $text = (string)( $r['result']['content'][0]['text'] ?? json_encode( $r['error'] ?? null ) );
    $body = json_decode( $text, true );
    if ( is_array( $body ) && $tool === 'tron_apply' && array_key_exists( 'result', $body ) )
        $body = $body['result'];
    return array( empty( $r['result']['isError'] ) && !isset( $r['error'] ), $body, $text );
};
$tables = function () use ( $db ) {
    $s = array();
    foreach ( array( 'explayouts_layout', 'explayouts_zone', 'explayouts_block', 'explayouts_rule', 'explayouts_rule_target' ) as $t )
        $s[$t] = (int)$db->select( "SELECT COUNT(*) AS n FROM $t" )[0]['n'];
    return $s;
};
$planApply = function ( array $u, string $tool, array $args, string $what ) use ( $call, $check, $tables ) {
    $before = $tables();
    list( $ok, $plan, $text ) = $call( $u, 'tron_plan', array( 'tool' => $tool, 'arguments' => $args ) );
    $check( $ok && $tables() === $before, "$what: the dry run leaves the layout tables unchanged" . ( $ok ? ' (' . implode( '; ', (array)( $plan['effects'] ?? array() ) ) . ')' : ": $text" ) );
    if ( !$ok )
        return array( false, $plan, $text );
    return $call( $u, 'tron_apply', array( 'plan_id' => $plan['plan_id'], 'tool' => $tool, 'arguments' => $args ) );
};

$start = $tables();

// ---- the tools are there
$r = $server->handle( array( 'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list', 'params' => (object)array() ), $session( $admin ) );
$names = array();
foreach ( (array)( $r['result']['tools'] ?? array() ) as $t )
    $names[] = $t['name'];
$cursor = $r['result']['nextCursor'] ?? null;
while ( $cursor )
{
    $r = $server->handle( array( 'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list', 'params' => array( 'cursor' => $cursor ) ), $session( $admin ) );
    foreach ( (array)( $r['result']['tools'] ?? array() ) as $t )
        $names[] = $t['name'];
    $cursor = $r['result']['nextCursor'] ?? null;
}
$missing = array_diff( tronLayoutEditTools::TOOLS, $names );
$check( !$missing, 'the 15 layout write units are offered' . ( $missing ? ': missing ' . implode( ', ', $missing ) : '' ) );

// ---- what there is
$source = new tronLayoutEditKernelSource();
$layoutTypes = $source->layoutTypes();
$type = null;
foreach ( $layoutTypes as $id => $t )
    if ( $t['group'] === 'site' && ( $type === null || count( $t['zones'] ) > count( $layoutTypes[$type]['zones'] ) ) )
        $type = $id;
$check( $type !== null, "a site layout type: $type (" . implode( ', ', (array)( $layoutTypes[$type]['zones'] ?? array() ) ) . ')' );
$blockTypes = $source->blockTypes();
$def = null;
foreach ( array( 'title', 'html', 'markdown', 'rich_text' ) as $want )
    if ( isset( $blockTypes[$want] ) && in_array( 'site', (array)$blockTypes[$want]['groups'], true ) )
    {
        $def = $want;
        break;
    }
$check( $def !== null, "a site block type: $def" );
$shared = null;
list( $ok, $sl ) = $call( $admin, 'layout_list', array( 'shared' => true ) );
foreach ( (array)( $sl['items'] ?? array() ) as $l )
{
    $zs = $source->zones( (int)$l['id'] );
    foreach ( $zs as $z )
        if ( in_array( $z['identifier'], (array)$layoutTypes[$type]['zones'], true ) && $z['linked_layout_id'] === 0 )
        {
            $shared = array( 'layout' => (string)$l['identifier'], 'zone' => (string)$z['identifier'] );
            break 2;
        }
}

// ---- the denied user
list( $ok, , $text ) = $call( $denied, 'tron_plan', array( 'tool' => 'layout_create', 'arguments' => array( 'identifier' => 'tron_proof_denied', 'name' => 'x', 'layout_type' => (string)$type ) ) );
$check( !$ok && stripos( $text, 'permission denied' ) !== false, "{$denied['login']} may not plan layout_create" );

// ---- create, link, block, publish
$ident = 'tron_proof_' . gmdate( 'Ymd_His' );
list( $ok, $c, $text ) = $planApply( $admin, 'layout_create', array( 'identifier' => $ident, 'name' => 'Tron proof ' . gmdate( 'Y-m-d H:i' ), 'layout_type' => (string)$type ), 'layout_create' );
$layoutId = (int)( $c['layout_id'] ?? 0 );
$check( $ok && $layoutId > 0 && $c['status'] === 'draft', "layout_create: $ident, draft $layoutId" . ( $ok ? '' : ": $text" ) );
$ruleId = 0;
if ( $layoutId )
{
    if ( $shared )
    {
        list( $ok, $l, $text ) = $planApply( $admin, 'layout_zone_link', array( 'layout_id' => $layoutId, 'zone' => $shared['zone'], 'shared_layout' => $shared['layout'] ), 'layout_zone_link' );
        $check( $ok, "layout_zone_link: {$shared['zone']} -> {$shared['layout']}" . ( $ok ? '' : ": $text" ) );
    }
    else
        echo "SKIP layout_zone_link: no shared layout with a zone of $type\n";
    $zone = null;
    foreach ( (array)$layoutTypes[$type]['zones'] as $z )
        if ( !$shared || $z !== $shared['zone'] )
        {
            $zone = $z;
            break;
        }
    $args = array( 'layout_id' => $layoutId, 'zone' => (string)$zone, 'definition' => (string)$def, 'name' => 'Tron proof block' );
    list( $ok, , $text ) = $call( $admin, 'layout_block_add', $args );
    $check( !$ok && strpos( $text, 'runs only as a planned change' ) !== false, 'layout_block_add called directly is refused' );
    list( $ok, $b, $text ) = $planApply( $admin, 'layout_block_add', $args, 'layout_block_add' );
    $blockId = (int)( $b['block_id'] ?? 0 );
    $check( $ok && $blockId > 0, "layout_block_add: $def block $blockId in $zone" . ( $ok ? '' : ": $text" ) );
    list( $ok, $p, $text ) = $planApply( $admin, 'layout_draft_publish', array( 'layout_id' => $layoutId ), 'layout_draft_publish' );
    $check( $ok && ( $p['status'] ?? '' ) === 'published', 'layout_draft_publish: published as ' . ( $p['layout_id'] ?? '?' ) . ( $ok ? '' : ": $text" ) );
    $layoutId = (int)( $p['layout_id'] ?? $layoutId );
    list( $ok, $read ) = $call( $admin, 'layout_read', array( 'layout_id' => $layoutId ) );
    $blocks = 0;
    foreach ( (array)( $read['zones'] ?? array() ) as $z )
        if ( empty( $z['linked'] ) )
            $blocks += count( (array)( $z['blocks'] ?? array() ) );
    $check( $ok && $blocks === 1, "layout_read: the published layout has its block ($blocks)" );

    // ---- rule
    $path = 'tron-proof-' . gmdate( 'YmdHis' );
    list( $ok, $rl, $text ) = $planApply( $admin, 'layout_rule_add', array( 'layout_id' => $layoutId, 'targets' => array( array( 'type' => 'path', 'value' => $path ) ), 'enabled' => true ), 'layout_rule_add' );
    $ruleId = (int)( $rl['rule_id'] ?? 0 );
    $check( $ok && $ruleId > 0 && $rl['enabled'] === true, "layout_rule_add: rule $ruleId for $path, enabled" . ( $ok ? '' : ": $text" ) );
    list( $ok, $res, $text ) = $call( $admin, 'layout_rule_resolve', array( 'path' => $path ) );
    $check( $ok && (int)( $res['layout']['id'] ?? $res['layout_id'] ?? 0 ) === $layoutId, "layout_rule_resolve: $path gets layout $layoutId" . ( $ok ? '' : ": $text" ) . ( $ok ? ' (' . substr( json_encode( $res ), 0, 200 ) . ')' : '' ) );
    list( $ok, , $text ) = $planApply( $admin, 'layout_rule_disable', array( 'rule_id' => $ruleId ), 'layout_rule_disable' );
    $check( $ok, 'layout_rule_disable' . ( $ok ? '' : ": $text" ) );

    // ---- a draft of the published layout, discarded
    list( $ok, $d, $text ) = $planApply( $admin, 'layout_draft_create', array( 'layout_id' => $layoutId ), 'layout_draft_create' );
    $check( $ok && ( $d['status'] ?? '' ) === 'draft', 'layout_draft_create: draft ' . ( $d['layout_id'] ?? '?' ) . ( $ok ? '' : ": $text" ) );
    list( $ok, , $text ) = $planApply( $admin, 'layout_draft_discard', array( 'layout_id' => $layoutId ), 'layout_draft_discard' );
    $check( $ok, 'layout_draft_discard' . ( $ok ? '' : ": $text" ) );

    // ---- the denied user changes nothing of it
    list( $ok, , $text ) = $call( $denied, 'tron_plan', array( 'tool' => 'layout_rule_enable', 'arguments' => array( 'rule_id' => $ruleId ) ) );
    $check( !$ok && stripos( $text, 'permission denied' ) !== false, "{$denied['login']} may not plan layout_rule_enable" );
}

// ---- remove what was made
if ( $ruleId )
{
    list( $ok, , $text ) = $planApply( $admin, 'layout_rule_remove', array( 'rule_id' => $ruleId ), 'layout_rule_remove' );
    $check( $ok, "layout_rule_remove: rule $ruleId" . ( $ok ? '' : ": $text" ) );
}
foreach ( array( tronLayoutEditSource::DRAFT, tronLayoutEditSource::PUBLISHED ) as $st )
{
    $row = $source->layoutByIdentifier( $ident, $st );
    if ( $row )
        ( new expLayoutsCoreLayoutService() )->delete( (int)$row['id'] );
}
$left = $source->layoutByIdentifier( $ident, tronLayoutEditSource::PUBLISHED ) ?: $source->layoutByIdentifier( $ident, tronLayoutEditSource::DRAFT );
$check( $left === null, "removed: the layout $ident is gone" );
$end = $tables();
$check( $end === $start, 'removed: every layout table has as many rows as before (' . json_encode( $end ) . ')' );

echo ( $fails ? 'FAIL' : 'PASS' ) . ": $passes passed, $fails failed\n";
return $fails ? 1 : 0;
