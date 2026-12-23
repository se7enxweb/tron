<?php
/**
 * The MCP tool annotations and icons per protocol version, on both protocol layers, and input schemas derived from
 * typed handlers.
 *
 * @copyright Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package tron
 */

final class TronToolAnnotationsTest extends TronTestCase
{
    private static function tool( array $d ): tronTool
    {
        return tronTool::define( $d + array( 'name' => 'x_tool', 'description' => 'd', 'handler' => function ( array $a, tronCallContext $c ) { return array(); } ) );
    }

    public function testAnnotationsOfReadAndWriteTools(): void
    {
        $r = self::tool( array( 'title' => 'Read it' ) )->definition();
        $this->assertSame( array( 'title' => 'Read it', 'readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false ), $r['annotations'] );
        $w = self::tool( array( 'write' => true, 'destructive' => true ) )->definition();
        $this->assertFalse( $w['annotations']['readOnlyHint'] );
        $this->assertTrue( $w['annotations']['destructiveHint'] );
        $this->assertFalse( $w['annotations']['idempotentHint'] );
        $i = self::tool( array( 'write' => true, 'idempotent' => true ) )->definition();
        $this->assertTrue( $i['annotations']['idempotentHint'] );
        $this->assertFalse( $i['annotations']['destructiveHint'] );
        $ro = self::tool( array( 'destructive' => true ) )->definition();
        $this->assertFalse( $ro['annotations']['destructiveHint'], 'a read tool is never destructive' );
    }

    public function testOpenWorldFollowsTheProgramAndCanBeOverridden(): void
    {
        foreach ( array( 'web' => true, 'browser' => true, 'api' => true, 'content' => false, 'ini' => false, 'tron' => false ) as $program => $open )
        {
            $t = self::tool( array() );
            $t->program = $program;
            $this->assertSame( $open, $t->definition()['annotations']['openWorldHint'], $program );
        }
        $t = self::tool( array( 'openWorld' => false ) );
        $t->program = 'web';
        $this->assertFalse( $t->definition()['annotations']['openWorldHint'], 'a tool of web that stays local' );
        $t = self::tool( array( 'openWorld' => true ) );
        $t->program = 'content';
        $this->assertTrue( $t->definition()['annotations']['openWorldHint'] );
    }

    private static function withWeb(): array
    {
        return TronFixture::build( array( 'settings' => array( 'WebSettings' => array( 'Network' => 'enabled', 'CacheTTL' => 0 ),
                                                                'RootProgramSettings' => array( 'Enabled' => 'enabled' ),
                                                                'ServerSettings' => array( 'PageSize' => 1000 ) ) ) );
    }

    public function testTheShippedProgramsAnnotateEveryTool(): void
    {
        $f = self::withWeb();
        $s = TronFixture::session( TronFixture::ADMIN );
        $list = $f['server']->handle( array( 'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list' ), $s )['result']['tools'];
        $this->assertTrue( count( $list ) > 20 );
        $this->assertContains( 'web_fetch', array_column( $list, 'name' ) );
        $tools = array();
        foreach ( $f['server']->registry()->tools() as $t )
            $tools[$t->name] = $t;
        foreach ( $list as $d )
        {
            $a = $d['annotations'];
            foreach ( array( 'title', 'readOnlyHint', 'destructiveHint', 'idempotentHint', 'openWorldHint' ) as $k )
                $this->assertTrue( array_key_exists( $k, $a ), "{$d['name']} has $k" );
            $t = $tools[$d['name']];
            $this->assertSame( !$t->write, $a['readOnlyHint'], $d['name'] );
            if ( in_array( $t->program, array( 'web', 'browser', 'api' ), true ) )
                $this->assertTrue( $a['openWorldHint'], "{$d['name']} reaches outside the site" );
            if ( in_array( $t->program, array( 'content', 'ini', 'tpl', 'class', 'role', 'search', 'node', 'layout', 'centre' ), true ) )
                $this->assertFalse( $a['openWorldHint'], "{$d['name']} stays in the site" );
        }
    }

    public function testWhatEachProtocolVersionCarries(): void
    {
        $t = self::tool( array( 'title' => 'T', 'icons' => array( array( 'src' => 'https://example.com/i.svg', 'mimeType' => 'image/svg+xml', 'sizes' => array( 'any' ), 'theme' => 'dark' ) ),
                                'outputSchema' => array( 'type' => 'object' ) ) );
        $old = $t->definition( false, '2024-11-05' );
        $this->assertFalse( isset( $old['annotations'] ), '2024-11-05 has no annotations' );
        $this->assertFalse( isset( $old['title'] ) );
        $this->assertFalse( isset( $old['icons'] ) );
        $a = $t->definition( false, '2025-03-26' );
        $this->assertTrue( isset( $a['annotations'] ) );
        $this->assertSame( 'T', $a['annotations']['title'] );
        $this->assertFalse( isset( $a['title'] ), 'the tool title is 2025-06-18' );
        $b = $t->definition( true, '2025-06-18' );
        $this->assertSame( 'T', $b['title'] );
        $this->assertTrue( isset( $b['outputSchema'] ) );
        $this->assertFalse( isset( $b['icons'] ), 'icons are 2025-11-25' );
        $c = $t->definition( true, '2025-11-25' );
        $this->assertSame( array( array( 'src' => 'https://example.com/i.svg', 'mimeType' => 'image/svg+xml', 'sizes' => array( 'any' ), 'theme' => 'dark' ) ), $c['icons'] );
        $this->assertSame( json_encode( $c ), json_encode( $t->definition( true ) ), 'no version: the newest' );
    }

    public function testIconsAreChecked(): void
    {
        foreach ( array( array( array( 'src' => 'http://example.com/i.png' ) ), array( array( 'mimeType' => 'image/png' ) ),
                         array( array( 'src' => 'javascript:alert(1)' ) ), array( array( 'src' => 'https://example.com/i.png', 'theme' => 'blue' ) ), 'x' ) as $bad )
        {
            $threw = false;
            try
            {
                self::tool( array( 'icons' => $bad ) );
            }
            catch ( InvalidArgumentException $e )
            {
                $threw = true;
            }
            $this->assertTrue( $threw, json_encode( $bad ) );
        }
        $this->assertCount( 1, self::tool( array( 'icons' => array( array( 'src' => 'data:image/png;base64,AAAA' ) ) ) )->icons );
    }

    /** tools/list over each version on the layer this PHP runs (the suite runs on legacy and on the SDK layer in CI). */
    public function testToolsListPerVersionOnTheProtocolLayer(): void
    {
        $f = self::withWeb();
        foreach ( tronProtocol::VERSIONS as $v )
        {
            $s = new tronSession( new tronPrincipal( TronFixture::ADMIN, 'admin' ), 'stdio', true, null, 'test' );
            $init = $f['server']->handle( array( 'jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize',
                'params' => array( 'protocolVersion' => $v, 'capabilities' => array(), 'clientInfo' => array( 'name' => 't', 'version' => '1' ) ) ), $s );
            $this->assertSame( $v, $init['result']['protocolVersion'], "negotiated $v on " . $f['server']->protocol()->name() );
            $f['server']->handle( array( 'jsonrpc' => '2.0', 'method' => 'notifications/initialized' ), $s );
            $list = $f['server']->handle( array( 'jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list' ), $s )['result']['tools'];
            $web = null;
            foreach ( $list as $d )
                if ( $d['name'] === 'web_fetch' )
                    $web = $d;
            $this->assertTrue( $web !== null, "web_fetch listed for $v" );
            if ( $v === '2024-11-05' )
                $this->assertFalse( isset( $web['annotations'] ), $v );
            else
            {
                $this->assertTrue( $web['annotations']['openWorldHint'], $v );
                $this->assertTrue( $web['annotations']['readOnlyHint'], $v );
            }
            $this->assertSame( strcmp( $v, '2025-06-18' ) >= 0, isset( $web['title'] ), "title for $v" );
        }
    }

    // ------------------------------------------------------------------ typed handlers

    public function testSchemaDerivedFromATypedHandler(): void
    {
        $t = tronTool::define( array(
            'name' => 'x_peek',
            'handler' =>
                /**
                 * Peek at one node.
                 *
                 * Longer text that is not the summary.
                 *
                 * @param int      $node_id  The node to read
                 * @param string   $language A locale such as eng-GB;
                 *                           empty: the main language
                 * @param bool     $hidden   Include hidden attributes
                 * @param float    $ratio    A ratio
                 * @param int[]    $ids      More nodes
                 * @param ?int     $depth    How deep
                 */
                function ( int $node_id, string $language = '', bool $hidden = false, float $ratio = 0.5, array $ids = array(), ?int $depth = null, ?tronCallContext $ctx = null ) {
                    return array( 'node_id' => $node_id, 'language' => $language, 'hidden' => $hidden, 'ratio' => $ratio, 'ids' => $ids, 'depth' => $depth,
                                  'ctx' => $ctx instanceof tronCallContext );
                },
        ) );
        $this->assertSame( 'Peek at one node.', $t->description, 'the docblock summary' );
        $this->assertTrue( $t->derivedSchema );
        $s = $t->inputSchema;
        $this->assertSame( array( 'node_id' ), $s['required'] );
        $this->assertFalse( $s['additionalProperties'] );
        $this->assertSame( array( 'type' => 'integer', 'description' => 'The node to read' ), $s['properties']['node_id'] );
        $this->assertSame( array( 'type' => 'string', 'description' => 'A locale such as eng-GB; empty: the main language', 'default' => '' ), $s['properties']['language'] );
        $this->assertSame( 'boolean', $s['properties']['hidden']['type'] );
        $this->assertSame( false, $s['properties']['hidden']['default'] );
        $this->assertSame( 'number', $s['properties']['ratio']['type'] );
        $this->assertSame( array( 'type' => 'array', 'items' => array( 'type' => 'integer' ), 'description' => 'More nodes', 'default' => array() ), $s['properties']['ids'] );
        $this->assertSame( array( 'integer', 'null' ), $s['properties']['depth']['type'] );
        $this->assertFalse( isset( $s['properties']['ctx'] ), 'the context is no argument' );

        $f = TronFixture::build();
        $ctx = new tronCallContext( TronFixture::session( TronFixture::ADMIN ), $f['server']->environment(), TronFixture::access() );
        $out = call_user_func( $t->handler, array( 'node_id' => 2.0, 'ratio' => 1, 'ids' => array( 3 ) ), $ctx );
        $this->assertSame( array( 'node_id' => 2, 'language' => '', 'hidden' => false, 'ratio' => 1.0, 'ids' => array( 3 ), 'depth' => null, 'ctx' => true ), $out );
    }

    public function testTypedHandlerThroughTheServer(): void
    {
        $dir = TronFixture::tmp( 'typed-program' );
        TronFixture::write( $dir . '/typedext/tron/program.json', json_encode( array( 'name' => 'typed', 'class' => 'tronTypedTestProgram', 'file' => 'program.php', 'version' => '0.0.0.1' ) ) );
        TronFixture::write( $dir . '/typedext/program.php', '<?php
final class tronTypedTestProgram implements tronProgram
{
    public function name(): string { return "typed"; }
    public function register( tronRegistry $r, tronEnvironment $env ): void
    {
        $r->tool( tronTool::define( array( "name" => "typed_add", "description" => "Adds.",
            /** @param int $a first @param int $b second */
            "handler" => function ( int $a, int $b = 1 ) { return array( "sum" => $a + $b ); } ) ) );
    }
}' );
        $f = TronFixture::build( array( 'extensions' => array( 'typedext' => $dir . '/typedext' ) ) );
        if ( !$f['server']->registry()->findTool( 'typed_add' ) )
        {
            $rows = array_filter( $f['server']->option( 'programs' ), function ( $r ) { return $r['name'] === 'typed'; } );
            $this->fail( 'typed program not loaded: ' . json_encode( array_values( $rows ) ) );
        }
        $s = TronFixture::session( TronFixture::ADMIN );
        $this->assertSame( array( 'sum' => 5 ), TronFixture::data( TronFixture::call( $f['server'], $s, 'typed_add', array( 'a' => 2, 'b' => 3 ) ) ) );
        $this->assertSame( array( 'sum' => 3 ), TronFixture::data( TronFixture::call( $f['server'], $s, 'typed_add', array( 'a' => 2 ) ) ) );
        $bad = TronFixture::call( $f['server'], $s, 'typed_add', array( 'a' => 'x' ) );
        $this->assertTrue( $bad['result']['isError'], 'the derived schema is checked' );
        $extra = TronFixture::call( $f['server'], $s, 'typed_add', array( 'a' => 1, 'c' => 1 ) );
        $this->assertTrue( $extra['result']['isError'], 'no unknown arguments' );
    }

    public function testHandWrittenSchemaWins(): void
    {
        $schema = array( 'type' => 'object', 'properties' => array( 'a' => array( 'type' => 'integer', 'minimum' => 10 ) ), 'required' => array( 'a' ) );
        $t = tronTool::define( array( 'name' => 'x_hand', 'description' => 'd', 'inputSchema' => $schema,
                                      'handler' => function ( int $a ) { return array( 'a' => $a ); } ) );
        $this->assertSame( $schema, $t->inputSchema );
        $this->assertFalse( $t->derivedSchema );
        $f = TronFixture::build();
        $ctx = new tronCallContext( TronFixture::session( TronFixture::ADMIN ), $f['server']->environment(), TronFixture::access() );
        $this->assertSame( array( 'a' => 12 ), call_user_func( $t->handler, array( 'a' => 12 ), $ctx ), 'the typed handler is still adapted' );
    }

    public function testClassicHandlersStayClassic(): void
    {
        $t = tronTool::define( array( 'name' => 'x_classic', 'description' => 'd', 'handler' => function ( array $args, tronCallContext $ctx ) { return $args; } ) );
        $this->assertSame( array( 'type' => 'object' ), $t->inputSchema );
        $this->assertFalse( $t->derivedSchema );
        $u = tronTool::define( array( 'name' => 'x_untyped', 'description' => 'd', 'handler' => function ( $args, $ctx ) { return $args; } ) );
        $this->assertFalse( $u->derivedSchema );
        $n = tronTool::define( array( 'name' => 'x_none', 'description' => 'd', 'handler' => function () { return 'x'; } ) );
        $this->assertFalse( $n->derivedSchema );
    }

    public function testWhatReflectionCannotExpressNeedsASchema(): void
    {
        $cases = array(
            'untyped' => function ( int $a, $b ) { return 1; },
            'object' => function ( int $a, DateTime $b ) { return 1; },
            'no description' => function ( int $a ) { return 1; },
        );
        foreach ( $cases as $why => $h )
        {
            $threw = false;
            try
            {
                tronTool::define( array( 'name' => 'x_bad', 'description' => $why === 'no description' ? '' : 'd', 'handler' => $h ) );
            }
            catch ( InvalidArgumentException $e )
            {
                $threw = true;
            }
            $this->assertTrue( $threw, $why );
        }
        // with a hand-written schema the untyped parameter is fine: 'typed' forces the adapter
        $t = tronTool::define( array( 'name' => 'x_forced', 'description' => 'd', 'typed' => false, 'handler' => function ( int $a ) { return 1; } ) );
        $this->assertFalse( $t->derivedSchema );
    }

    public function testBackedEnumsBecomeEnumLists(): void
    {
        if ( PHP_VERSION_ID < 80100 )
        {
            $this->assertTrue( true, 'enums need PHP 8.1' );
            return;
        }
        if ( !class_exists( 'TronTestMode', false ) )
            eval( 'enum TronTestMode: string { case Brief = "brief"; case Full = "full"; }' );
        $h = eval( 'return function ( TronTestMode $mode = TronTestMode::Brief ) { return array( "mode" => $mode->name ); };' );
        $t = tronTool::define( array( 'name' => 'x_enum', 'description' => 'd', 'handler' => $h ) );
        $this->assertSame( array( 'type' => 'string', 'enum' => array( 'brief', 'full' ), 'default' => 'brief' ), $t->inputSchema['properties']['mode'] );
        $f = TronFixture::build();
        $ctx = new tronCallContext( TronFixture::session( TronFixture::ADMIN ), $f['server']->environment(), TronFixture::access() );
        $this->assertSame( array( 'mode' => 'Full' ), call_user_func( $t->handler, array( 'mode' => 'full' ), $ctx ) );
        $this->assertSame( array( 'mode' => 'Brief' ), call_user_func( $t->handler, array(), $ctx ) );
    }
}
