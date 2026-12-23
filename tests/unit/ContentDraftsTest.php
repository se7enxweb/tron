<?php
/**
 * The draft tools of the program "content" on the array source: create, version, update, publish, discard and list,
 * each write through tron_plan and tron_apply; the value forms of every datatype; the permission rows (allowed,
 * denied, limited by the object check, another user's draft, held for review).
 *
 * @copyright Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package tron
 */

require_once dirname( __DIR__ ) . '/lib/programsworld.php';

final class TronContentDraftsTest extends TronTestCase
{
    public function testCreateUpdatePublishThroughPlans(): void
    {
        $w = TronProgramsWorld::build();
        $before = tronRowDiff::hash( $w['drafts']->objects );
        list( $plan, $apply ) = TronProgramsWorld::planApply( $w, TronFixture::EDITOR, 'content_draft_create', array(
            'parent_node_id' => 43, 'class' => 'article', 'fields' => array( 'title' => 'Launch', 'body' => array( 'format' => 'markdown', 'text' => "# Hello\n\nSome **bold** text." ) ) ) );
        $this->assertFalse( $plan['error'], 'plan: ' . $plan['text'] );
        $this->assertSame( 'object', $plan['body']['changes'][0]['kind'] );
        $this->assertFalse( $apply['error'], 'apply: ' . $apply['text'] );
        $d = $apply['body']['draft'];
        $this->assertSame( 'draft', $d['status'] );
        $this->assertSame( 1, $d['version'] );
        $this->assertSame( 'Launch', $d['fields']['title'] );
        $this->assertContains( '<header level="1">Hello</header>', $d['fields']['body'] );
        $this->assertContains( '<strong>bold</strong>', $d['fields']['body'] );
        $this->assertFalse( $d['published'] );
        $this->assertTrue( $before !== tronRowDiff::hash( $w['drafts']->objects ), 'the apply changed the content' );

        // a dry run changes nothing
        $snap = tronRowDiff::hash( $w['drafts']->objects );
        $p = TronProgramsWorld::call( $w, TronFixture::EDITOR, 'tron_plan', array( 'tool' => 'content_draft_update', 'arguments' => array(
            'object_id' => $d['object_id'], 'version' => 1, 'fields' => array( 'count' => 7, 'show' => true, 'tags' => array( 'a', 'b', 'a' ) ) ) ) );
        $this->assertFalse( $p['error'], $p['text'] );
        $this->assertSame( $snap, tronRowDiff::hash( $w['drafts']->objects ), 'the dry run changes nothing' );
        $this->assertSame( 3, count( $p['body']['changes'] ) );

        list( , $u ) = TronProgramsWorld::planApply( $w, TronFixture::EDITOR, 'content_draft_update', array(
            'object_id' => $d['object_id'], 'version' => 1, 'fields' => array( 'count' => 7, 'show' => true, 'tags' => array( 'a', 'b', 'a' ) ) ) );
        $this->assertFalse( $u['error'], $u['text'] );
        $this->assertSame( '7', $u['body']['draft']['fields']['count'] );
        $this->assertSame( 'a, b', $u['body']['draft']['fields']['tags'] );

        list( $pp, $pub ) = TronProgramsWorld::planApply( $w, TronFixture::EDITOR, 'content_version_publish', array( 'object_id' => $d['object_id'], 'version' => 1 ) );
        $this->assertFalse( $pp['error'], $pp['text'] );
        $this->assertFalse( $pub['error'], $pub['text'] );
        $this->assertSame( 'published', $pub['body']['status'] );
        $this->assertTrue( $pub['body']['node_id'] > 0 );
        $this->assertTrue( $w['drafts']->object( $d['object_id'] )['published'] );
    }

    public function testRequiredFieldsBlockPublishing(): void
    {
        $w = TronProgramsWorld::build();
        list( $plan, $a ) = TronProgramsWorld::planApply( $w, TronFixture::EDITOR, 'content_draft_create', array( 'parent_node_id' => 43, 'class' => 'article' ) );
        $this->assertContains( 'required fields still empty', $plan['text'] );
        $r = TronProgramsWorld::call( $w, TronFixture::EDITOR, 'tron_plan', array( 'tool' => 'content_version_publish', 'arguments' => array( 'object_id' => $a['body']['draft']['object_id'], 'version' => 1 ) ) );
        $this->assertTrue( $r['error'] );
        $this->assertContains( 'Required fields are empty: title', $r['text'] );
    }

    public function testNewVersionOfAPublishedObjectArchivesThePreviousOne(): void
    {
        $w = TronProgramsWorld::build();
        list( , $a ) = TronProgramsWorld::planApply( $w, TronFixture::EDITOR, 'content_version_create', array( 'object_id' => 58, 'fields' => array( 'title' => 'News, updated' ) ) );
        $this->assertFalse( $a['error'], $a['text'] );
        $v = $a['body']['draft']['version'];
        $this->assertSame( 4, $v );
        $this->assertSame( '3', $a['body']['draft']['fields']['count'], 'copied from the current version' );
        list( , $p ) = TronProgramsWorld::planApply( $w, TronFixture::EDITOR, 'content_version_publish', array( 'object_id' => 58, 'version' => $v ) );
        $this->assertFalse( $p['error'], $p['text'] );
        $this->assertSame( 'archived', $w['drafts']->version( 58, 2 )['status'] );
        $this->assertSame( $v, $w['drafts']->object( 58 )['current_version'] );
    }

