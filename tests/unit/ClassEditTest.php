<?php
/**
 * The write tools of the program "class" on the array source: a new class with fields through to publishing, a draft
 * of a defined class, field add, update and remove, the editor's lock, the refusal of a direct call that would delete
 * object data, and the permission rows.
 *
 * @copyright Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package tron
 */

require_once dirname( __DIR__ ) . '/lib/programsworld.php';

final class TronClassEditTest extends TronTestCase
{
    public function testNewClassFromCreateToPublish(): void
    {
        $w = TronProgramsWorld::build();
        $args = array( 'identifier' => 'event', 'name' => 'Event', 'group' => 'Content', 'object_name_pattern' => '<title>',
                       'fields' => array( array( 'identifier' => 'title', 'name' => 'Title', 'datatype' => 'ezstring', 'required' => true ),
                                          array( 'identifier' => 'starts', 'name' => 'Starts', 'datatype' => 'ezdatetime' ) ) );
        $snap = tronRowDiff::hash( $w['classes']->classes );
        $p = TronProgramsWorld::call( $w, TronFixture::DECIDER, 'tron_plan', array( 'tool' => 'class_create', 'arguments' => $args ) );
        $this->assertFalse( $p['error'], $p['text'] );
        $this->assertSame( $snap, tronRowDiff::hash( $w['classes']->classes ), 'the dry run changes nothing' );
        list( , $a ) = TronProgramsWorld::planApply( $w, TronFixture::DECIDER, 'class_create', $args );
        $this->assertFalse( $a['error'], $a['text'] );
        $this->assertSame( 'draft', $a['body']['state'] );
        $this->assertSame( array( 'title', 'starts' ), array_column( $a['body']['class']['attributes'], 'identifier' ) );

        list( , $f ) = TronProgramsWorld::planApply( $w, TronFixture::DECIDER, 'class_field_add', array( 'class' => 'event', 'identifier' => 'summary', 'name' => 'Summary', 'datatype' => 'eztext', 'position' => 2 ) );
        $this->assertFalse( $f['error'], $f['text'] );
        $this->assertSame( array( 'title', 'summary', 'starts' ), array_column( $f['body']['class']['attributes'], 'identifier' ) );

        list( , $pub ) = TronProgramsWorld::planApply( $w, TronFixture::DECIDER, 'class_draft_publish', array( 'class' => 'event' ) );
        $this->assertFalse( $pub['error'], $pub['text'] );
        $this->assertSame( 'defined', $pub['body']['state'] );
        $this->assertSame( array( 'title', 'summary', 'starts' ), $pub['body']['added_fields'] );
        $this->assertTrue( $w['classes']->identifierTaken( 'event', 0 ) );

        $again = TronProgramsWorld::call( $w, TronFixture::DECIDER, 'tron_plan', array( 'tool' => 'class_create', 'arguments' => $args ) );
        $this->assertContains( "There is a class 'event' already", $again['text'] );
    }

    public function testFieldRemovalRunsOnlyAsAPlannedChange(): void
    {
        $w = TronProgramsWorld::build();
        list( , $d ) = TronProgramsWorld::planApply( $w, TronFixture::DECIDER, 'class_draft_create', array( 'class' => 'article' ) );
        $this->assertFalse( $d['error'], $d['text'] );

        $direct = TronProgramsWorld::call( $w, TronFixture::DECIDER, 'class_field_remove', array( 'class' => 'article', 'identifier' => 'legacy_code' ) );
        $this->assertTrue( $direct['error'] );
        $this->assertContains( 'runs only as a planned change', $direct['text'] );

        list( $plan, $rm ) = TronProgramsWorld::planApply( $w, TronFixture::DECIDER, 'class_field_remove', array( 'class' => 'article', 'identifier' => 'legacy_code' ) );
        $this->assertContains( 'deleted in all 40 objects', $plan['text'] );
        $this->assertFalse( $rm['error'], $rm['text'] );

        $direct = TronProgramsWorld::call( $w, TronFixture::DECIDER, 'class_draft_publish', array( 'class' => 'article' ) );
        $this->assertContains( 'runs only as a planned change', $direct['text'] );
        $this->assertSame( array(), $w['classes']->deleted, 'nothing deleted by the refused call' );

        list( $pp, $pub ) = TronProgramsWorld::planApply( $w, TronFixture::DECIDER, 'class_draft_publish', array( 'class' => 'article' ) );
        $this->assertContains( 'legacy_code is deleted in the 40 objects', $pp['text'] );
        $this->assertFalse( $pub['error'], $pub['text'] );
        $this->assertSame( array( 'legacy_code' ), $pub['body']['removed_fields'] );
        $this->assertSame( array( 'article.legacy_code' => 40 ), $w['classes']->deleted );
    }

