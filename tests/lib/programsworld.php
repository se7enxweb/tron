<?php
/**
 * The test world of the programs content (drafts), class (writes), user, richtext, seo and translation: array sources
 * standing in for the kernel, the fixture's users with roles for these programs, and canaries planted where a
 * leak would show (a password hash, other users' e-mail addresses, secrets in field values).
 *
 *   $w = TronProgramsWorld::build();             // array( server, db, audit, drafts, classes, users, lookup )
 *
 * Roles: admin all; editor content read/create/edit, create and edit limited to the subtree /1/2/43/; viewer
 * content/read; decider class/* and tron/users; limited content/read with limitations; useonly tron/use only.
 *
 * @copyright Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package tron
 */

final class TronProgramsWorld
{
    public static function access(): tronRoleAccessChecker
    {
        $read = array( 'tron/use', 'content/read' );
        return new tronRoleAccessChecker(
            array( 'admin' => array( '*/*' ),
                   'editor' => array_merge( $read, array( 'content/create:Subtree=/1/2/43/', 'content/edit:Subtree=/1/2/43/' ) ),
                   'viewer' => $read,
                   'decider' => array_merge( $read, array( 'class/*', 'tron/users' ) ),
                   'limited' => array( 'tron/use', 'content/read:Subtree=/1/2/43/', 'tron/users' ),
                   'useonly' => array( 'tron/use' ) ),
            array( TronFixture::ADMIN => array( 'admin' ), TronFixture::EDITOR => array( 'editor' ), TronFixture::VIEWER => array( 'viewer' ),
                   TronFixture::DECIDER => array( 'decider' ), TronFixture::LIMITED => array( 'limited' ), TronFixture::USEONLY => array( 'useonly' ),
                   TronFixture::DISABLED => array( 'admin' ) ),
            array( TronFixture::DISABLED ) );
    }

    public static function drafts(): tronContentDraftArraySource
    {
        $clock = function () { return TronFixture::NOW; };
        $attrs = array( 'title' => array( 'type' => 'ezstring', 'required' => true ), 'body' => array( 'type' => 'ezxmltext', 'required' => false ),
                        'count' => array( 'type' => 'ezinteger', 'required' => false ), 'show' => array( 'type' => 'ezboolean', 'required' => false ),
                        'when' => array( 'type' => 'ezdatetime', 'required' => false ), 'day' => array( 'type' => 'ezdate', 'required' => false ),
                        'link' => array( 'type' => 'ezurl', 'required' => false ), 'mail' => array( 'type' => 'ezemail', 'required' => false ),
                        'tags' => array( 'type' => 'ezkeyword', 'required' => false ),
                        'kind' => array( 'type' => 'ezselection', 'required' => false, 'options' => array( 'News', 'Blog', 'Event' ), 'multiple' => false ),
                        'related' => array( 'type' => 'ezobjectrelationlist', 'required' => false ), 'main' => array( 'type' => 'ezobjectrelation', 'required' => false ),
                        'image' => array( 'type' => 'ezimage', 'required' => false ) );
        $classes = array( 'article' => array( 'id' => 2, 'identifier' => 'article', 'name' => 'Article', 'attributes' => $attrs ),
                          'folder' => array( 'id' => 1, 'identifier' => 'folder', 'name' => 'Folder', 'attributes' => array( 'name' => array( 'type' => 'ezstring', 'required' => true ) ) ) );
        $version = function ( array $values, int $creator, string $status = 'published' ) use ( $attrs ) {
            $a = array();
            foreach ( $attrs as $k => $x )
                $a[$k] = $x + array( 'value' => $values[$k] ?? '', 'editable' => in_array( $x['type'], tronContentDraftSource::EDITABLE, true ) );
            return array( 'status' => $status, 'creator_id' => $creator, 'language' => 'eng-GB', 'name' => (string)( $values['title'] ?? '' ),
                          'modified' => TronFixture::NOW - 3600, 'attributes' => $a );
        };
        return new tronContentDraftArraySource( $classes,
            array( array( 'node_id' => 2, 'object_id' => 1, 'name' => 'Home', 'class' => 'folder' ),
                   array( 'node_id' => 43, 'object_id' => 41, 'name' => 'Media', 'class' => 'folder' ),
                   array( 'node_id' => 60, 'object_id' => 58, 'name' => 'News', 'class' => 'article' ) ),
            array( array( 'object_id' => 1, 'class' => 'folder', 'name' => 'Home', 'published' => true, 'current_version' => 1, 'language' => 'eng-GB', 'modified' => TronFixture::NOW - 86400, 'node_id' => 2, 'parent_node_ids' => array( 1 ),
                          'versions' => array( 1 => array( 'status' => 'published', 'creator_id' => 1, 'language' => 'eng-GB', 'name' => 'Home', 'modified' => TronFixture::NOW - 86400,
                                                            'attributes' => array( 'name' => array( 'type' => 'ezstring', 'value' => 'Home', 'editable' => true, 'required' => true ) ) ) ) ),
                   array( 'object_id' => 41, 'class' => 'folder', 'name' => 'Media', 'published' => true, 'current_version' => 1, 'language' => 'eng-GB', 'modified' => TronFixture::NOW - 86400, 'node_id' => 43, 'parent_node_ids' => array( 2 ),
                          'versions' => array( 1 => array( 'status' => 'published', 'creator_id' => 1, 'language' => 'eng-GB', 'name' => 'Media', 'modified' => TronFixture::NOW - 86400,
                                                            'attributes' => array( 'name' => array( 'type' => 'ezstring', 'value' => 'Media', 'editable' => true, 'required' => true ) ) ) ) ),
                   array( 'object_id' => 58, 'class' => 'article', 'name' => 'News', 'published' => true, 'current_version' => 2, 'language' => 'eng-GB', 'modified' => TronFixture::NOW - 3600, 'node_id' => 60, 'parent_node_ids' => array( 43 ),
                          'versions' => array( 1 => $version( array( 'title' => 'Old news' ), 1, 'archived' ),
                                               2 => $version( array( 'title' => 'News', 'count' => '3', 'mail' => 'canary.person@example.org' ), 1 ),
                                               3 => $version( array( 'title' => 'Someone else\'s draft' ), TronFixture::DECIDER, 'draft' ) ) ) ),
            array( 'read' => array( TronFixture::ADMIN => '*', TronFixture::EDITOR => array( 1, 41, 58 ), TronFixture::VIEWER => array( 1, 41, 58 ), TronFixture::DECIDER => '*', TronFixture::LIMITED => array( 41, 58 ) ),
                   'create' => array( TronFixture::ADMIN => '*', TronFixture::EDITOR => array( 43, 60 ) ),
                   'edit' => array( TronFixture::ADMIN => '*', TronFixture::EDITOR => array( 41, 58 ), TronFixture::DECIDER => '*' ),
                   'publish' => array( TronFixture::ADMIN => '*' ) ),
            array( 'eng-GB', 'ger-DE' ), array(), $clock );
    }

