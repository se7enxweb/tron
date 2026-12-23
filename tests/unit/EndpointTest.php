<?php
/**
 * Named endpoints ([Endpoint_<id>]): the settings, what each endpoint offers (tools, resources, prompts), the token
 * scope on top, the endpoint's policy, the audit, and the HTTP conformance of each shipped example endpoint.
 *
 * @copyright Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package tron
 */

final class TronEndpointTest extends TronTestCase
{
    private static function settings( array $endpoints ): array
    {
        return $endpoints + array( 'WebSettings' => array( 'Network' => 'enabled', 'CacheTTL' => 0 ),
                                   'RootProgramSettings' => array( 'Enabled' => 'enabled' ),
                                   'ServerSettings' => array( 'PageSize' => 1000 ) );
    }

    /** The shipped tron.ini, read the way eZINI reads it. */
    private static function shipped(): array
    {
        $ini = tronIniParser::parse( (string)file_get_contents( dirname( __DIR__, 2 ) . '/settings/tron.ini.append.php' ), 'tron.ini.append.php' );
        return $ini['blocks'];
    }

    private static function session( int $user, ?tronEndpoint $e, array $scopes = array( '*' ) ): tronSession
    {
        $s = TronFixture::session( $user, 'http', '2025-11-25', $scopes );
        $s->principal->endpoint = $e;
        return $s;
    }

    private static function names( tronServer $server, tronSession $s, string $method, string $key ): array
    {
        $r = $server->handle( array( 'jsonrpc' => '2.0', 'id' => 1, 'method' => $method ), $s );
        return array_column( $r['result'][$key], 'name' );
    }

    public function testSettings(): void
    {
        $errors = null;
        $all = tronEndpoint::all( array(
            'Endpoint_a' => array( 'Enabled' => 'enabled', 'Programs' => array( 'centre', '', 'centre', 'web' ), 'Tools' => array( 'centre_ticket_get' ) ),
            'Endpoint_b' => array( 'Path' => '/mcp/b/', 'Policy' => 'tron/admin', 'Title' => ' B ' ),
            'Endpoint_Bad' => array( 'Enabled' => 'enabled' ),
            'Endpoint_c' => array( 'Policy' => 'nofunction' ),
            'Endpoint_d' => array( 'Path' => '../etc' ),
            'HTTPSettings' => array( 'Enabled' => 'true' ),
        ), $errors );
        $this->assertSame( array( 'a', 'b' ), array_keys( $all ) );
        $this->assertSame( array( 'Bad', 'c', 'd' ), array_keys( $errors ) );
        $a = $all['a'];
        $this->assertTrue( $a->enabled );
        $this->assertSame( 'tron/mcp/a', $a->path );
        $this->assertSame( array( 'tron', 'use' ), $a->policy );
        $this->assertSame( array( 'centre', 'web' ), $a->programs );
        $b = $all['b'];
        $this->assertFalse( $b->enabled, 'disabled unless enabled' );
        $this->assertSame( 'mcp/b', $b->path );
        $this->assertSame( array( 'tron', 'admin' ), $b->policy );
        $this->assertSame( 'B', $b->title );

        $this->assertTrue( tronEndpoint::find( array( 'Endpoint_a' => array( 'Enabled' => 'enabled' ) ), 'a' ) !== null );
        $this->assertSame( null, tronEndpoint::find( array( 'Endpoint_b' => array() ), 'b' ), 'disabled: not found' );
        $this->assertSame( null, tronEndpoint::find( array(), 'nope' ) );
        $this->assertSame( null, tronEndpoint::find( array( 'Endpoint_a' => array( 'Enabled' => 'enabled' ) ), '../a' ) );
    }

    public function testCovers(): void
    {
        $e = tronEndpoint::fromGroup( 'x', array( 'Programs' => array( 'centre', 'class' ), 'Tools' => array( 'class_list', 'class_describe' ) ) );
        $this->assertTrue( $e->covers( 'tron', 'tron_status' ), 'the core always' );
        $this->assertTrue( $e->covers( 'centre' ) );
        $this->assertTrue( $e->covers( 'centre', 'centre_ticket_create' ), 'no centre tool listed: all of centre' );
        $this->assertTrue( $e->covers( 'class', 'class_list' ) );
        $this->assertFalse( $e->covers( 'class', 'class_update' ), 'class narrowed to its listed tools' );
        $this->assertTrue( $e->covers( 'class' ), 'the program itself (its prompts, resources)' );
        $this->assertFalse( $e->covers( 'web' ) );
        $this->assertFalse( $e->covers( 'web', 'web_fetch' ) );
    }

