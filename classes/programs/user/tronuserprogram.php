<?php
/**
 * @copyright Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package tron
 */

/**
 * The program "user": user_group_list, user_list and user_get, read-only views of the user tree.
 *
 * Gates: the tron function tron/users (reading accounts is its own grant, apart from reading content), then every
 * group and user is read as the calling user, so the kernel's content/read limitations (subtree, section, class)
 * decide which ones appear, as in the admin's user tree. Answers never hold password hashes, salts or login
 * addresses; e-mail addresses are masked here (a***@e***.org) and again by the redactor.
 *
 * The source is the environment service "user.source" (a tronUserSource), else the kernel's.
 */
final class tronUserProgram implements tronProgram
{
    const POLICY = array( 'tron', 'users' );

    public function register( tronRegistry $registry, tronEnvironment $env ): void
    {
        $source = $env->has( 'user.source' ) ? $env->get( 'user.source' ) : null;
        if ( $source === null && class_exists( 'eZUser' ) && class_exists( 'eZContentObjectTreeNode' ) )
            $source = new tronUserKernelSource( array_values( array_filter( array_map( 'strval', (array)$env->setting( 'UserSettings', 'GroupClasses', array( 'user_group' ) ) ), 'strlen' ) ) );
        if ( !$source instanceof tronUserSource || !$source->available() )
        {
            foreach ( array( 'user_group_list', 'user_list', 'user_get' ) as $t )
                $registry->unavailable( $t, $source instanceof tronUserSource ? $source->reason() : 'needs the Exponential kernel or a user source' );
            return;
        }
        $node = array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 2147483647 );
        $groupSchema = array( 'type' => 'object', 'required' => array( 'id', 'node_id', 'name' ), 'properties' => array(
            'id' => array( 'type' => 'integer' ), 'node_id' => array( 'type' => 'integer' ), 'parent_node_id' => array( 'type' => 'integer' ),
            'name' => array( 'type' => 'string' ), 'groups' => array( 'type' => 'integer' ), 'users' => array( 'type' => 'integer' ) ) );
        $userSchema = array( 'type' => 'object', 'required' => array( 'id', 'login', 'name', 'enabled' ), 'properties' => array(
            'id' => array( 'type' => 'integer' ), 'node_id' => array( 'type' => array( 'integer', 'null' ) ), 'login' => array( 'type' => 'string' ),
            'name' => array( 'type' => 'string' ), 'email' => array( 'type' => 'string' ), 'enabled' => array( 'type' => 'boolean' ),
            'groups' => array( 'type' => 'array', 'items' => array( 'type' => 'object' ) ),
            'created' => array( 'type' => array( 'string', 'null' ) ), 'last_visit' => array( 'type' => array( 'string', 'null' ) ) ) );