    public function testDiscard(): void
    {
        $w = TronProgramsWorld::build();
        list( , $a ) = TronProgramsWorld::planApply( $w, TronFixture::EDITOR, 'content_draft_create', array( 'parent_node_id' => 43, 'class' => 'article', 'fields' => array( 'title' => 'x' ) ) );
        $id = $a['body']['draft']['object_id'];
        list( $plan, $d ) = TronProgramsWorld::planApply( $w, TronFixture::EDITOR, 'content_draft_discard', array( 'object_id' => $id, 'version' => 1 ) );
        $this->assertContains( 'never published', $plan['text'] );
        $this->assertTrue( $d['body']['object_removed'] );
        $this->assertSame( null, $w['drafts']->object( $id ) );
        list( , $v ) = TronProgramsWorld::planApply( $w, TronFixture::EDITOR, 'content_version_create', array( 'object_id' => 58 ) );
        list( , $d2 ) = TronProgramsWorld::planApply( $w, TronFixture::EDITOR, 'content_draft_discard', array( 'object_id' => 58, 'version' => $v['body']['draft']['version'] ) );
        $this->assertFalse( $d2['body']['object_removed'] );
        $this->assertSame( 2, $w['drafts']->object( 58 )['current_version'] );
    }

    public function testDraftListShowsOnlyOwnDrafts(): void
    {
        $w = TronProgramsWorld::build();
        TronProgramsWorld::planApply( $w, TronFixture::EDITOR, 'content_version_create', array( 'object_id' => 58 ) );
        $mine = TronProgramsWorld::call( $w, TronFixture::EDITOR, 'content_draft_list' );
        $this->assertSame( 1, $mine['body']['total'] );
        $theirs = TronProgramsWorld::call( $w, TronFixture::DECIDER, 'content_draft_list' );
        $this->assertSame( 1, $theirs['body']['total'] );
        $this->assertSame( 3, $theirs['body']['items'][0]['version'] );
        $this->assertFalse( isset( $theirs['body']['items'][0]['fields'] ), 'a list carries no field values' );
    }

    public function testValueForms(): void
    {
        $w = TronProgramsWorld::build();
        $plan = function ( array $fields ) use ( $w ) {
            return TronProgramsWorld::call( $w, TronFixture::ADMIN, 'tron_plan', array( 'tool' => 'content_draft_create', 'arguments' => array(
                'parent_node_id' => 43, 'class' => 'article', 'fields' => $fields ) ) );
        };
        $to = function ( array $r, string $field ) {
            foreach ( (array)( $r['body']['changes'] ?? array() ) as $c )
                if ( ( $c['field'] ?? null ) === $field )
                    return $c['to'];
            return null;
        };
        $r = $plan( array( 'day' => '2026-12-24', 'when' => 1795521600, 'link' => array( 'url' => 'https://example.org/a', 'text' => 'A' ),
                           'kind' => 'Blog', 'related' => array( 41, '58' ), 'main' => 41, 'mail' => 'someone@example.org', 'show' => false ) );
        $this->assertFalse( $r['error'], $r['text'] );
        $this->assertSame( '1795521600', $to( $r, 'when' ) );
        $this->assertSame( 'https://example.org/a|A', $to( $r, 'link' ) );
        $this->assertSame( 'Blog', $to( $r, 'kind' ) );
        $this->assertSame( '41-58', $to( $r, 'related' ) );
        $this->assertSame( '0', $to( $r, 'show' ) );
        $this->assertSame( 1, preg_match( '/^\d+$/', (string)$to( $r, 'day' ) ) );
        foreach ( array(
            array( array( 'kind' => 'Gossip' ), 'is a selection' ), array( array( 'kind' => array( 'News', 'Blog' ) ), 'takes one option' ),
            array( array( 'link' => 'javascript:alert(1)' ), 'address must be' ), array( array( 'mail' => 'not-an-address' ), 'e-mail address' ),
            array( array( 'day' => '2026-02-30' ), 'is a date' ), array( array( 'related' => array( 999 ) ), 'there is no object 999' ),
            array( array( 'title' => "two\nlines" ), 'text line' ), array( array( 'image' => '/tmp/x.png' ), 'which these tools do not set' ),
            array( array( 'nope' => 1 ), 'has no field' ), array( array( 'body' => array( 'format' => 'xml', 'text' => '<p>x</p>' ) ), 'section' ),
            array( array( 'count' => 'many' ), 'integer' ),
        ) as $case )
        {
            $r = $plan( $case[0] );
            $this->assertTrue( $r['error'], json_encode( $case[0] ) . ' is refused' );
            $this->assertContains( $case[1], $r['text'] );
        }
        // a related object the user may not read is refused like a missing one
        $r = TronProgramsWorld::call( $w, TronFixture::EDITOR, 'tron_plan', array( 'tool' => 'content_draft_create', 'arguments' => array(
            'parent_node_id' => 43, 'class' => 'article', 'fields' => array( 'main' => 500 ) ) ) );
        $this->assertContains( 'there is no object 500', $r['text'] );
    }

