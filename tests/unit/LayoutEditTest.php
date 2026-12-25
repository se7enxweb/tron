<?php
/**
 * The write units of the program "layout" on the array source: a landing page from layout_create through blocks,
 * a linked zone and publishing to a rule that gives it to a page; a draft of a published layout and its discard;
 * shared layouts and linked zones refused for block writes; the parameter, view type and rule checks; direct calls
 * refused (every write is a planned change); a plan bound to the state it was made on; policies; the audit.
 *
 * @copyright Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package tron
 */

require_once dirname( __DIR__ ) . '/lib/programsworld.php';
require_once dirname( __DIR__ ) . '/lib/layoutworld.php';

final class TronLayoutEditTest extends TronTestCase
{
    const D = TronFixture::DECIDER;

    /** plan + apply that must work; returns the apply's answer, checked against the unit's output type. */
    private function apply( array $w, string $tool, array $args, int $user = self::D ): array
    {
        list( $p, $a ) = TronLayoutWorld::planApply( $w, $user, $tool, $args );
        $this->assertFalse( $p['error'], "$tool plan: " . $p['text'] );
        $this->assertFalse( $a['error'], "$tool apply: " . $a['text'] );
        $u = tronUnitCatalog::byTool( $tool );
        $this->assertSame( array(), tronSchemaValidator::validate( tronUnitTypes::schema( $u['out'] ), $a['body'] ), "$tool answers {$u['out']}" );
        return $a['body'];
    }

    /** The error text of a dry run that must fail. */
    private function refused( array $w, string $tool, array $args, int $user = self::D ): string
    {
        $p = TronLayoutWorld::call( $w, $user, 'tron_plan', array( 'tool' => $tool, 'arguments' => $args ) );
        $this->assertTrue( $p['error'], "$tool is refused: " . $p['text'] );
        return $p['text'];
    }

    private function read( array $w, array $args ): array
    {
        $r = TronLayoutWorld::call( $w, self::D, 'layout_read', $args );
        $this->assertFalse( $r['error'], $r['text'] );
        return $r['body'];
    }