    public function testTheShippedExamplesAreDisabledAndSkipMissingPrograms(): void
    {
        $ini = self::shipped();
        $all = tronEndpoint::all( $ini );
        $this->assertSame( array( 'editor', 'ops' ), array_keys( $all ) );
        foreach ( $all as $e )
            $this->assertFalse( $e->enabled, "{$e->id} ships disabled" );
        $this->assertSame( array( 'content', 'search', 'node', 'class', 'richtext' ), $all['editor']->programs );
        $this->assertSame( array( 'ini', 'tpl', 'layout', 'role', 'validate', 'diff', 'system', 'web', 'browser', 'api' ), $all['ops']->programs );
        $this->assertSame( array( 'tron', 'admin' ), $all['ops']->policy );

        $f = TronFixture::build( array( 'settings' => self::settings( array() ) ) );
        $server = $f['server'];
        $programs = $server->option( 'programs' );
        $programs[] = array( 'name' => 'richtext', 'state' => 'failed', 'reason' => 'boom' );
        $st = $all['editor']->status( array_filter( $programs, function ( $r ) { return $r['name'] !== 'richtext'; } ), $server->registry()->toolPrograms() );
        $this->assertSame( array( 'content', 'search', 'node', 'class' ), $st['programs'] );
        $this->assertSame( array( 'richtext' => 'not installed here' ), $st['skipped'], 'a missing program is skipped with a note' );
        $st = $all['editor']->status( $programs, $server->registry()->toolPrograms() );
        $this->assertSame( 'failed: boom', $st['skipped']['richtext'] );
        $this->assertSame( '/tron/mcp/editor', $st['path'] );
        $ops = $all['ops']->status( $server->option( 'programs' ), $server->registry()->toolPrograms() );
        $this->assertTrue( $ops['tools'] > 10, 'ops offers the root programs' );
        $def = tronEndpoint::defaultStatus( $server->option( 'programs' ), $server->registry()->toolPrograms() );
        $this->assertSame( '/tron/mcp', $def['path'] );
        $this->assertTrue( $def['tools'] > $ops['tools'] );
    }

    public function testToolsResourcesAndPromptsFollowTheEndpoint(): void
    {
        $f = TronFixture::build( array( 'settings' => self::settings( array() ) ) );
        $server = $f['server'];
        $all = self::names( $server, self::session( TronFixture::ADMIN, null ), 'tools/list', 'tools' );
        $this->assertContains( 'centre_ticket_list', $all );
        $this->assertContains( 'web_fetch', $all );

        $e = tronEndpoint::fromGroup( 'board', array( 'Enabled' => 'enabled', 'Programs' => array( 'centre', 'nosuch' ),
                                                       'Tools' => array( 'centre_ticket_list', 'centre_ticket_get' ) ) );
        $s = self::session( TronFixture::ADMIN, $e );
        $tools = self::names( $server, $s, 'tools/list', 'tools' );
        foreach ( $tools as $n )
            $this->assertTrue( strpos( $n, 'tron_' ) === 0 || in_array( $n, array( 'centre_ticket_list', 'centre_ticket_get' ), true ), "$n offered" );
        $this->assertContains( 'centre_ticket_list', $tools );
        $this->assertContains( 'tron_status', $tools, 'the core stays' );
        $this->assertNotContains( 'web_fetch', $tools );

        $refused = TronFixture::call( $server, $s, 'web_fetch', array( 'url' => 'https://example.com/' ) );
        $this->assertSame( 'Unknown tool: web_fetch', $refused['error']['message'] ?? null, 'outside the endpoint: unknown' );
        $refused = TronFixture::call( $server, $s, 'centre_ticket_create', array( 'title' => 'x' ) );
        $this->assertSame( 'Unknown tool: centre_ticket_create', $refused['error']['message'] ?? null, 'a tool the finer list leaves out' );

        // prompts and resources follow their program's membership
        $prompts = self::names( $server, $s, 'prompts/list', 'prompts' );
        $this->assertContains( 'centre_weekly_review', $prompts );
        $other = tronEndpoint::fromGroup( 'webonly', array( 'Programs' => array( 'web' ) ) );
        $sw = self::session( TronFixture::ADMIN, $other );
        $this->assertNotContains( 'centre_weekly_review', self::names( $server, $sw, 'prompts/list', 'prompts' ) );
        $g = $server->handle( array( 'jsonrpc' => '2.0', 'id' => 1, 'method' => 'prompts/get', 'params' => array( 'name' => 'centre_weekly_review' ) ), $sw );
        $this->assertSame( 'Unknown prompt: centre_weekly_review', $g['error']['message'] ?? null );
        $tpl = $server->handle( array( 'jsonrpc' => '2.0', 'id' => 1, 'method' => 'resources/templates/list' ), $sw );
        foreach ( $tpl['result']['resourceTemplates'] as $r )
            $this->assertTrue( strpos( $r['uriTemplate'], 'centre://' ) !== 0, 'no centre resources: ' . $r['uriTemplate'] );
        $read = $server->handle( array( 'jsonrpc' => '2.0', 'id' => 1, 'method' => 'resources/read', 'params' => array( 'uri' => 'centre://board/main' ) ), $sw );
        $this->assertTrue( isset( $read['error'] ) );

        // the token's scope narrows further
        $scoped = self::session( TronFixture::ADMIN, tronEndpoint::fromGroup( 'two', array( 'Programs' => array( 'centre', 'web' ) ) ), array( 'web' ) );
        $tools = self::names( $server, $scoped, 'tools/list', 'tools' );
        $this->assertContains( 'web_fetch', $tools );
        $this->assertNotContains( 'centre_ticket_list', $tools, 'the token scope narrows the endpoint' );

        // the pipe and the plan cannot reach around the endpoint
        $p = TronFixture::call( $server, $s, 'tron_plan', array( 'tool' => 'centre_ticket_create', 'arguments' => array( 'title' => 'x' ) ) );
        $this->assertTrue( !empty( $p['result']['isError'] ) || isset( $p['error'] ), 'tron_plan refuses a tool outside the endpoint' );
    }