    public function testFieldUpdateAndDiscard(): void
    {
        $w = TronProgramsWorld::build();
        TronProgramsWorld::planApply( $w, TronFixture::DECIDER, 'class_draft_create', array( 'class' => 'article' ) );
        list( $p, $u ) = TronProgramsWorld::planApply( $w, TronFixture::DECIDER, 'class_field_update', array( 'class' => 'article', 'identifier' => 'intro', 'required' => true, 'position' => 1, 'name' => 'Teaser' ) );
        $this->assertFalse( $u['error'], $u['text'] );
        $this->assertContains( 'must be given a value', $p['text'] );
        $this->assertSame( 'intro', $u['body']['class']['attributes'][0]['identifier'] );
        $this->assertTrue( $u['body']['class']['attributes'][0]['required'] );
        $this->assertContains( 'Nothing to change', TronProgramsWorld::call( $w, TronFixture::DECIDER, 'tron_plan', array( 'tool' => 'class_field_update',
            'arguments' => array( 'class' => 'article', 'identifier' => 'intro', 'name' => 'Teaser' ) ) )['text'] );
        list( , $x ) = TronProgramsWorld::planApply( $w, TronFixture::DECIDER, 'class_draft_discard', array( 'class' => 'article' ) );
        $this->assertSame( 'discarded', $x['body']['state'] );
        $this->assertSame( null, $w['classes']->classes[2]['draft'] );
        $this->assertSame( 'intro', $w['classes']->classes[2]['defined']['attributes'][1]['identifier'], 'the defined class stays as it was' );
    }

    public function testRefusals(): void
    {
        $w = TronProgramsWorld::build();
        $plan = function ( int $user, string $tool, array $args ) use ( $w ) {
            return TronProgramsWorld::call( $w, $user, 'tron_plan', array( 'tool' => $tool, 'arguments' => $args ) )['text'];
        };
        // the editor's lock: folder's draft was changed by the admin a minute ago
        $this->assertContains( 'being edited by another user', $plan( TronFixture::DECIDER, 'class_field_add', array( 'class' => 'folder', 'identifier' => 'x', 'name' => 'X', 'datatype' => 'ezstring' ) ) );
        $this->assertContains( 'has no draft', $plan( TronFixture::DECIDER, 'class_field_add', array( 'class' => 'article', 'identifier' => 'x', 'name' => 'X', 'datatype' => 'ezstring' ) ) );
        TronProgramsWorld::planApply( $w, TronFixture::DECIDER, 'class_draft_create', array( 'class' => 'article' ) );
        $this->assertContains( "There is no datatype 'ezmagic'", $plan( TronFixture::DECIDER, 'class_field_add', array( 'class' => 'article', 'identifier' => 'x', 'name' => 'X', 'datatype' => 'ezmagic' ) ) );
        $this->assertContains( "has a field 'title' already", $plan( TronFixture::DECIDER, 'class_field_add', array( 'class' => 'article', 'identifier' => 'title', 'name' => 'X', 'datatype' => 'ezstring' ) ) );
        $this->assertContains( "There is no class group 'Nope'", $plan( TronFixture::DECIDER, 'class_create', array( 'identifier' => 'n', 'name' => 'N', 'group' => 'Nope' ) ) );
        $this->assertContains( 'There is no content class', $plan( TronFixture::DECIDER, 'class_draft_create', array( 'class' => 'gone' ) ) );
        // denied: class/* is the class editor's policy; the editor and the viewer do not hold it
        foreach ( array( TronFixture::EDITOR, TronFixture::VIEWER, TronFixture::USEONLY ) as $u )
            $this->assertContains( 'Permission denied', TronProgramsWorld::call( $w, $u, 'class_draft_create', array( 'class' => 'article' ) )['text'] );
        // the admin holds the policy, but the decider's fresh draft of article is locked for everyone else
        $this->assertContains( 'being edited by another user', $plan( TronFixture::ADMIN, 'class_field_add', array( 'class' => 'article', 'identifier' => 'x', 'name' => 'X', 'datatype' => 'ezstring' ) ) );
        $this->assertFalse( TronProgramsWorld::call( $w, TronFixture::ADMIN, 'tron_plan', array( 'tool' => 'class_create', 'arguments' => array( 'identifier' => 'n', 'name' => 'N', 'group' => '1' ) ) )['error'] );
    }

    public function testAnnotations(): void
    {
        $w = TronProgramsWorld::build();
        $t = array();
        foreach ( $w['server']->registry()->tools() as $x )
            $t[$x->name] = $x;
        foreach ( array( 'class_create', 'class_draft_create', 'class_field_add', 'class_field_update', 'class_field_remove', 'class_draft_publish', 'class_draft_discard' ) as $n )
        {
            $this->assertTrue( $t[$n]->write && $t[$n]->hasDryRun(), "$n is a write with a dry run" );
            $this->assertFalse( $t[$n]->idempotent, "$n is not idempotent" );
        }
        foreach ( array( 'class_field_remove', 'class_draft_publish', 'class_draft_discard' ) as $n )
            $this->assertTrue( $t[$n]->destructive, "$n is destructive" );
        foreach ( array( 'class_create', 'class_draft_create', 'class_field_add', 'class_field_update' ) as $n )
            $this->assertFalse( $t[$n]->destructive, "$n is not destructive" );
    }
}
