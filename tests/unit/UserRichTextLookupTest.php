<?php
/**
 * The read programs user, richtext, seo and translation on array sources: answers, paging, masking (no password
 * hash or e-mail address ever leaves) and the permission rows (allowed, denied, limited).
 *
 * @copyright Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package tron
 */

require_once dirname( __DIR__ ) . '/lib/programsworld.php';

final class TronUserRichTextLookupTest extends TronTestCase
{
    public function testUserTools(): void
    {
        $w = TronProgramsWorld::build();
        $g = TronProgramsWorld::call( $w, TronFixture::DECIDER, 'user_group_list' );
        $this->assertFalse( $g['error'], $g['text'] );
        $this->assertSame( 'Users', $g['body']['parent']['name'] );
        $this->assertSame( array( 'Administrators', 'Editors' ), array_column( $g['body']['items'], 'name' ) );
        $this->assertSame( 2, $g['body']['items'][1]['users'] );

        $u = TronProgramsWorld::call( $w, TronFixture::DECIDER, 'user_list', array( 'group_node_id' => 12 ) );
        $this->assertSame( array( 'anna', 'bert' ), array_column( $u['body']['items'], 'login' ) );
        $this->assertSame( array( 'anna' ), array_column( TronProgramsWorld::call( $w, TronFixture::DECIDER, 'user_list', array( 'group_node_id' => 12, 'enabled' => true ) )['body']['items'], 'login' ) );
        $this->assertSame( 3, TronProgramsWorld::call( $w, TronFixture::DECIDER, 'user_list', array( 'group_node_id' => 5, 'subtree' => true ) )['body']['total'] );
        $one = TronProgramsWorld::call( $w, TronFixture::DECIDER, 'user_list', array( 'group_node_id' => 5, 'subtree' => true, 'limit' => 1, 'offset' => 1 ) );
        $this->assertSame( 1, count( $one['body']['items'] ) );

        $a = TronProgramsWorld::call( $w, TronFixture::DECIDER, 'user_get', array( 'login' => 'ANNA' ) );
        $this->assertSame( 30, $a['body']['id'] );
        $this->assertSame( array( array( 'id' => 11, 'name' => 'Editors' ) ), $a['body']['groups'] );
        $this->assertContains( 'Give id or login', TronProgramsWorld::call( $w, TronFixture::DECIDER, 'user_get', array() )['text'] );
        $this->assertContains( 'There is no user 999', TronProgramsWorld::call( $w, TronFixture::DECIDER, 'user_get', array( 'id' => 999 ) )['text'] );

        // nothing secret leaves: no hash, no address
        foreach ( array( $g, $u, $a ) as $r )
        {
            $this->assertNotContains( 'CanaryPasswordHash', $r['text'] );
            $this->assertNotContains( 'canary.user30@example.org', $r['text'] );
            $this->assertNotContains( 'password', strtolower( $r['text'] ) );
        }
        $this->assertSame( 'a***@e***.org', tronUserProgram::mask( 'anna@example.org' ) );
        $this->assertSame( '', tronUserProgram::mask( '' ) );
    }

    public function testUserPermissionRows(): void
    {
        $w = TronProgramsWorld::build();
        // denied: tron/users is its own grant; content/read alone is not enough
        foreach ( array( TronFixture::VIEWER, TronFixture::EDITOR, TronFixture::USEONLY ) as $u )
            $this->assertContains( 'Permission denied', TronProgramsWorld::call( $w, $u, 'user_list', array( 'group_node_id' => 12 ) )['text'] );
        // limited: tron/users, but content/read only under the Editors group: the top group answers like a missing one
        $this->assertContains( 'There is no user group at node 5', TronProgramsWorld::call( $w, TronFixture::LIMITED, 'user_group_list' )['text'] );
        $this->assertSame( 2, TronProgramsWorld::call( $w, TronFixture::LIMITED, 'user_list', array( 'group_node_id' => 12 ) )['body']['total'] );
        $this->assertContains( 'There is no user', TronProgramsWorld::call( $w, TronFixture::LIMITED, 'user_get', array( 'login' => 'admin' ) )['text'] );
        // allowed: the admin
        $this->assertFalse( TronProgramsWorld::call( $w, TronFixture::ADMIN, 'user_get', array( 'id' => 14 ) )['error'] );
    }