        $registry->tool( tronTool::define( array(
            'name' => 'user_group_list', 'title' => 'List user groups',
            'description' => 'The user groups under a group node (default: the top of the user tree): id, node id, name, how many subgroups and users each has. subtree lists every level. Only groups you may read appear.',
            'inputSchema' => array( 'type' => 'object', 'additionalProperties' => false, 'properties' => array(
                'parent_node_id' => $node + array( 'description' => 'A group node; default: the top of the user tree.' ),
                'subtree' => array( 'type' => 'boolean', 'default' => false ),
                'limit' => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 200, 'default' => 50 ),
                'offset' => array( 'type' => 'integer', 'minimum' => 0, 'maximum' => 100000, 'default' => 0 ),
            ) ),
            'policy' => self::POLICY,
            'outputSchema' => array( 'type' => 'object', 'required' => array( 'parent', 'total', 'offset', 'items' ), 'properties' => array(
                'parent' => $groupSchema, 'total' => array( 'type' => 'integer' ), 'offset' => array( 'type' => 'integer' ),
                'items' => array( 'type' => 'array', 'items' => $groupSchema ) ) ),
            'handler' => function ( array $a, tronCallContext $ctx ) use ( $source ) {
                $uid = $ctx->principal->userId;
                $parentId = (int)( $a['parent_node_id'] ?? $source->rootNodeId() );
                $parent = $source->group( $parentId, $uid );
                if ( !$parent )
                    throw new tronToolError( "There is no user group at node $parentId" );
                $r = $source->groups( $parentId, (bool)$a['subtree'], (int)$a['limit'], (int)$a['offset'], $uid );
                return array( 'parent' => self::group( $parent ), 'total' => (int)$r['total'], 'offset' => (int)$a['offset'],
                              'items' => array_map( array( __CLASS__, 'group' ), (array)$r['items'] ) );
            },
        ) ) );

        $registry->tool( tronTool::define( array(
            'name' => 'user_list', 'title' => 'List users of a group',
            'description' => 'The user accounts in a group (node id from user_group_list): id, login, name, masked e-mail, enabled, groups. subtree includes the subgroups; enabled filters. Use limit and offset to page. Only users you may read appear.',
            'inputSchema' => array( 'type' => 'object', 'additionalProperties' => false, 'required' => array( 'group_node_id' ), 'properties' => array(
                'group_node_id' => $node, 'subtree' => array( 'type' => 'boolean', 'default' => false ),
                'enabled' => array( 'type' => 'boolean', 'description' => 'Only enabled (true) or disabled (false) accounts.' ),
                'limit' => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 25 ),
                'offset' => array( 'type' => 'integer', 'minimum' => 0, 'maximum' => 100000, 'default' => 0 ),
            ) ),
            'policy' => self::POLICY,
            'outputSchema' => array( 'type' => 'object', 'required' => array( 'group', 'total', 'offset', 'items' ), 'properties' => array(
                'group' => $groupSchema, 'total' => array( 'type' => 'integer' ), 'offset' => array( 'type' => 'integer' ),
                'items' => array( 'type' => 'array', 'items' => $userSchema ) ) ),
            'handler' => function ( array $a, tronCallContext $ctx ) use ( $source ) {
                $uid = $ctx->principal->userId;
                $g = $source->group( (int)$a['group_node_id'], $uid );
                if ( !$g )
                    throw new tronToolError( "There is no user group at node {$a['group_node_id']}" );
                $r = $source->users( (int)$a['group_node_id'], (bool)$a['subtree'], isset( $a['enabled'] ) ? (bool)$a['enabled'] : null, (int)$a['limit'], (int)$a['offset'], $uid );
                return array( 'group' => self::group( $g ), 'total' => (int)$r['total'], 'offset' => (int)$a['offset'],
                              'items' => array_map( array( __CLASS__, 'user' ), (array)$r['items'] ) );
            },
        ) ) );

        $registry->tool( tronTool::define( array(
            'name' => 'user_get', 'title' => 'Get a user account',
            'description' => 'One user account by object id or login: id, login, name, masked e-mail, enabled, groups, created and last visit. Never a password or its hash.',
            'inputSchema' => array( 'type' => 'object', 'additionalProperties' => false, 'minProperties' => 1, 'maxProperties' => 1, 'properties' => array(
                'id' => $node, 'login' => array( 'type' => 'string', 'minLength' => 1, 'maxLength' => 150 ),
            ) ),
            'policy' => self::POLICY,
            'outputSchema' => $userSchema,
            'handler' => function ( array $a, tronCallContext $ctx ) use ( $source ) {
                if ( isset( $a['id'] ) === isset( $a['login'] ) )
                    throw new tronToolError( 'Give id or login (one of them)' );
                $u = $source->user( isset( $a['id'] ) ? (int)$a['id'] : null, isset( $a['login'] ) ? (string)$a['login'] : null, $ctx->principal->userId );
                if ( !$u )
                    throw new tronToolError( isset( $a['id'] ) ? "There is no user {$a['id']}" : 'There is no user with that login' );
                return self::user( $u );
            },
        ) ) );
    }

    public static function group( array $g ): array
    {
        return array( 'id' => (int)$g['id'], 'node_id' => (int)$g['node_id'], 'parent_node_id' => (int)( $g['parent_node_id'] ?? 0 ),
                      'name' => (string)$g['name'], 'groups' => (int)( $g['groups'] ?? 0 ), 'users' => (int)( $g['users'] ?? 0 ) );
    }

    public static function user( array $u ): array
    {
        $groups = array();
        foreach ( (array)( $u['groups'] ?? array() ) as $g )
            $groups[] = array( 'id' => (int)$g['id'], 'name' => (string)$g['name'] );
        return array( 'id' => (int)$u['id'], 'node_id' => isset( $u['node_id'] ) ? (int)$u['node_id'] : null, 'login' => (string)$u['login'],
                      'name' => (string)$u['name'], 'email' => self::mask( (string)( $u['email'] ?? '' ) ), 'enabled' => (bool)$u['enabled'],
                      'groups' => $groups, 'created' => !empty( $u['created'] ) ? gmdate( 'Y-m-d\TH:i:s\Z', (int)$u['created'] ) : null,
                      'last_visit' => !empty( $u['last_visit'] ) ? gmdate( 'Y-m-d\TH:i:s\Z', (int)$u['last_visit'] ) : null );
    }

    /** "anna@example.org" -> "a***@e***.org": enough to tell two addresses apart, not to write to one. */
    public static function mask( string $email ): string
    {
        $at = strrpos( $email, '@' );
        if ( $email === '' || $at === false )
            return $email === '' ? '' : '***';
        $local = substr( $email, 0, $at );
        $domain = substr( $email, $at + 1 );
        $dot = strrpos( $domain, '.' );
        $host = $dot === false ? $domain : substr( $domain, 0, $dot );
        $tld = $dot === false ? '' : substr( $domain, $dot );
        $first = function ( string $s ) { return $s === '' ? '' : ( function_exists( 'mb_substr' ) ? mb_substr( $s, 0, 1, 'UTF-8' ) : substr( $s, 0, 1 ) ); };
        return $first( $local ) . '***@' . $first( $host ) . '***' . $tld;
    }
}