    public function testLandingPageFromCreateToRule(): void
    {
        $w = TronLayoutWorld::build();
        $snap = tronRowDiff::hash( array( $w['layouts']->layouts, $w['layouts']->zones, $w['layouts']->blocks ) );
        $args = array( 'identifier' => 'spring_sale', 'name' => 'Spring sale', 'layout_type' => 'layout_2' );
        $p = TronLayoutWorld::call( $w, self::D, 'tron_plan', array( 'tool' => 'layout_create', 'arguments' => $args ) );
        $this->assertFalse( $p['error'], $p['text'] );
        $this->assertSame( 4, count( $p['body']['changes'] ), 'the layout and its three zones' );
        $this->assertSame( $snap, tronRowDiff::hash( array( $w['layouts']->layouts, $w['layouts']->zones, $w['layouts']->blocks ) ), 'the dry run changes nothing' );

        $c = $this->apply( $w, 'layout_create', $args );
        $this->assertSame( 'draft', $c['status'] );
        $this->assertSame( array( 'header', 'main', 'footer' ), array_column( $c['layout']['zones'], 'identifier' ) );
        $id = $c['layout_id'];

        $l = $this->apply( $w, 'layout_zone_link', array( 'layout_id' => $id, 'zone' => 'header', 'shared_layout' => 'header_footer' ) );
        $this->assertSame( array( 'layout_id' => 2, 'zone' => 'header' ), $l['layout']['zones'][0]['linked'] );

        $t = $this->apply( $w, 'layout_block_add', array( 'identifier' => 'spring_sale', 'zone' => 'main', 'definition' => 'title', 'name' => 'Heading',
                                                          'parameters' => array( 'title' => 'Spring sale', 'level' => 1, 'use_link' => false ) ) );
        $title = $t['block_id'];
        $this->assertSame( array( 'level' => '1', 'title' => 'Spring sale', 'use_link' => '0' ), (array)$t['layout']['zones'][1]['blocks'][0]['parameters'] );
        $this->assertSame( 'default', $t['layout']['zones'][1]['blocks'][0]['view_type'] );

        $list = $this->apply( $w, 'layout_block_add', array( 'identifier' => 'spring_sale', 'zone' => 'main', 'definition' => 'list', 'view_type' => 'grid',
                                                             'item_view_type' => 'overlay', 'position' => 1, 'parameters' => array( 'columns' => 3, 'parent_node' => 60, 'tags' => array( 'news', 'health' ) ) ) );
        $this->assertSame( array( $list['block_id'], $title ), array_column( $list['layout']['zones'][1]['blocks'], 'id' ), 'position 1 is first' );
        $this->assertSame( '["news","health"]', $list['layout']['zones'][1]['blocks'][0]['parameters']->tags ?? $list['layout']['zones'][1]['blocks'][0]['parameters']['tags'] );

        $u = $this->apply( $w, 'layout_block_update', array( 'block_id' => $title, 'view_type' => 'large', 'parameters' => array( 'level' => 2, 'tag' => 'h1' ) ) );
        $this->assertSame( array( 'view_type', 'level', 'tag' ), array_column( $u['changes'], 'field' ) );
        $m = $this->apply( $w, 'layout_block_move', array( 'block_id' => $title, 'position' => 1 ) );
        $this->assertSame( array( $title, $list['block_id'] ), array_column( $m['layout']['zones'][1]['blocks'], 'id' ) );

        $draft = $this->read( $w, array( 'identifier' => 'spring_sale', 'draft' => true ) );
        $this->assertSame( 'header_footer', $draft['zones'][0]['source']['layout_identifier'], 'layout_read resolves the linked zone' );
        $this->assertSame( 2, count( $draft['zones'][1]['blocks'] ) );

        $pub = $this->apply( $w, 'layout_draft_publish', array( 'identifier' => 'spring_sale' ) );
        $this->assertSame( 'published', $pub['status'] );
        $this->assertSame( $id, $pub['layout_id'], 'a layout published for the first time keeps its id' );

        $r = $this->apply( $w, 'layout_rule_add', array( 'identifier' => 'spring_sale', 'targets' => array( array( 'type' => 'path', 'value' => 'Spring-Sale' ) ) ) );
        $this->assertFalse( $r['enabled'], 'a new rule is disabled unless asked' );
        $this->assertSame( 30, $r['rule']['priority'], 'above every rule' );
        $none = TronLayoutWorld::call( $w, self::D, 'layout_rule_resolve', array( 'path' => 'Spring-Sale' ) );
        $this->assertSame( 0, $none['body']['layout_id'] );
        $this->apply( $w, 'layout_rule_enable', array( 'rule_id' => $r['rule_id'] ) );
        $hit = TronLayoutWorld::call( $w, self::D, 'layout_rule_resolve', array( 'node_id' => 61 ) );
        $this->assertSame( 'spring_sale', $hit['body']['layout_identifier'] );

        $up = $this->apply( $w, 'layout_rule_update', array( 'rule_id' => $r['rule_id'], 'priority' => 5, 'conditions' => array( array( 'type' => 'siteaccess', 'value' => 'site' ) ) ) );
        $this->assertSame( array( 'priority', 'conditions' ), array_column( $up['changes'], 'field' ) );
        $this->apply( $w, 'layout_rule_disable', array( 'rule_id' => $r['rule_id'] ) );
        $rm = $this->apply( $w, 'layout_rule_remove', array( 'rule_id' => $r['rule_id'] ) );
        $this->assertSame( null, $rm['rule'] );
        $this->assertFalse( isset( $w['layouts']->rules[$r['rule_id']] ) );

        // every dry run and apply is audited
        $outcomes = array();
        foreach ( $w['audit']->entries as $e )
            if ( ( $e['target'] ?? '' ) === 'layout_block_add' )
                $outcomes[] = $e['outcome'] . ( strpos( (string)( $e['detail'] ?? '' ), '"note":"applied plan ' ) !== false ? ' applied' : '' );
        $this->assertContains( 'dry-run', $outcomes );
        $this->assertContains( 'ok applied', $outcomes );
    }