    public function testMarkdownAndTextToHtml(): void
    {
        $md = tronRichTextMarkup::toHtml( 'markdown', "# Title\n\nA *b* and **c** `x<y` [l](https://example.org/?a=1&b=2).\nnext  \nhard\n\n- one\n- two\n\n1. first\n\n> quoted\n\n```\ncode <b>\n```\n\n![alt](x.png) [bad](javascript:alert(1))" );
        $h = $md['html'];
        $this->assertContains( '<h1>Title</h1>', $h );
        $this->assertContains( '<em>b</em>', $h );
        $this->assertContains( '<strong>c</strong>', $h );
        $this->assertContains( '<code>x&lt;y</code>', $h );
        $this->assertContains( '<a href="https://example.org/?a=1&amp;b=2">l</a>', $h );
        $this->assertContains( 'next<br />hard', $h );
        $this->assertContains( '<ul><li>one</li><li>two</li></ul>', $h );
        $this->assertContains( '<ol><li>first</li></ol>', $h );
        $this->assertContains( '<blockquote><p>quoted</p></blockquote>', $h );
        $this->assertContains( '<pre>code &lt;b&gt;</pre>', $h );
        $this->assertNotContains( 'javascript:', $h );
        $this->assertContains( 'Images are not converted; the alternative text was kept', implode( "\n", $md['warnings'] ) );
        $this->assertSame( "<p>a &lt;b&gt;<br />c</p>\n<p>d</p>", tronRichTextMarkup::toHtml( 'text', "a <b>\nc\n\n\nd" )['html'] );
        $this->assertContains( 'HTML inside Markdown is kept as text', implode( "\n", tronRichTextMarkup::toHtml( 'markdown', 'a <script>x</script>' )['warnings'] ) );
    }

    public function testRichTextConvertTool(): void
    {
        $w = TronProgramsWorld::build();
        // tron/use is enough: the conversion reads and changes nothing
        $r = TronProgramsWorld::call( $w, TronFixture::USEONLY, 'richtext_convert', array( 'text' => "## Hi\n\nSee [docs](https://example.org/)." ) );
        $this->assertFalse( $r['error'], $r['text'] );
        $this->assertContains( '<header level="2">Hi</header>', $r['body']['xml'] );
        $this->assertSame( array( array( 'url' => 'https://example.org/', 'registered' => false ) ), $r['body']['links'] );
        $this->assertContains( 'This installation has no rich text datatype ezrichtext', TronProgramsWorld::call( $w, TronFixture::USEONLY, 'richtext_convert', array( 'text' => 'x', 'target' => 'ezrichtext' ) )['text'] );
        $this->assertContains( 'Permission denied', TronProgramsWorld::call( $w, TronFixture::NOROLE, 'richtext_convert', array( 'text' => 'x' ) )['text'] );
    }