    public function testInitializeNamesTheEndpoint(): void
    {
        $f = TronFixture::build();
        $e = tronEndpoint::fromGroup( 'board', array( 'Enabled' => 'enabled', 'Programs' => array( 'centre' ), 'Title' => 'Board room', 'Instructions' => 'Mind the board.' ) );
        $s = new tronSession( new tronPrincipal( TronFixture::ADMIN, 'admin' ), 'stdio', true, null, 'test' );
        $s->principal->endpoint = $e;
        $r = $f['server']->handle( array( 'jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize',
            'params' => array( 'protocolVersion' => '2025-11-25', 'capabilities' => array(), 'clientInfo' => array( 'name' => 't', 'version' => '1' ) ) ), $s );
        $this->assertSame( 'Board room', $r['result']['serverInfo']['title'] );
        $this->assertContains( "endpoint 'board'", $r['result']['instructions'] );
        $this->assertContains( 'Mind the board.', $r['result']['instructions'] );
    }

    public function testAuditRecordsTheEndpoint(): void
    {
        $f = TronFixture::build();
        $s = self::session( TronFixture::ADMIN, tronEndpoint::fromGroup( 'board', array( 'Programs' => array( 'centre' ) ) ) );
        TronFixture::call( $f['server'], $s, 'tron_whoami' );
        $e = end( $f['audit']->entries );
        $this->assertSame( 'board', json_decode( $e['detail'], true )['endpoint'] );
        $this->assertFalse( isset( $e['endpoint'] ), 'no stray key for the sinks' );
        TronFixture::call( $f['server'], self::session( TronFixture::ADMIN, null ), 'tron_whoami' );
        $e = end( $f['audit']->entries );
        $this->assertFalse( isset( json_decode( $e['detail'], true )['endpoint'] ), '/tron/mcp records none' );
    }

    // ------------------------------------------------------------------ HTTP

    private static function http( array $f, ?tronEndpoint $e ): tronHttpTransport
    {
        $tokens = $f['tokens'];
        return new tronHttpTransport( $f['server'], function ( string $t, ?string &$reason = null ) use ( $tokens ) {
            return $tokens->authenticate( $t, $reason );
        }, TronFixture::access(), $f['audit'], array( 'endpoint' => $e ), function () { return TronFixture::NOW; } );
    }