    public function testDraftOfAPublishedLayoutAndDiscard(): void
    {
        $w = TronLayoutWorld::build();
        $published = tronRowDiff::hash( array( $w['layouts']->layouts[27], $w['layouts']->blocks[300], $w['layouts']->blocks[301] ) );
        $d = $this->apply( $w, 'layout_draft_create', array( 'layout_id' => 27 ) );
        $this->assertSame( 'draft', $d['status'] );
        $this->assertTrue( $d['layout_id'] !== 27 );
        $this->assertContains( 'has a draft already', $this->refused( $w, 'layout_draft_create', array( 'identifier' => 'fit_healthy' ) ) );

        $text = $this->refused( $w, 'layout_block_update', array( 'block_id' => 300, 'name' => 'x' ) );
        $this->assertContains( "belongs to the published layout 'fit_healthy'", $text );
        $this->assertContains( 'its draft (id ' . $d['layout_id'] . ')', $text );

        $draftBlocks = $d['layout']['zones'][1]['blocks'];
        $this->assertSame( array( 'title', 'list' ), array_column( $draftBlocks, 'definition' ) );
        $p = TronLayoutWorld::call( $w, self::D, 'tron_plan', array( 'tool' => 'layout_block_remove', 'arguments' => array( 'block_id' => $draftBlocks[1]['id'] ) ) );
        $this->assertFalse( $p['error'], $p['text'] );
        $this->assertContains( 'the published layout keeps it until the draft is published', $p['text'] );
        $this->apply( $w, 'layout_block_remove', array( 'block_id' => $draftBlocks[1]['id'] ) );
        $this->assertSame( $published, tronRowDiff::hash( array( $w['layouts']->layouts[27], $w['layouts']->blocks[300], $w['layouts']->blocks[301] ) ), 'the published layout is untouched' );

        // publish dry run: what changes per zone
        $pp = TronLayoutWorld::call( $w, self::D, 'tron_plan', array( 'tool' => 'layout_draft_publish', 'arguments' => array( 'identifier' => 'fit_healthy' ) ) );
        $this->assertContains( '"target":"zone main"', $pp['text'] );
        $this->assertContains( 'enabled rule(s) 9', $pp['text'] );

        $x = $this->apply( $w, 'layout_draft_discard', array( 'identifier' => 'fit_healthy' ) );
        $this->assertSame( 'discarded', $x['status'] );
        $this->assertSame( 27, $x['layout_id'] );
        $this->assertSame( null, $w['layouts']->layoutByIdentifier( 'fit_healthy', 1 ) );
        $this->assertSame( $published, tronRowDiff::hash( array( $w['layouts']->layouts[27], $w['layouts']->blocks[300], $w['layouts']->blocks[301] ) ) );
        $this->assertContains( 'has no draft', $this->refused( $w, 'layout_draft_publish', array( 'layout_id' => 27 ) ) );

        // a draft published over the published layout: the published row keeps its id (rule 9 stays valid)
        $d2 = $this->apply( $w, 'layout_draft_create', array( 'layout_id' => 27 ) );
        $this->apply( $w, 'layout_block_add', array( 'layout_id' => $d2['layout_id'], 'zone' => 'main', 'definition' => 'html', 'parameters' => array( 'content' => '<p>New</p>' ) ) );
        $pub = $this->apply( $w, 'layout_draft_publish', array( 'layout_id' => 27 ) );
        $this->assertSame( 27, $pub['layout_id'] );
        $this->assertSame( 3, count( $pub['layout']['zones'][1]['blocks'] ) );
        $this->assertSame( 'fit_healthy', TronLayoutWorld::call( $w, self::D, 'layout_rule_resolve', array( 'path' => 'Fit-Healthy' ) )['body']['layout_identifier'] );
    }

    public function testNeverPublishedLayoutGoesWithItsDraft(): void
    {
        $w = TronLayoutWorld::build();
        $c = $this->apply( $w, 'layout_create', array( 'identifier' => 'tmp_page', 'name' => 'Tmp', 'layout_type' => 'layout_1' ) );
        $this->assertContains( 'has no published version', $this->refused( $w, 'layout_rule_add', array( 'layout_id' => $c['layout_id'], 'targets' => array( array( 'type' => 'path', 'value' => 'Tmp' ) ) ) ) );
        $p = TronLayoutWorld::call( $w, self::D, 'tron_plan', array( 'tool' => 'layout_draft_discard', 'arguments' => array( 'identifier' => 'tmp_page' ) ) );
        $this->assertContains( 'never published', $p['text'] );
        $this->apply( $w, 'layout_draft_discard', array( 'identifier' => 'tmp_page' ) );
        $this->assertSame( null, $w['layouts']->layoutById( $c['layout_id'] ) );
        $this->assertSame( array(), $w['layouts']->zones( $c['layout_id'] ) );
    }