    public function testSeoMissingMetaTitle(): void
    {
        $w = TronProgramsWorld::build();
        $r = TronProgramsWorld::call( $w, TronFixture::VIEWER, 'seo_missing_meta_title' );
        $this->assertFalse( $r['error'], $r['text'] );
        $this->assertSame( array( '43:meta_title:eng-GB', '60:meta_title:ger-DE', '61:metadata:eng-GB', '70:meta_title:eng-GB' ),
                           array_map( function ( $x ) { return $x['node_id'] . ':' . $x['field'] . ':' . $x['language']; }, $r['body']['items'] ) );
        $this->assertSame( array( 'article.meta_title', 'article.metadata', 'folder.meta_title' ), $r['body']['fields'] );
        $this->assertSame( null, $r['body']['next_offset'] );
        // paging with the cursor
        $p1 = TronProgramsWorld::call( $w, TronFixture::VIEWER, 'seo_missing_meta_title', array( 'limit' => 2 ) );
        $this->assertSame( 2, count( $p1['body']['items'] ) );
        $p2 = TronProgramsWorld::call( $w, TronFixture::VIEWER, 'seo_missing_meta_title', array( 'limit' => 2, 'offset' => $p1['body']['next_offset'] ) );
        $this->assertSame( array( 61, 70 ), array_column( $p2['body']['items'], 'node_id' ) );
        $this->assertSame( array( 60 ), array_column( TronProgramsWorld::call( $w, TronFixture::VIEWER, 'seo_missing_meta_title', array( 'language' => 'ger-DE' ) )['body']['items'], 'node_id' ) );
        $this->assertSame( array( 60, 61, 70 ), array_column( TronProgramsWorld::call( $w, TronFixture::VIEWER, 'seo_missing_meta_title', array( 'classes' => array( 'article' ) ) )['body']['items'], 'node_id' ) );
        // limited: only the subtree of 43; the content top answers like a missing node
        $this->assertContains( 'There is no node 2', TronProgramsWorld::call( $w, TronFixture::LIMITED, 'seo_missing_meta_title' )['text'] );
        $this->assertSame( array( 43, 60, 61 ), array_column( TronProgramsWorld::call( $w, TronFixture::LIMITED, 'seo_missing_meta_title', array( 'subtree_node_id' => 43 ) )['body']['items'], 'node_id' ) );
        // denied
        $this->assertContains( 'Permission denied', TronProgramsWorld::call( $w, TronFixture::USEONLY, 'seo_missing_meta_title' )['text'] );
    }

    public function testMetaTitleEmptiness(): void
    {
        $this->assertTrue( tronLookupEmpty::metaTitle( 'ezstring', '  ' ) );
        $this->assertFalse( tronLookupEmpty::metaTitle( 'ezstring', 'x' ) );
        $this->assertTrue( tronLookupEmpty::metaTitle( 'xrowmetadata', '<MetaData><title> </title></MetaData>' ) );
        $this->assertTrue( tronLookupEmpty::metaTitle( 'xrowmetadata', '<MetaData><keywords>a</keywords></MetaData>' ) );
        $this->assertFalse( tronLookupEmpty::metaTitle( 'xrowmetadata', '<MetaData><title>Home</title></MetaData>' ) );
        $this->assertTrue( tronLookupEmpty::metaTitle( 'ezxmltext', '<section><paragraph> </paragraph></section>' ) );
    }

    public function testTranslationTools(): void
    {
        $w = TronProgramsWorld::build();
        $l = TronProgramsWorld::call( $w, TronFixture::VIEWER, 'translation_languages' );
        $this->assertSame( 'eng-GB', $l['body']['default'] );
        $this->assertSame( array( 5, 2 ), array_column( $l['body']['languages'], 'objects' ) );
        $m = TronProgramsWorld::call( $w, TronFixture::VIEWER, 'translation_missing', array( 'language' => 'ger-DE' ) );
        $this->assertSame( array( 43, 61, 70 ), array_column( $m['body']['items'], 'node_id' ) );
        $this->assertSame( array( 'eng-GB' ), $m['body']['items'][0]['languages'] );
        $this->assertContains( 'There is no language fre-FR', TronProgramsWorld::call( $w, TronFixture::VIEWER, 'translation_missing', array( 'language' => 'fre-FR' ) )['text'] );
        $this->assertSame( array( 43, 61 ), array_column( TronProgramsWorld::call( $w, TronFixture::LIMITED, 'translation_missing', array( 'language' => 'ger-DE', 'subtree_node_id' => 43 ) )['body']['items'], 'node_id' ) );
        $this->assertContains( 'Permission denied', TronProgramsWorld::call( $w, TronFixture::USEONLY, 'translation_languages' )['text'] );
    }

    public function testProgramsLeaveTheirToolsOutWithoutASource(): void
    {
        $f = TronFixture::build();
        $status = TronFixture::call( $f['server'], TronFixture::session( TronFixture::ADMIN ), 'tron_status' );
        $text = $status['result']['content'][0]['text'];
        foreach ( array( 'content_draft_create', 'class_create', 'user_list', 'richtext_convert', 'seo_missing_meta_title', 'translation_missing' ) as $t )
            $this->assertContains( $t, $text, "$t is listed as not registered" );
    }
}