    public static function classes(): tronClassEditArraySource
    {
        $attr = function ( int $id, string $ident, string $type, int $placement, bool $required = false ) {
            return array( 'id' => $id, 'identifier' => $ident, 'name' => ucfirst( $ident ), 'datatype' => $type, 'required' => $required, 'searchable' => true,
                          'translatable' => true, 'information_collector' => false, 'category' => '', 'description' => '', 'placement' => $placement );
        };
        $article = array( 'id' => 2, 'identifier' => 'article', 'name' => 'Article', 'groups' => array( 'Content' ), 'is_container' => true, 'always_available' => false,
                          'object_name_pattern' => '<title>', 'url_alias_pattern' => '', 'modifier_id' => 1, 'modified' => TronFixture::NOW - 86400,
                          'attributes' => array( $attr( 11, 'title', 'ezstring', 1, true ), $attr( 12, 'intro', 'eztext', 2 ), $attr( 13, 'legacy_code', 'ezstring', 3 ) ) );
        $folder = array( 'id' => 1, 'identifier' => 'folder', 'name' => 'Folder', 'groups' => array( 'Content' ), 'is_container' => true, 'always_available' => true,
                         'object_name_pattern' => '<name>', 'url_alias_pattern' => '', 'modifier_id' => 1, 'modified' => TronFixture::NOW - 86400,
                         'attributes' => array( $attr( 1, 'name', 'ezstring', 1, true ) ) );
        $locked = $folder;
        $locked['modifier_id'] = TronFixture::ADMIN;
        $locked['modified'] = TronFixture::NOW - 60;
        $locked['name'] = 'Folder (being edited)';
        return new tronClassEditArraySource( array( 1 => array( 'defined' => $folder, 'draft' => $locked, 'objects' => 12 ),
                                                    2 => array( 'defined' => $article, 'draft' => null, 'objects' => 40 ) ),
                                             array( array( 'id' => 1, 'name' => 'Content' ), array( 'id' => 2, 'name' => 'Users' ) ),
                                             function () { return TronFixture::NOW; } );
    }