    public function testSharedLayoutsAndLinkedZones(): void
    {
        $w = TronLayoutWorld::build();
        $this->assertContains( "published layout 'header_footer', a shared layout,", $this->refused( $w, 'layout_block_update', array( 'block_id' => 200, 'name' => 'x' ) ) );
        $this->assertContains( "published layout 'header_footer', a shared layout,", $this->refused( $w, 'layout_block_remove', array( 'block_id' => 200 ) ) );
        $this->assertContains( 'shared layout: its published blocks are never written directly', $this->refused( $w, 'layout_block_add', array( 'identifier' => 'header_footer', 'zone' => 'main', 'definition' => 'html' ) ) );

        $d = $this->apply( $w, 'layout_draft_create', array( 'identifier' => 'fit_healthy' ) );
        $text = $this->refused( $w, 'layout_block_add', array( 'layout_id' => $d['layout_id'], 'zone' => 'header', 'definition' => 'html' ) );
        $this->assertContains( "linked to the shared layout 'header_footer' (zone header)", $text );
        $this->assertContains( 'layout_zone_unlink', $text );
        $this->assertContains( 'is not shared', $this->refused( $w, 'layout_zone_link', array( 'layout_id' => $d['layout_id'], 'zone' => 'main', 'shared_layout' => 27 ) ) );
        $this->assertContains( 'has no zone', $this->refused( $w, 'layout_zone_link', array( 'layout_id' => $d['layout_id'], 'zone' => 'main', 'shared_layout' => 'prefooter', 'shared_zone' => 'aside' ) ) );
        $this->assertContains( 'Nothing to change', $this->refused( $w, 'layout_zone_link', array( 'layout_id' => $d['layout_id'], 'zone' => 'header', 'shared_layout' => 2 ) ) );

        $lp = TronLayoutWorld::call( $w, self::D, 'tron_plan', array( 'tool' => 'layout_zone_link', 'arguments' => array( 'layout_id' => $d['layout_id'], 'zone' => 'main', 'shared_layout' => 'prefooter' ) ) );
        $this->assertContains( '2 own block(s) stay stored but are not shown', $lp['text'] );
        $l = $this->apply( $w, 'layout_zone_link', array( 'layout_id' => $d['layout_id'], 'zone' => 'main', 'shared_layout' => 'prefooter' ) );
        $this->assertSame( array( 'layout_id' => 7, 'zone' => 'main' ), $l['layout']['zones'][1]['linked'] );
        $u = $this->apply( $w, 'layout_zone_unlink', array( 'layout_id' => $d['layout_id'], 'zone' => 'header' ) );
        $this->assertSame( null, $u['layout']['zones'][0]['linked'] );
        $this->apply( $w, 'layout_block_add', array( 'layout_id' => $d['layout_id'], 'zone' => 'header', 'definition' => 'html' ) );

        // a shared layout's draft is how its blocks change; the publish dry run names the zones linked to it
        $sd = $this->apply( $w, 'layout_draft_create', array( 'identifier' => 'header_footer' ) );
        $this->apply( $w, 'layout_block_update', array( 'block_id' => $sd['layout']['zones'][0]['blocks'][0]['id'], 'parameters' => array( 'title' => 'Fit & Co' ) ) );
        $pp = TronLayoutWorld::call( $w, self::D, 'tron_plan', array( 'tool' => 'layout_draft_publish', 'arguments' => array( 'identifier' => 'header_footer' ) ) );
        $this->assertContains( 'fit_healthy/footer', $pp['text'] );
    }

