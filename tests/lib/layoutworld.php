<?php
/**
 * The test world of the layout write units: Exponential Layouts in arrays (tronLayoutEditArraySource, which is also
 * the read source of the layout units, so a test reads what it wrote), with layout types, block types, a shared
 * header and footer, a published landing page whose header and footer zones link to it, and two rules.
 *
 *   $w = TronLayoutWorld::build();     // array( server, db, audit, layouts )
 *
 * Roles: admin all; decider (the designer) explayouts read and edit, reads every node; editor explayouts edit with a
 * Language limitation, reads node 60 only; viewer explayouts read only; useonly tron/use only.
 *
 * @copyright Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package tron
 */

final class TronLayoutWorld
{
    public static function access(): tronRoleAccessChecker
    {
        $read = array( 'tron/use', 'explayouts/read' );
        return new tronRoleAccessChecker(
            array( 'admin' => array( '*/*' ),
                   'designer' => array_merge( $read, array( 'explayouts/edit' ) ),
                   'editor' => array_merge( $read, array( 'explayouts/edit:Language=eng-GB' ) ),
                   'viewer' => $read,
                   'useonly' => array( 'tron/use' ) ),
            array( TronFixture::ADMIN => array( 'admin' ), TronFixture::DECIDER => array( 'designer' ), TronFixture::EDITOR => array( 'editor' ),
                   TronFixture::VIEWER => array( 'viewer' ), TronFixture::USEONLY => array( 'useonly' ), TronFixture::DISABLED => array( 'admin' ) ),
            array( TronFixture::DISABLED ) );
    }