    private static function post( tronHttpTransport $http, string $token, array $body, ?string $version = '2025-11-25' ): tronHttpResponse
    {
        $h = array( 'Content-Type' => 'application/json', 'Accept' => 'application/json, text/event-stream', 'Authorization' => 'Bearer ' . $token );
        if ( $version !== null )
            $h['MCP-Protocol-Version'] = $version;
        return $http->handle( new tronHttpRequest( 'POST', $h, json_encode( $body ), '198.51.100.9' ) );
    }

    /** The conformance sequence per endpoint: initialize, initialized, tools/list, tools/call, for each shipped example. */
    public function testHttpConformancePerShippedEndpoint(): void
    {
        $ini = self::shipped();
        foreach ( array( 'Endpoint_editor', 'Endpoint_ops' ) as $g )
            $ini[$g]['Enabled'] = 'enabled';
        $f = TronFixture::build( array( 'settings' => self::settings( array() ) ) );
        $token = $f['tokens']->create( TronFixture::ADMIN, 'endpoint test', 5 )['token'];
        foreach ( array( '', 'editor', 'ops' ) as $id )
        {
            $e = $id === '' ? null : tronEndpoint::find( $ini, $id );
            $this->assertTrue( $id === '' || $e !== null, "endpoint $id" );
            $http = self::http( $f, $e );
            $init = self::post( $http, $token, array( 'jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize',
                'params' => array( 'protocolVersion' => '2025-11-25', 'capabilities' => new stdClass(), 'clientInfo' => array( 'name' => 't', 'version' => '1' ) ) ), null );
            $this->assertSame( 200, $init->status, "initialize $id" );
            $d = json_decode( $init->body, true );
            $this->assertSame( '2025-11-25', $d['result']['protocolVersion'] );
            $this->assertSame( $id === '' ? 'Exponential tron' : $e->title, $d['result']['serverInfo']['title'] );
            $this->assertSame( 202, self::post( $http, $token, array( 'jsonrpc' => '2.0', 'method' => 'notifications/initialized' ) )->status );
            $list = json_decode( self::post( $http, $token, array( 'jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list' ) )->body, true );
            $names = array_column( $list['result']['tools'], 'name' );
            $this->assertContains( 'tron_whoami', $names, $id );
            foreach ( $list['result']['tools'] as $t )
            {
                $this->assertTrue( isset( $t['annotations']['readOnlyHint'] ), $t['name'] );
                if ( $e )
                {
                    $program = (string)strstr( $t['name'] . '_', '_', true );
                    $this->assertTrue( $e->covers( $program, $t['name'] ), "$id offers {$t['name']}" );
                }
            }
            if ( $id === 'ops' )
            {
                $this->assertContains( 'web_fetch', $names );
                $this->assertNotContains( 'centre_ticket_list', $names );
            }
            if ( $id === 'editor' )
                $this->assertNotContains( 'web_fetch', $names );
            if ( $id === '' )
                $this->assertContains( 'centre_ticket_list', $names );
            $call = json_decode( self::post( $http, $token, array( 'jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/call', 'params' => array( 'name' => 'tron_whoami' ) ) )->body, true );
            $this->assertSame( 'admin', $call['result']['structuredContent']['login'], "call through $id" );
            $entry = end( $f['audit']->entries );
            $detail = json_decode( $entry['detail'], true );
            $this->assertSame( $id === '' ? null : $id, $detail['endpoint'] ?? null, "audit of $id" );
        }
    }

    public function testEndpointPolicyIsChecked(): void
    {
        $f = TronFixture::build();
        $token = $f['tokens']->create( TronFixture::VIEWER, 'viewer', 5 )['token'];
        $ops = tronEndpoint::fromGroup( 'ops', array( 'Enabled' => 'enabled', 'Policy' => 'tron/admin', 'Programs' => array( 'system' ) ) );
        $r = self::post( self::http( $f, $ops ), $token, array( 'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list' ) );
        $this->assertSame( 403, $r->status );
        $this->assertContains( 'tron/admin', $r->body );
        $e = end( $f['audit']->entries );
        $this->assertSame( 'auth', $e['method'] );
        $this->assertContains( 'endpoint ops', $e['detail'] );
        $plain = tronEndpoint::fromGroup( 'board', array( 'Enabled' => 'enabled', 'Programs' => array( 'centre' ) ) );
        $this->assertSame( 200, self::post( self::http( $f, $plain ), $token, array( 'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list' ) )->status,
                           'the default policy is tron/use' );
    }
}