    public function testChecks(): void
    {
        $w = TronLayoutWorld::build();
        $this->assertContains( "There is a layout 'fit_healthy' already", $this->refused( $w, 'layout_create', array( 'identifier' => 'fit_healthy', 'name' => 'x', 'layout_type' => 'layout_1' ) ) );
        $this->assertContains( "no layout type 'nope'", $this->refused( $w, 'layout_create', array( 'identifier' => 'n', 'name' => 'x', 'layout_type' => 'nope' ) ) );
        $d = $this->apply( $w, 'layout_draft_create', array( 'identifier' => 'fit_healthy' ) );
        $add = function ( array $more ) use ( $w, $d ) {
            return $this->refused( $w, 'layout_block_add', $more + array( 'layout_id' => $d['layout_id'], 'zone' => 'main', 'definition' => 'title' ) );
        };
        $this->assertContains( "no block type 'carousel'", $add( array( 'definition' => 'carousel' ) ) );
        $this->assertContains( "no zone 'aside'", $add( array( 'zone' => 'aside' ) ) );
        $this->assertContains( "no view type 'huge'", $add( array( 'view_type' => 'huge' ) ) );
        $this->assertContains( "no item view type 'x'", $add( array( 'item_view_type' => 'x' ) ) );
        $this->assertContains( "no parameter 'colour'", $add( array( 'parameters' => array( 'colour' => 'red' ) ) ) );
        $this->assertContains( 'from 1 to 6, not 9', $add( array( 'parameters' => array( 'level' => 9 ) ) ) );
        $this->assertContains( 'is an integer', $add( array( 'parameters' => array( 'level' => 'two' ) ) ) );
        $this->assertContains( 'is one of: \\"\\", h1, h2, p', $add( array( 'parameters' => array( 'tag' => 'h5' ) ) ) );
        $this->assertContains( 'checkbox', $add( array( 'parameters' => array( 'use_link' => 'yes' ) ) ) );
        $this->assertContains( 'null', $add( array( 'parameters' => array( 'title' => null ) ) ) );
        $this->assertContains( 'a list of: news, sport, health', $add( array( 'definition' => 'list', 'parameters' => array( 'tags' => array( 'cars' ) ) ) ) );
        $this->assertContains( 'There is no node 61', $this->refused( $w, 'layout_block_add', array( 'layout_id' => $d['layout_id'], 'zone' => 'main', 'definition' => 'list', 'parameters' => array( 'parent_node' => 61 ) ), TronFixture::EDITOR ) );
        $mail = $this->apply( $w, 'layout_create', array( 'identifier' => 'welcome_mail', 'name' => 'Welcome', 'layout_type' => 'mail_1' ) );
        $this->assertContains( 'not offered for layouts of the group mail', $this->refused( $w, 'layout_block_add', array( 'layout_id' => $mail['layout_id'], 'zone' => 'body', 'definition' => 'list' ) ) );
        $this->apply( $w, 'layout_block_add', array( 'layout_id' => $mail['layout_id'], 'zone' => 'body', 'definition' => 'title' ) );
        $this->assertContains( 'Nothing to change', $this->refused( $w, 'layout_block_update', array( 'block_id' => $d['layout']['zones'][1]['blocks'][0]['id'], 'name' => 'Heading' ) ) );
        $this->assertContains( 'Nothing to change', $this->refused( $w, 'layout_block_move', array( 'block_id' => $d['layout']['zones'][1]['blocks'][0]['id'], 'position' => 1 ) ) );

        $rule = function ( array $t ) use ( $w ) { return $this->refused( $w, 'layout_rule_add', array( 'identifier' => 'fit_healthy', 'targets' => array( $t ) ) ); };
        $this->assertContains( "no target type 'url'", $rule( array( 'type' => 'url', 'value' => 'x' ) ) );
        $this->assertContains( "write 'Fit-Healthy'", $rule( array( 'type' => 'path', 'value' => '/Fit-Healthy' ) ) );
        $this->assertContains( 'node id', $rule( array( 'type' => 'subtree', 'value' => 'abc' ) ) );
        $this->assertContains( 'not a regular expression', $rule( array( 'type' => 'path_regex', 'value' => '([a-z' ) ) );
        $this->assertContains( 'Nothing to change: rule 9 is enabled already', $this->refused( $w, 'layout_rule_enable', array( 'rule_id' => 9 ) ) );
        $this->assertContains( 'There is no rule 77', $this->refused( $w, 'layout_rule_remove', array( 'rule_id' => 77 ) ) );
        $this->assertContains( "no published layout 'nope'", $this->refused( $w, 'layout_rule_update', array( 'rule_id' => 9, 'layout' => 'nope' ) ) );
    }

    public function testEveryWriteIsAPlannedChangeAndPlansAreBound(): void
    {
        $w = TronLayoutWorld::build();
        $direct = TronLayoutWorld::call( $w, self::D, 'layout_create', array( 'identifier' => 'x', 'name' => 'x', 'layout_type' => 'layout_1' ) );
        $this->assertTrue( $direct['error'] );
        $this->assertContains( 'runs only as a planned change', $direct['text'] );
        $this->assertSame( array(), $w['layouts']->log, 'nothing written by a direct call' );

        $d = $this->apply( $w, 'layout_draft_create', array( 'identifier' => 'fit_healthy' ) );
        $args = array( 'layout_id' => $d['layout_id'], 'zone' => 'main', 'definition' => 'html' );
        $p = TronLayoutWorld::call( $w, self::D, 'tron_plan', array( 'tool' => 'layout_block_add', 'arguments' => $args ) );
        $this->assertFalse( $p['error'], $p['text'] );
        // someone changes the draft in between
        $this->apply( $w, 'layout_block_update', array( 'block_id' => $d['layout']['zones'][1]['blocks'][0]['id'], 'name' => 'Changed' ) );
        $a = TronLayoutWorld::call( $w, self::D, 'tron_apply', array( 'plan_id' => $p['body']['plan_id'], 'tool' => 'layout_block_add', 'arguments' => $args ) );
        $this->assertTrue( $a['error'] );
        $this->assertContains( 'changed since the dry run', $a['text'] );
    }