    public static function layouts(): tronLayoutEditArraySource
    {
        $types = array(
            'layout_1' => array( 'name' => 'One column', 'group' => 'site', 'zones' => array( 'main' ) ),
            'layout_2' => array( 'name' => 'Header, main, footer', 'group' => 'site', 'zones' => array( 'header', 'main', 'footer' ) ),
            'mail_1' => array( 'name' => 'Mail', 'group' => 'mail', 'zones' => array( 'body' ) ),
        );
        $p = function ( string $type, array $more = array() ) { return $more + array( 'type' => $type, 'name' => '', 'default' => null, 'min' => null, 'max' => null, 'options' => array() ); };
        $blockTypes = array(
            'title' => array( 'name' => 'Title', 'groups' => array( 'site', 'mail' ), 'view_types' => array( 'default', 'large' ), 'item_view_types' => array(), 'is_container' => false,
                              'parameters' => array( 'title' => $p( 'string' ), 'level' => $p( 'integer', array( 'min' => 1, 'max' => 6, 'default' => 2 ) ),
                                                     'tag' => $p( 'select', array( 'options' => array( '', 'h1', 'h2', 'p' ) ) ), 'use_link' => $p( 'checkbox' ),
                                                     'link:url' => $p( 'string' ) ) ),
            'list' => array( 'name' => 'List', 'groups' => array( 'site' ), 'view_types' => array( 'default', 'grid' ), 'item_view_types' => array( 'standard_with_intro', 'overlay' ),
                             'is_container' => false,
                             'parameters' => array( 'columns' => $p( 'integer', array( 'min' => 1, 'max' => 6 ) ), 'parent_node' => $p( 'browse' ),
                                                    'tags' => $p( 'multiselect', array( 'options' => array( 'news', 'sport', 'health' ) ) ) ) ),
            'html' => array( 'name' => 'HTML', 'groups' => array( 'site' ), 'view_types' => array( 'default' ), 'item_view_types' => array(), 'is_container' => false,
                             'parameters' => array( 'content' => $p( 'text' ) ) ),
        );
        $layouts = array(
            array( 'id' => 2, 'identifier' => 'header_footer', 'name' => 'Header / Footer', 'layout_type' => 'layout_2', 'shared' => true, 'status' => 2, 'modified' => TronFixture::NOW - 86400 ),
            array( 'id' => 7, 'identifier' => 'prefooter', 'name' => 'Prefooter', 'layout_type' => 'layout_1', 'shared' => true, 'status' => 2, 'modified' => TronFixture::NOW - 86400 ),
            array( 'id' => 27, 'identifier' => 'fit_healthy', 'name' => 'Fit & Healthy', 'layout_type' => 'layout_2', 'shared' => false, 'status' => 2, 'modified' => TronFixture::NOW - 3600 ),
        );
        $zones = array(
            array( 'id' => 20, 'layout_id' => 2, 'identifier' => 'header', 'position' => 0 ),
            array( 'id' => 21, 'layout_id' => 2, 'identifier' => 'main', 'position' => 1 ),
            array( 'id' => 22, 'layout_id' => 2, 'identifier' => 'footer', 'position' => 2 ),
            array( 'id' => 70, 'layout_id' => 7, 'identifier' => 'main', 'position' => 0 ),
            array( 'id' => 30, 'layout_id' => 27, 'identifier' => 'header', 'position' => 0, 'linked_layout_id' => 2, 'linked_zone' => 'header' ),
            array( 'id' => 31, 'layout_id' => 27, 'identifier' => 'main', 'position' => 1 ),
            array( 'id' => 32, 'layout_id' => 27, 'identifier' => 'footer', 'position' => 2, 'linked_layout_id' => 2, 'linked_zone' => 'footer' ),
        );
        $blocks = array(
            array( 'id' => 200, 'zone_id' => 20, 'layout_id' => 2, 'definition' => 'title', 'name' => 'Site name', 'position' => 0, 'parameters' => array( 'title' => 'Fit' ) ),
            array( 'id' => 220, 'zone_id' => 22, 'layout_id' => 2, 'definition' => 'html', 'name' => 'Footer', 'position' => 0, 'parameters' => array( 'content' => '<p>(c)</p>' ) ),
            array( 'id' => 700, 'zone_id' => 70, 'layout_id' => 7, 'definition' => 'html', 'name' => 'Newsletter', 'position' => 0 ),
            array( 'id' => 300, 'zone_id' => 31, 'layout_id' => 27, 'definition' => 'title', 'name' => 'Heading', 'position' => 0, 'parameters' => array( 'level' => '1', 'title' => 'Fit & Healthy' ) ),
            array( 'id' => 301, 'zone_id' => 31, 'layout_id' => 27, 'definition' => 'list', 'name' => 'Latest', 'view_type' => 'grid', 'item_view_type' => 'overlay', 'position' => 1,
                   'parameters' => array( 'columns' => '3', 'parent_node' => '60' ) ),
        );
        $rules = array(
            array( 'id' => 9, 'layout_id' => 27, 'priority' => 20, 'enabled' => true, 'targets' => array( array( 'type' => 'path', 'value' => 'Fit-Healthy' ) ) ),
            array( 'id' => 3, 'layout_id' => 2, 'priority' => 10, 'enabled' => false, 'targets' => array( array( 'type' => 'path_prefix', 'value' => 'Shop' ) ) ),
        );
        return new tronLayoutEditArraySource( $types, $blockTypes, $layouts, $zones, $blocks, $rules,
            array( TronFixture::ADMIN => '*', TronFixture::DECIDER => '*', TronFixture::EDITOR => array( 60 ) ),
            array( 60 => 'Fit-Healthy', 61 => 'Spring-Sale' ), function () { return TronFixture::NOW; } );
    }

    public static function build(): array
    {
        $layouts = self::layouts();
        $f = TronFixture::build( array( 'access' => self::access(), 'services' => array( 'layout.edit' => $layouts, 'units.layout' => $layouts ) ) );
        return $f + array( 'layouts' => $layouts );
    }

    public static function call( array $w, int $user, string $tool, array $args = array() ): array
    {
        return TronProgramsWorld::call( $w, $user, $tool, $args );
    }

    /** tron_plan, then tron_apply of that plan; returns array( plan, apply ). */
    public static function planApply( array $w, int $user, string $tool, array $args ): array
    {
        return TronProgramsWorld::planApply( $w, $user, $tool, $args );
    }
}