    public static function users(): tronUserArraySource
    {
        $c = TronFuzz::userCanaries();
        return new tronUserArraySource(
            array( array( 'id' => 4, 'node_id' => 5, 'parent_node_id' => 1, 'name' => 'Users', 'path' => '/1/5/' ),
                   array( 'id' => 12, 'node_id' => 13, 'parent_node_id' => 5, 'name' => 'Administrators', 'path' => '/1/5/13/' ),
                   array( 'id' => 11, 'node_id' => 12, 'parent_node_id' => 5, 'name' => 'Editors', 'path' => '/1/5/12/' ) ),
            array( array( 'id' => 14, 'node_id' => 15, 'parent_node_id' => 13, 'login' => 'admin', 'name' => 'Administrator', 'email' => sprintf( $c['email'], 14 ),
                          'enabled' => true, 'created' => TronFixture::NOW - 86400 * 400, 'last_visit' => TronFixture::NOW - 60, 'path' => '/1/5/13/15/',
                          'password_hash' => '$2y$10$CanaryPasswordHashValue0123456789abcdefghijklmnopqrs' ),
                   array( 'id' => 30, 'node_id' => 31, 'parent_node_id' => 12, 'login' => 'anna', 'name' => 'Anna Editor', 'email' => sprintf( $c['email'], 30 ),
                          'enabled' => true, 'created' => TronFixture::NOW - 86400, 'last_visit' => 0, 'path' => '/1/5/12/31/',
                          'password_hash' => '$2y$10$CanaryPasswordHashValue0123456789abcdefghijklmnopqrs' ),
                   array( 'id' => 32, 'node_id' => 33, 'parent_node_id' => 12, 'login' => 'bert', 'name' => 'Bert Former', 'email' => sprintf( $c['email'], 32 ),
                          'enabled' => false, 'created' => TronFixture::NOW - 86400, 'last_visit' => 0, 'path' => '/1/5/12/33/',
                          'password_hash' => '$2y$10$CanaryPasswordHashValue0123456789abcdefghijklmnopqrs' ) ),
            array( TronFixture::ADMIN => '*', TronFixture::DECIDER => '*', TronFixture::LIMITED => array( 12 ) ) );
    }

    public static function lookup(): tronLookupArraySource
    {
        $n = function ( int $node, string $path, string $name, string $class, array $langs, array $fields = array() ) {
            return array( 'node_id' => $node, 'object_id' => $node + 100, 'name' => $name, 'class' => $class, 'path' => $path,
                          'languages' => $langs, 'main_language' => $langs[0], 'fields' => $fields );
        };
        return new tronLookupArraySource( array(
            $n( 2, '/1/2/', 'Home', 'folder', array( 'eng-GB', 'ger-DE' ) ),
            $n( 43, '/1/2/43/', 'Media', 'folder', array( 'eng-GB' ), array( 'meta_title' => array( 'datatype' => 'ezstring', 'values' => array( 'eng-GB' => '' ) ) ) ),
            $n( 60, '/1/2/43/60/', 'News', 'article', array( 'eng-GB', 'ger-DE' ), array( 'meta_title' => array( 'datatype' => 'ezstring', 'values' => array( 'eng-GB' => 'News | Site', 'ger-DE' => ' ' ) ) ) ),
            $n( 61, '/1/2/43/61/', 'Event', 'article', array( 'eng-GB' ), array( 'metadata' => array( 'datatype' => 'xrowmetadata', 'values' => array( 'eng-GB' => '<MetaData><title></title><keywords>a</keywords></MetaData>' ) ) ) ),
            $n( 70, '/1/2/70/', 'Private', 'article', array( 'eng-GB' ), array( 'meta_title' => array( 'datatype' => 'ezstring', 'values' => array( 'eng-GB' => '' ) ) ) ),
        ), array( array( 'id' => 2, 'locale' => 'eng-GB', 'name' => 'English (United Kingdom)' ), array( 'id' => 4, 'locale' => 'ger-DE', 'name' => 'German' ) ),
           array( TronFixture::ADMIN => '*', TronFixture::EDITOR => '*', TronFixture::VIEWER => '*', TronFixture::DECIDER => '*', TronFixture::LIMITED => array( 43 ) ) );
    }

    public static function build(): array
    {
        $w = array( 'drafts' => self::drafts(), 'classes' => self::classes(), 'users' => self::users(), 'lookup' => self::lookup() );
        $f = TronFixture::build( array( 'access' => self::access(), 'services' => array(
            'content.drafts' => $w['drafts'], 'class.edit' => $w['classes'], 'user.source' => $w['users'], 'lookup.source' => $w['lookup'],
            'richtext.converter' => new tronRichTextArrayConverter() ) ) );
        return $f + $w;
    }

    public static function call( array $w, int $user, string $tool, array $args = array() ): array
    {
        $r = TronFixture::call( $w['server'], TronFixture::session( $user ), $tool, $args );
        $text = $r['result']['content'][0]['text'] ?? ( $r['error']['message'] ?? '' );
        $body = json_decode( (string)$text, true );
        return array( 'error' => !empty( $r['result']['isError'] ) || isset( $r['error'] ), 'text' => (string)$text, 'body' => $body );
    }

    /** tron_plan, then tron_apply of that plan; returns array( plan, apply ). */
    public static function planApply( array $w, int $user, string $tool, array $args ): array
    {
        $p = self::call( $w, $user, 'tron_plan', array( 'tool' => $tool, 'arguments' => $args ) );
        if ( $p['error'] )
            return array( $p, null );
        $a = self::call( $w, $user, 'tron_apply', array( 'plan_id' => $p['body']['plan_id'], 'tool' => $tool, 'arguments' => $args ) );
        // the apply answer carries the tool's answer as result
        if ( !$a['error'] && is_array( $a['body'] ) && array_key_exists( 'result', $a['body'] ) )
            $a['body'] = $a['body']['result'];
        return array( $p, $a );
    }
}