    public function testPolicies(): void
    {
        $w = TronLayoutWorld::build();
        $args = array( 'identifier' => 'p1', 'name' => 'P1', 'layout_type' => 'layout_1' );
        $v = $this->refused( $w, 'layout_create', $args, TronFixture::VIEWER );
        $this->assertContains( 'explayouts/edit', $v );
        $this->refused( $w, 'layout_create', $args, TronFixture::USEONLY );
        $this->apply( $w, 'layout_create', $args, TronFixture::EDITOR );   // a Language limitation is fine
        $reg = $w['server']->registry();
        foreach ( tronLayoutEditTools::TOOLS as $t )
        {
            $tool = $reg->findTool( $t );
            $this->assertTrue( $tool !== null, "$t registered" );
            $this->assertTrue( $tool->write, "$t writes" );
            $this->assertSame( array( 'explayouts', 'edit' ), $tool->policy );
            $this->assertTrue( $tool->plan !== null, "$t has a dry run" );
            $this->assertContains( 'Unit ', $tool->description );
        }
        $this->assertTrue( $reg->findTool( 'layout_block_remove' )->destructive );
        $this->assertFalse( $reg->findTool( 'layout_block_add' )->destructive );
    }

    public function testAPipeHoldsReadUnitsOnly(): void
    {
        $w = TronLayoutWorld::build();
        $r = TronLayoutWorld::call( $w, self::D, 'tron_pipe', array( 'pipe' => 'layout.list shared=true | layout.draft_create' ) );
        $this->assertTrue( $r['error'] );
        $this->assertContains( 'layout.draft_create writes; a pipe holds read units only', $r['text'] );
        $this->assertSame( array(), $w['layouts']->log );
        $ok = TronLayoutWorld::call( $w, self::D, 'tron_pipe', array( 'pipe' => 'layout.list shared=true | layout.read' ) );
        $this->assertFalse( $ok['error'], $ok['text'] );
        $this->assertSame( 2, $ok['body']['count'] );
    }

    public function testTheCreationSkillsPlanAndTheCallerApplies(): void
    {
        $w = TronLayoutWorld::build();
        $pack = tronSkillPack::read( dirname( __DIR__, 2 ) . '/share/skills/layouts-and-blocks' );
        $plans = array( 'layout.new', 'layout.draft-start', 'layout.block-add', 'layout.zone-link', 'layout.publish', 'layout.rule-for-path', 'layout.rule-switch-on', 'layout.delete', 'layout.copy' );
        foreach ( $plans as $n )
        {
            $this->assertTrue( isset( $pack->skills[$n] ), "$n ships" );
            $this->assertSame( 'B', $pack->skills[$n]->wave() );
            $this->assertTrue( $pack->skills[$n]->planStep() !== null, "$n ends in its planning step" );
            $st = tronSkillCatalog::state( $pack->skills[$n], 'loaded', '', $w['server']->registry(), null, array() );
            $this->assertSame( 'unproven', $st['state'], "$n is not parked for writing: " . $st['reason'] );
        }
        $run = function ( string $n, array $params ) use ( $w, $pack ) {
            return ( new tronSkillRunner( $w['server'], TronFixture::session( self::D ) ) )->run( $pack->skills[$n], $params )['output'];
        };

        // the skill plans: nothing written, a plan id the caller applies with exactly the skill's arguments
        $o = $run( 'layout.new', array( 'identifier' => 'spring_sale', 'name' => 'Spring sale' ) );
        $this->assertSame( 'layout_create', $o['tool'] );
        $this->assertSame( array(), $w['layouts']->log, 'a skill never writes' );
        $this->assertTrue( is_string( $o['plan_id'] ) && strlen( $o['plan_id'] ) === 32 );
        $this->assertSame( 'layout_2', $o['arguments']['layout_type'] );
        $a = TronLayoutWorld::call( $w, self::D, 'tron_apply', array( 'plan_id' => $o['plan_id'], 'tool' => $o['tool'], 'arguments' => $o['arguments'] ) );
        $this->assertFalse( $a['error'], $a['text'] );
        $id = (int)$a['body']['result']['layout_id'];
        $this->assertTrue( $id > 0 );

        $o = $run( 'layout.block-add', array( 'layout_id' => $id, 'zone' => 'main', 'definition' => 'title', 'name' => 'Hero' ) );
        $this->assertSame( 1, count( $w['layouts']->log ) );
        $this->assertFalse( isset( $o['arguments']['view_type'] ), 'a parameter left out is an argument left out' );
        $a = TronLayoutWorld::call( $w, self::D, 'tron_apply', array( 'plan_id' => $o['plan_id'], 'tool' => $o['tool'], 'arguments' => $o['arguments'] ) );
        $this->assertFalse( $a['error'], $a['text'] );

        // the checks of the unit are the skill's: an unknown block type stops the run at its planning step
        try
        {
            $run( 'layout.block-add', array( 'layout_id' => $id, 'zone' => 'main', 'definition' => 'nope' ) );
            $this->fail( 'unknown block type planned' );
        }
        catch ( tronToolError $e )
        {
            $this->assertContains( 'Step plan (layout_block_add, dry run)', $e->getMessage() );
        }
        // and the policies: a viewer's run is refused like the unit
        try
        {
            ( new tronSkillRunner( $w['server'], TronFixture::session( TronFixture::VIEWER ) ) )->run( $pack->skills['layout.publish'], array( 'layout_id' => $id ) );
            $this->fail( 'viewer planned a publish' );
        }
        catch ( tronToolError $e )
        {
            $this->assertContains( 'Permission denied', $e->getMessage() );
        }

        // a write unit anywhere but the last step of a wave B skill is refused
        $bad = $pack->skills['layout.publish']->data;
        $bad['requires']['wave'] = 'A';
        $m = tronSkillManifest::fromArray( $bad, 'test' );
        $this->assertSame( 'parked', tronSkillCatalog::state( $m, 'loaded', '', $w['server']->registry(), null, array() )['state'] );
        try
        {
            ( new tronSkillRunner( $w['server'], TronFixture::session( self::D ) ) )->run( $m, array( 'layout_id' => $id ) );
            $this->fail( 'a wave A skill planned a write' );
        }
        catch ( tronToolError $e )
        {
            $this->assertContains( 'only the last step of a wave B skill may', $e->getMessage() );
        }
    }

