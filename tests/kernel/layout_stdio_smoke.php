<?php
/**
 * The layout write units over a real stdio connection, as the token's user: initialize, tools/list (the 15 write
 * units with their output schemas), a layout created as a draft through tron_plan and tron_apply, a block added, the
 * used plan refused a second time, a direct call refused, then the draft discarded (a layout never published goes
 * with its draft), so nothing is left. Needs a user with explayouts/edit and a site layout type with a zone.
 *
 *   php <tron>/tests/kernel/layout_stdio_smoke.php -- php extension/tron/bin/php/tron.php serve --siteaccess=<sa> --token-file=<file>
 *
 * Exit 0 PASS, 1 FAIL.
 *
 * @copyright Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package tron
 */

$args = array_slice( $argv, 1 );
$type = 'layout_1';
$def = 'title';
while ( $args && strpos( $args[0], '--' ) === 0 && $args[0] !== '--' )
{
    $a = array_shift( $args );
    if ( strpos( $a, '--layout-type=' ) === 0 )
        $type = substr( $a, 14 );
    else if ( strpos( $a, '--definition=' ) === 0 )
        $def = substr( $a, 13 );
}
if ( ( $args[0] ?? '' ) !== '--' || count( $args ) < 2 )
{
    fwrite( STDERR, "usage: layout_stdio_smoke.php [--layout-type=layout_1] [--definition=title] -- <server command ...>\n" );
    exit( 2 );
}
$proc = proc_open( array_slice( $args, 1 ), array( 0 => array( 'pipe', 'r' ), 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes );
if ( !is_resource( $proc ) )
{
    echo "FAIL: the server did not start\n";
    exit( 1 );
}
$id = 0;
$rpc = function ( string $method, array $params = array() ) use ( $pipes, &$id ) {
    $id++;
    fwrite( $pipes[0], json_encode( array( 'jsonrpc' => '2.0', 'id' => $id, 'method' => $method, 'params' => (object)$params ) ) . "\n" );
    fflush( $pipes[0] );
    while ( ( $line = fgets( $pipes[1] ) ) !== false )
    {
        $m = json_decode( $line, true );
        if ( is_array( $m ) && ( $m['id'] ?? null ) === $id )
            return $m;
    }
    return array( 'error' => array( 'message' => 'the server closed the connection' ) );
};
$call = function ( string $tool, array $a ) use ( $rpc ) {
    $r = $rpc( 'tools/call', array( 'name' => $tool, 'arguments' => (object)$a ) );
    $text = (string)( $r['result']['content'][0]['text'] ?? json_encode( $r['error'] ?? null ) );
    $body = json_decode( $text, true );
    return array( empty( $r['result']['isError'] ) && !isset( $r['error'] ), $body, $text );
};
$fails = 0;
$check = function ( bool $ok, string $what ) use ( &$fails ) {
    echo ( $ok ? 'PASS ' : 'FAIL ' ) . $what . "\n";
    if ( !$ok )
        $fails++;
};

$t0 = microtime( true );
$init = $rpc( 'initialize', array( 'protocolVersion' => '2025-06-18', 'capabilities' => new stdClass(), 'clientInfo' => array( 'name' => 'layout-smoke', 'version' => '1' ) ) );
$check( isset( $init['result']['serverInfo'] ), 'initialize: ' . ( $init['result']['serverInfo']['name'] ?? '?' ) . ' ' . ( $init['result']['serverInfo']['version'] ?? '?' ) );
fwrite( $pipes[0], json_encode( array( 'jsonrpc' => '2.0', 'method' => 'notifications/initialized' ) ) . "\n" );

$tools = array();
$cursor = null;
do
{
    $r = $rpc( 'tools/list', $cursor ? array( 'cursor' => $cursor ) : array() );
    foreach ( $r['result']['tools'] ?? array() as $t )
        $tools[$t['name']] = $t;
    $cursor = $r['result']['nextCursor'] ?? null;
}
while ( $cursor );
$writes = array( 'layout_create', 'layout_draft_create', 'layout_draft_publish', 'layout_draft_discard', 'layout_delete', 'layout_copy', 'layout_update', 'layout_shared_set', 'layout_zone_link', 'layout_zone_unlink',
                 'layout_block_add', 'layout_block_update', 'layout_block_move', 'layout_block_remove', 'layout_rule_add', 'layout_rule_update',
                 'layout_rule_enable', 'layout_rule_disable', 'layout_rule_remove' );
$missing = array_diff( $writes, array_keys( $tools ) );
$check( !$missing, 'tools/list: ' . count( $tools ) . ' tools, the 19 layout write units among them' . ( $missing ? ' (missing ' . implode( ', ', $missing ) . ')' : '' ) );
$schemas = count( array_filter( $writes, function ( $n ) use ( $tools ) { return isset( $tools[$n]['outputSchema'] ); } ) );
$check( $schemas === count( $writes ), "$schemas of " . count( $writes ) . " list an outputSchema" );

$ident = 'tron_stdio_' . gmdate( 'Ymd_His' );
$planApply = function ( string $tool, array $a ) use ( $call ) {
    list( $ok, $plan, $text ) = $call( 'tron_plan', array( 'tool' => $tool, 'arguments' => $a ) );
    if ( !$ok )
        return array( false, null, $text, null );
    list( $ok, $res, $text ) = $call( 'tron_apply', array( 'plan_id' => $plan['plan_id'], 'tool' => $tool, 'arguments' => $a ) );
    return array( $ok, $res['result'] ?? $res, $text, $plan );
};
list( $ok, $c, $text, $plan ) = $planApply( 'layout_create', array( 'identifier' => $ident, 'name' => 'Tron stdio proof', 'layout_type' => $type ) );
$check( $ok && ( $c['status'] ?? '' ) === 'draft', "layout_create over stdio: $ident, draft " . ( $c['layout_id'] ?? '?' ) . ( $ok ? '' : ": $text" ) );
$layoutId = (int)( $c['layout_id'] ?? 0 );
if ( $layoutId )
{
    list( $ok, , $text ) = $call( 'tron_apply', array( 'plan_id' => $plan['plan_id'], 'tool' => 'layout_create', 'arguments' => array( 'identifier' => $ident, 'name' => 'Tron stdio proof', 'layout_type' => $type ) ) );
    $check( !$ok, 'the used plan is refused a second time' );
    $zone = (string)( $c['layout']['zones'][0]['identifier'] ?? '' );
    $args = array( 'layout_id' => $layoutId, 'zone' => $zone, 'definition' => $def );
    list( $ok, , $text ) = $call( 'layout_block_add', $args );
    $check( !$ok && strpos( $text, 'runs only as a planned change' ) !== false, 'layout_block_add called directly is refused' );
    list( $ok, $b, $text ) = $planApply( 'layout_block_add', $args );
    $check( $ok && (int)( $b['block_id'] ?? 0 ) > 0, "layout_block_add over stdio: block " . ( $b['block_id'] ?? '?' ) . " in $zone" . ( $ok ? '' : ": $text" ) );
    list( $ok, $d, $text ) = $planApply( 'layout_draft_discard', array( 'layout_id' => $layoutId ) );
    $check( $ok, 'layout_draft_discard over stdio: the layout never published goes with its draft' . ( $ok ? '' : ": $text" ) );
    list( $ok, , $text ) = $call( 'layout_read', array( 'layout_id' => $layoutId, 'draft' => true ) );
    $check( !$ok, "layout_read: $ident is gone" );
}

fclose( $pipes[0] );
proc_close( $proc );
printf( "\n%s: layout write units over stdio, %.1f s\n", $fails ? 'FAIL' : 'PASS', microtime( true ) - $t0 );
exit( $fails ? 1 : 0 );