    public function testPermissionRows(): void
    {
        $w = TronProgramsWorld::build();
        $create = array( 'parent_node_id' => 43, 'class' => 'article', 'fields' => array( 'title' => 't' ) );
        // allowed: the editor's create is limited to the subtree of 43, and the object check allows it there
        $this->assertFalse( TronProgramsWorld::call( $w, TronFixture::EDITOR, 'tron_plan', array( 'tool' => 'content_draft_create', 'arguments' => $create ) )['error'] );
        // limited: the same editor under node 2 is refused by the object check
        $r = TronProgramsWorld::call( $w, TronFixture::EDITOR, 'tron_plan', array( 'tool' => 'content_draft_create', 'arguments' => array( 'parent_node_id' => 2 ) + $create ) );
        $this->assertContains( 'content/create check refuses', $r['text'] );
        // denied: the viewer holds no content/create, the useonly user not even content/read
        $this->assertContains( 'Permission denied', TronProgramsWorld::call( $w, TronFixture::VIEWER, 'content_draft_create', $create )['text'] );
        $this->assertContains( 'Permission denied', TronProgramsWorld::call( $w, TronFixture::USEONLY, 'content_draft_list' )['text'] );
        $this->assertContains( 'Permission denied', TronProgramsWorld::call( $w, TronFixture::VIEWER, 'content_version_create', array( 'object_id' => 58 ) )['text'] );
        // another user's draft
        $r = TronProgramsWorld::call( $w, TronFixture::EDITOR, 'tron_plan', array( 'tool' => 'content_version_publish', 'arguments' => array( 'object_id' => 58, 'version' => 3 ) ) );
        $this->assertContains( "another user's draft", $r['text'] );
        // limited: content/read with limitations is enough to list one's own drafts (none here)
        $r = TronProgramsWorld::call( $w, TronFixture::LIMITED, 'content_draft_list' );
        $this->assertFalse( $r['error'], $r['text'] );
        $this->assertSame( 0, $r['body']['total'] );
        // a published version is no draft
        $r = TronProgramsWorld::call( $w, TronFixture::ADMIN, 'tron_plan', array( 'tool' => 'content_draft_update', 'arguments' => array( 'object_id' => 58, 'version' => 2, 'fields' => array( 'title' => 'x' ) ) ) );
        $this->assertContains( 'is not a draft', $r['text'] );
    }

    public function testHeldObjectRefusesPublishingWithoutContentPublish(): void
    {
        $drafts = TronProgramsWorld::drafts();
        $held = new tronContentDraftArraySource( array( 'article' => $drafts->classInfo( 'article' ) ), array_values( $drafts->nodes ), array_values( $drafts->objects ),
            array( 'read' => array( TronFixture::EDITOR => '*', TronFixture::ADMIN => '*' ), 'edit' => array( TronFixture::EDITOR => '*', TronFixture::ADMIN => '*' ),
                   'publish' => array( TronFixture::ADMIN => '*' ) ), array( 'eng-GB' ), array( 58 ), function () { return TronFixture::NOW; } );
        $f = TronFixture::build( array( 'access' => TronProgramsWorld::access(), 'services' => array( 'content.drafts' => $held ) ) );
        $w = $f + array( 'drafts' => $held );
        list( , $v ) = TronProgramsWorld::planApply( $w, TronFixture::EDITOR, 'content_version_create', array( 'object_id' => 58 ) );
        $r = TronProgramsWorld::call( $w, TronFixture::EDITOR, 'tron_plan', array( 'tool' => 'content_version_publish', 'arguments' => array( 'object_id' => 58, 'version' => $v['body']['draft']['version'] ) ) );
        $this->assertContains( 'held for review', $r['text'] );
    }

    public function testDirectCallsWorkAndTheToolsAreAnnotated(): void
    {
        $w = TronProgramsWorld::build();
        $r = TronProgramsWorld::call( $w, TronFixture::EDITOR, 'content_draft_create', array( 'parent_node_id' => 43, 'class' => 'article', 'fields' => array( 'title' => 'direct' ) ) );
        $this->assertFalse( $r['error'], $r['text'] );
        $tools = array();
        foreach ( $w['server']->registry()->tools() as $t )
            $tools[$t->name] = $t;
        foreach ( array( 'content_draft_create', 'content_version_create', 'content_draft_update', 'content_version_publish', 'content_draft_discard' ) as $n )
        {
            $this->assertTrue( $tools[$n]->write, "$n writes" );
            $this->assertTrue( $tools[$n]->hasDryRun(), "$n has a dry run" );
        }
        $this->assertTrue( $tools['content_draft_discard']->destructive );
        $this->assertFalse( $tools['content_version_publish']->destructive );
        $this->assertFalse( $tools['content_draft_list']->write );
    }
}