    public function testDeleteCopyRenameAndShared(): void
    {
        $w = TronLayoutWorld::build();
        $L = $w['layouts'];

        // copy the published landing page to a new draft: zones, links and blocks, no rules
        $c = $this->apply( $w, 'layout_copy', array( 'identifier' => 'fit_healthy', 'new_identifier' => 'fit_winter', 'name' => 'Fit in winter' ) );
        $this->assertSame( array( 'copy', 'draft', 'fit_winter' ), array( $c['op'], $c['status'], $c['identifier'] ) );
        $this->assertSame( 'Fit in winter', $c['layout']['name'] );
        $this->assertFalse( $c['layout']['shared'] );
        $this->assertSame( array( 'layout_id' => 2, 'zone' => 'header' ), $c['layout']['zones'][0]['linked'], 'links are copied' );
        $this->assertSame( 2, count( $c['layout']['zones'][1]['blocks'] ) );
        $copyId = $c['layout_id'];
        $this->assertContains( "There is a layout 'fit_winter' already", $this->refused( $w, 'layout_copy', array( 'layout_id' => 27, 'new_identifier' => 'fit_winter', 'name' => 'x' ) ) );
        $this->assertContains( 'no published version to copy', $this->refused( $w, 'layout_copy', array( 'layout_id' => $copyId, 'new_identifier' => 'other', 'name' => 'x' ) ) );

        // rename the draft; the same name again is nothing to change
        $r = $this->apply( $w, 'layout_update', array( 'layout_id' => $copyId, 'name' => 'Winter' ) );
        $this->assertSame( array( 'name', 'Fit in winter', 'Winter' ), array( $r['changes'][0]['field'], $r['changes'][0]['from'], $r['changes'][0]['to'] ) );
        $this->assertContains( 'Nothing to change', $this->refused( $w, 'layout_update', array( 'layout_id' => $copyId, 'name' => 'Winter' ) ) );
        $this->assertContains( 'has no draft', $this->refused( $w, 'layout_update', array( 'layout_id' => 27, 'name' => 'x' ) ) );

        // shared: set on a draft; unsharing a layout others link to is refused
        $sh = $this->apply( $w, 'layout_shared_set', array( 'layout_id' => $copyId, 'shared' => true ) );
        $this->assertTrue( $sh['layout']['shared'] );
        $this->apply( $w, 'layout_draft_create', array( 'layout_id' => 2 ) );
        $e = $this->refused( $w, 'layout_shared_set', array( 'identifier' => 'header_footer', 'shared' => false ) );
        $this->assertContains( 'linked from 4 zone(s) of other layouts (fit_healthy/header, fit_healthy/footer, fit_winter/header, fit_winter/footer)', $e );
        $this->apply( $w, 'layout_draft_discard', array( 'identifier' => 'header_footer' ) );

        // delete: a rule points to fit_healthy -> refused, with_rules removes it in the same plan
        $e = $this->refused( $w, 'layout_delete', array( 'layout_id' => 27 ) );
        $this->assertContains( 'is given to pages by the rule(s) 9', $e );
        $before = $L->zones;
        $p = TronLayoutWorld::call( $w, self::D, 'tron_plan', array( 'tool' => 'layout_delete', 'arguments' => array( 'layout_id' => 27, 'with_rules' => true ) ) );
        $this->assertFalse( $p['error'], $p['text'] );
        $this->assertSame( array( 'rule:remove', 'layout:delete' ), array_map( function ( $c ) { return $c['kind'] . ':' . $c['op']; }, $p['body']['changes'] ) );
        $this->assertSame( array( 3, 2, 4 ), array( $p['body']['changes'][1]['zones'], $p['body']['changes'][1]['blocks'], $p['body']['changes'][1]['parameters'] ) );
        $this->assertSame( $before, $L->zones, 'the dry run changes nothing' );
        $d = $this->apply( $w, 'layout_delete', array( 'layout_id' => 27, 'with_rules' => true ) );
        $this->assertSame( array( 'delete', 'deleted' ), array( $d['op'], $d['status'] ) );
        $this->assertSame( null, $L->layoutByIdentifier( 'fit_healthy', tronLayoutEditSource::PUBLISHED ) );
        $this->assertSame( null, $L->rule( 9 ), 'the rule is removed' );
        foreach ( array( 30, 31, 32 ) as $z )
            $this->assertFalse( isset( $L->zones[$z] ), "zone $z goes" );
        $this->assertFalse( isset( $L->blocks[300] ) || isset( $L->blocks[301] ), 'its blocks go' );

        // the shared header_footer: rule 3 and the copy's linked zones; both refused, then both handled in one plan
        $e = $this->refused( $w, 'layout_delete', array( 'identifier' => 'header_footer', 'with_rules' => true ) );
        $this->assertContains( "The shared layout 'header_footer' is linked from 2 zone(s) of other layouts (fit_winter/header, fit_winter/footer)", $e );
        $d = $this->apply( $w, 'layout_delete', array( 'identifier' => 'header_footer', 'with_rules' => true, 'unlink_zones' => true ) );
        $this->assertSame( array( 'rule:remove', 'zone:unlink', 'zone:unlink', 'layout:delete' ), array_map( function ( $c ) { return $c['kind'] . ':' . $c['op']; }, $d['changes'] ) );
        foreach ( $L->zones( $copyId ) as $z )
            $this->assertSame( 0, (int)$z['linked_layout_id'], 'the copy\'s zones show their own blocks again' );

        // a layout with a draft goes with both rows; the fallback layout is refused
        $this->apply( $w, 'layout_draft_create', array( 'identifier' => 'prefooter' ) );
        $L->defaults = array( 'prefooter' => 'explayouts.ini [ResolverSettings] DefaultLayout' );
        $this->assertContains( 'the layout the resolver falls back to (explayouts.ini [ResolverSettings] DefaultLayout)', $this->refused( $w, 'layout_delete', array( 'identifier' => 'prefooter' ) ) );
        $L->defaults = array();
        $d = $this->apply( $w, 'layout_delete', array( 'identifier' => 'prefooter' ) );
        $this->assertSame( array( 'draft', 'published' ), array_column( array_slice( $d['changes'], 0 ), 'status' ) );
        $this->assertSame( null, $L->layoutByIdentifier( 'prefooter', tronLayoutEditSource::DRAFT ) );

        // policies: a viewer may plan none of them; called directly, refused
        $this->assertContains( 'Permission denied', $this->refused( $w, 'layout_delete', array( 'layout_id' => $copyId ), TronFixture::VIEWER ) );
        $direct = TronLayoutWorld::call( $w, self::D, 'layout_delete', array( 'layout_id' => $copyId ) );
        $this->assertContains( 'runs only as a planned change', $direct['text'] );
        $this->assertTrue( $L->layoutById( $copyId ) !== null );
    }

    public function testWithoutASourceTheWriteUnitsAreLeftOut(): void
    {
        $f = TronFixture::build();
        $u = $f['server']->registry()->unavailableTools();
        foreach ( tronLayoutEditTools::TOOLS as $t )
            $this->assertTrue( isset( $u[$t] ), "$t left out with the reason" );
        $this->assertContains( 'Exponential Layouts', $u['layout_block_add'] );
    }
}
