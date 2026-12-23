<?php
/**
 * @copyright Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package tron
 */

/**
 * The draft tools of the program "content": content_draft_create, content_draft_update, content_version_publish,
 * content_draft_discard (writes, each with a computed dry run) and content_draft_list.
 *
 * Gates are the kernel's: content/create for a new object (the class, section, subtree and language limitations of
 * the parent's object check), content/edit for a new version and for changing or publishing a draft (and
 * content/publish where the object is held for review), and a draft belongs to the user who made it: nobody else
 * changes, publishes or discards it. Publishing runs the kernel's content/publish operation, so workflows and
 * triggers run as they do for the editor.
 */
final class tronContentDraftTools
{
    const CREATE = array( 'content', 'create' );
    const EDIT = array( 'content', 'edit' );
    const READ = array( 'content', 'read' );
    /** The classes the policy simulator tries under a node when the target names none. */
    const PROBE_CLASSES = array( 'folder', 'article', 'page', 'blog_post' );

    public static function register( tronRegistry $registry, tronEnvironment $env ): void
    {
        $source = $env->has( 'content.drafts' ) ? $env->get( 'content.drafts' ) : null;
        if ( $source === null && class_exists( 'eZContentObjectTreeNode' ) && class_exists( 'eZOperationHandler' ) )
            $source = new tronContentDraftKernelSource();
        $tools = array( 'content_draft_create', 'content_version_create', 'content_draft_update', 'content_version_publish', 'content_draft_discard', 'content_draft_list' );
        if ( !$source instanceof tronContentDraftSource || !$source->available() )
        {
            foreach ( $tools as $t )
                $registry->unavailable( $t, $source instanceof tronContentDraftSource ? $source->reason() : 'needs the Exponential kernel or a draft source' );
            return;
        }
        $converter = tronRichTextProgram::converter( $env );
        if ( $converter && !$converter->available() )
            $converter = null;
        $xml = $converter ? function ( string $format, string $text, bool $store ) use ( $converter ) {
            return tronRichTextProgram::convert( $converter, $format, $text, 'ezxmltext', $store )['xml'];
        } : null;

        $int = array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 2147483647 );
        $language = array( 'type' => 'string', 'pattern' => '^[a-z]{2,3}-[A-Z]{2,3}$', 'description' => 'A locale such as eng-GB; default: the object\'s main language, for a new object the installation\'s default.' );
        $fields = array( 'type' => 'object', 'maxProperties' => 100, 'description' => 'identifier => value. Text and numbers as they are; ezboolean true/false; ezdate/ezdatetime a timestamp or ISO 8601; ezurl "https://..." or {"url","text"}; ezemail an address; ezkeyword a list; ezselection option names; ezobjectrelation an object id, ezobjectrelationlist a list of ids; ezxmltext plain text or {"format": "text|markdown|html|xml", "text": "..."}.' );
        $version = array( 'type' => 'object', 'required' => array( 'object_id', 'version', 'status', 'language', 'class' ), 'properties' => array(
            'object_id' => array( 'type' => 'integer' ), 'version' => array( 'type' => 'integer' ), 'status' => array( 'type' => 'string' ),
            'language' => array( 'type' => 'string' ), 'name' => array( 'type' => 'string' ), 'class' => array( 'type' => 'string' ),
            'published' => array( 'type' => 'boolean' ), 'modified' => array( 'type' => array( 'string', 'null' ) ),
            'parent_node_ids' => array( 'type' => 'array', 'items' => array( 'type' => 'integer' ) ),
            'fields' => array( 'type' => 'object' ),
        ) );
        $planOut = array( 'type' => 'object', 'required' => array( 'draft' ), 'properties' => array(
            'draft' => $version, 'changed' => array( 'type' => 'array', 'items' => array( 'type' => 'string' ) ) ) );

        $registry->tool( tronTool::define( array(
            'name' => 'content_draft_create', 'title' => 'Create a content draft',
            'description' => 'Makes a new object of a class under a parent node as a draft, in a language, with field values set. Nothing is published: content_draft_update changes the draft, content_version_publish publishes it, content_draft_discard drops it. To change an existing object, use content_version_create. Dry run first with tron_plan to see the fields and values, then tron_apply.',
            'inputSchema' => array( 'type' => 'object', 'additionalProperties' => false, 'required' => array( 'parent_node_id', 'class' ), 'properties' => array(
                'parent_node_id' => $int + array( 'description' => 'The node the new object goes under.' ),
                'class' => array( 'type' => 'string', 'pattern' => '^[a-z0-9_]{1,100}$', 'description' => 'The class identifier.' ),
                'language' => $language, 'fields' => $fields,
            ) ),
            'policy' => self::CREATE, 'limitedOk' => true, 'write' => true, 'idempotent' => false, 'destructive' => false,
            'outputSchema' => $planOut,
            'handler' => function ( array $a, tronCallContext $ctx ) use ( $source, $xml ) {
                $p = self::planCreate( $source, $a, $ctx, $xml );
                $uid = $ctx->principal->userId;
                $v = $p['object_id'] ? $source->createVersion( $p['object_id'], $p['language'], $uid )
                                     : $source->createObject( $p['parent_node_id'], $p['class'], $p['language'], $uid );
                if ( $p['values'] )
                    $v = $source->setValues( (int)$v['object_id'], (int)$v['version'], self::stored( $p['values'], $xml ), $uid );
                return array( 'draft' => self::shape( $v ), 'changed' => array_keys( $p['values'] ) );
            },
            'plan' => function ( array $a, tronCallContext $ctx ) use ( $source, $xml ) {
                return self::public( self::planCreate( $source, $a, $ctx, $xml ) );
            },
            // target: a node id, or "<node id>/<class identifier>" for one class
            'targetCheck' => function ( string $target, tronPrincipal $p, tronEnvironment $env ) use ( $source ) {
                if ( !preg_match( '#^(\d{1,10})(?:/([a-z0-9_]{1,100}))?$#', $target, $m ) || !$source->node( (int)$m[1] ) || !$source->canReadNode( (int)$m[1], $p->userId ) )
                    return array( 'allowed' => false, 'reason' => "there is no node $target" );
                $classes = isset( $m[2] ) ? array( $m[2] ) : self::PROBE_CLASSES;
                foreach ( $classes as $c )
                    foreach ( $source->languages() as $l )
                        if ( $source->classInfo( $c ) && $source->canCreate( (int)$m[1], $c, $l, $p->userId ) )
                            return array( 'allowed' => true, 'reason' => "the object check of node {$m[1]} allows creating $c ($l) under it" );
                return array( 'allowed' => false, 'reason' => "the object check of node {$m[1]} refuses content/create of " . implode( ', ', $classes ) . ' for this user (class, section, subtree or language limitations)' );
            },
        ) ) );

        $registry->tool( tronTool::define( array(
            'name' => 'content_version_create', 'title' => 'Create a draft of an existing object',
            'description' => 'Makes a new draft version of an existing object in a language (a new translation too), copied from its current version, with field values set. Nothing is published: content_draft_update changes the draft, content_version_publish publishes it, content_draft_discard drops it. Dry run first with tron_plan, then tron_apply.',
            'inputSchema' => array( 'type' => 'object', 'additionalProperties' => false, 'required' => array( 'object_id' ), 'properties' => array(
                'object_id' => $int, 'language' => $language, 'fields' => $fields,
            ) ),
            'policy' => self::EDIT, 'limitedOk' => true, 'write' => true, 'idempotent' => false, 'destructive' => false,
            'outputSchema' => $planOut,
            'handler' => function ( array $a, tronCallContext $ctx ) use ( $source, $xml ) {
                $p = self::planCreate( $source, $a, $ctx, $xml );
                $uid = $ctx->principal->userId;
                $v = $p['object_id'] ? $source->createVersion( $p['object_id'], $p['language'], $uid )
                                     : $source->createObject( $p['parent_node_id'], $p['class'], $p['language'], $uid );
                if ( $p['values'] )
                    $v = $source->setValues( (int)$v['object_id'], (int)$v['version'], self::stored( $p['values'], $xml ), $uid );
                return array( 'draft' => self::shape( $v ), 'changed' => array_keys( $p['values'] ) );
            },
            'plan' => function ( array $a, tronCallContext $ctx ) use ( $source, $xml ) {
                return self::public( self::planCreate( $source, $a, $ctx, $xml ) );
            },
            'targetCheck' => self::objectTarget( $source, 'edit' ),
        ) ) );

        $registry->tool( tronTool::define( array(
            'name' => 'content_draft_update', 'title' => 'Update a content draft',
            'description' => 'Sets field values on one of your drafts (object_id and version from content_draft_create or content_draft_list). The draft stays a draft. Dry run first with tron_plan to see each field from/to, then tron_apply.',
            'inputSchema' => array( 'type' => 'object', 'additionalProperties' => false, 'required' => array( 'object_id', 'version', 'fields' ), 'properties' => array(
                'object_id' => $int, 'version' => $int, 'fields' => $fields + array( 'minProperties' => 1 ),
            ) ),
            'policy' => self::EDIT, 'limitedOk' => true, 'write' => true, 'idempotent' => true, 'destructive' => false,
            'outputSchema' => $planOut,
            'handler' => function ( array $a, tronCallContext $ctx ) use ( $source, $xml ) {
                $p = self::planUpdate( $source, $a, $ctx, $xml );
                $v = $source->setValues( (int)$a['object_id'], (int)$a['version'], self::stored( $p['values'], $xml ), $ctx->principal->userId );
                return array( 'draft' => self::shape( $v ), 'changed' => array_keys( $p['values'] ) );
            },
            'plan' => function ( array $a, tronCallContext $ctx ) use ( $source, $xml ) {
                return self::public( self::planUpdate( $source, $a, $ctx, $xml ) );
            },
            'targetCheck' => self::objectTarget( $source, 'edit' ),
        ) ) );

        $registry->tool( tronTool::define( array(
            'name' => 'content_version_publish', 'title' => 'Publish a content draft',
            'description' => 'Publishes one of your drafts through the installation\'s publish operation: workflows and triggers run as for an editor, so a workflow may hold the version (status deferred) instead of publishing it at once. Dry run first with tron_plan, then tron_apply.',
            'inputSchema' => array( 'type' => 'object', 'additionalProperties' => false, 'required' => array( 'object_id', 'version' ), 'properties' => array(
                'object_id' => $int, 'version' => $int,
            ) ),
            'policy' => self::EDIT, 'limitedOk' => true, 'write' => true, 'idempotent' => false, 'destructive' => false,
            'outputSchema' => array( 'type' => 'object', 'required' => array( 'object_id', 'version', 'status' ), 'properties' => array(
                'object_id' => array( 'type' => 'integer' ), 'version' => array( 'type' => 'integer' ), 'status' => array( 'type' => 'string', 'enum' => array( 'published', 'deferred' ) ),
                'node_id' => array( 'type' => array( 'integer', 'null' ) ), 'message' => array( 'type' => 'string' ) ) ),
            'handler' => function ( array $a, tronCallContext $ctx ) use ( $source ) {
                self::planPublish( $source, $a, $ctx );
                $r = $source->publish( (int)$a['object_id'], (int)$a['version'], $ctx->principal->userId );
                return array( 'object_id' => (int)$a['object_id'], 'version' => (int)$a['version'], 'status' => (string)$r['status'],
                              'node_id' => isset( $r['node_id'] ) ? (int)$r['node_id'] : null, 'message' => (string)( $r['message'] ?? '' ) );
            },
            'plan' => function ( array $a, tronCallContext $ctx ) use ( $source ) {
                return self::planPublish( $source, $a, $ctx );
            },
            'targetCheck' => self::objectTarget( $source, 'edit' ),
        ) ) );

        $registry->tool( tronTool::define( array(
            'name' => 'content_draft_discard', 'title' => 'Discard a content draft',
            'description' => 'Removes one of your drafts. An object that was never published goes with its draft. Published versions are never touched. Dry run first with tron_plan, then tron_apply.',
            'inputSchema' => array( 'type' => 'object', 'additionalProperties' => false, 'required' => array( 'object_id', 'version' ), 'properties' => array(
                'object_id' => $int, 'version' => $int,
            ) ),
            'policy' => self::EDIT, 'limitedOk' => true, 'write' => true, 'idempotent' => false, 'destructive' => true,
            'outputSchema' => array( 'type' => 'object', 'required' => array( 'object_id', 'version', 'discarded', 'object_removed' ), 'properties' => array(
                'object_id' => array( 'type' => 'integer' ), 'version' => array( 'type' => 'integer' ),
                'discarded' => array( 'type' => 'boolean' ), 'object_removed' => array( 'type' => 'boolean' ) ) ),
            'handler' => function ( array $a, tronCallContext $ctx ) use ( $source ) {
                self::planDiscard( $source, $a, $ctx );
                $r = $source->discard( (int)$a['object_id'], (int)$a['version'], $ctx->principal->userId );
                return array( 'object_id' => (int)$a['object_id'], 'version' => (int)$a['version'], 'discarded' => true, 'object_removed' => (bool)$r['object_removed'] );
            },
            'plan' => function ( array $a, tronCallContext $ctx ) use ( $source ) {
                return self::planDiscard( $source, $a, $ctx );
            },
            'targetCheck' => self::objectTarget( $source, 'edit' ),
        ) ) );

        $registry->tool( tronTool::define( array(
            'name' => 'content_draft_list', 'title' => 'List your content drafts',
            'description' => 'Your drafts, newest first: object, version, name, class, language, whether the object is published. object_id keeps the drafts of one object. Use limit and offset to page.',
            'inputSchema' => array( 'type' => 'object', 'additionalProperties' => false, 'properties' => array(
                'object_id' => $int,
                'limit' => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 25 ),
                'offset' => array( 'type' => 'integer', 'minimum' => 0, 'maximum' => 100000, 'default' => 0 ),
            ) ),
            'policy' => self::READ, 'limitedOk' => true,
            'outputSchema' => array( 'type' => 'object', 'required' => array( 'total', 'offset', 'items' ), 'properties' => array(
                'total' => array( 'type' => 'integer' ), 'offset' => array( 'type' => 'integer' ),
                'items' => array( 'type' => 'array', 'items' => $version ) ) ),
            'handler' => function ( array $a, tronCallContext $ctx ) use ( $source ) {
                $all = $source->drafts( $ctx->principal->userId, isset( $a['object_id'] ) ? (int)$a['object_id'] : null );
                $items = array();
                foreach ( array_slice( $all, (int)$a['offset'], (int)$a['limit'] ) as $v )
                    $items[] = self::shape( $v, false );
                return array( 'total' => count( $all ), 'offset' => (int)$a['offset'], 'items' => $items );
            },
        ) ) );
    }

    private static function language( tronContentDraftSource $source, array $a, string $fallback ): string
    {
        $l = isset( $a['language'] ) ? (string)$a['language'] : $fallback;
        $langs = $source->languages();
        if ( !in_array( $l, $langs, true ) )
            throw new tronToolError( "The language $l is not one of this installation's", array( 'languages' => $langs ) );
        return $l;
    }

    /** The version a draft tool may act on: there, the caller's, still a draft. Refusals answer like the kernel. */
    private static function ownDraft( tronContentDraftSource $source, array $a, int $uid ): array
    {
        $v = $source->version( (int)$a['object_id'], (int)$a['version'] );
        if ( !$v || ( (int)$v['creator_id'] !== $uid && !$source->canReadObject( (int)$a['object_id'], $uid ) ) )
            throw new tronToolError( "There is no version {$a['version']} of object {$a['object_id']}" );
        if ( !in_array( $v['status'], array( 'draft', 'internal_draft' ), true ) )
            throw new tronToolError( "Version {$a['version']} of object {$a['object_id']} is not a draft (it is {$v['status']})" );
        if ( (int)$v['creator_id'] !== $uid )
            throw new tronToolError( "Version {$a['version']} of object {$a['object_id']} is another user's draft; only its creator may change, publish or discard it" );
        if ( !$source->canEdit( (int)$a['object_id'], (string)$v['language'], $uid ) )
            throw new tronToolError( "Permission denied: you may not edit object {$a['object_id']} in {$v['language']} (the kernel's object check refuses it)" );
        return $v;
    }

    /** Field values -> array( identifier => normalised ), and the change lines. */
    private static function values( tronContentDraftSource $source, array $attrs, array $fields, int $uid, ?callable $xml, string $class ): array
    {
        $values = array();
        $changes = array();
        $objectOk = function ( int $id ) use ( $source, $uid ) { return $source->object( $id ) !== null && $source->canReadObject( $id, $uid ); };
        foreach ( $fields as $identifier => $value )
        {
            $identifier = (string)$identifier;
            if ( !isset( $attrs[$identifier] ) )
                throw new tronToolError( "The class $class has no field '$identifier'", array( 'fields' => array_keys( $attrs ) ) );
            $attr = $attrs[$identifier];
            if ( !in_array( $attr['type'], tronContentDraftSource::EDITABLE, true ) )
                throw new tronToolError( "The field '$identifier' is of the type {$attr['type']}, which these tools do not set",
                                         array( 'types' => tronContentDraftSource::EDITABLE ) );
            $n = tronContentValues::normalise( $identifier, $attr, $value, $objectOk, $xml );
            $values[$identifier] = $n;
            $from = array_key_exists( 'value', $attr ) ? (string)$attr['value'] : '';
            if ( $n['value'] === $from )
                continue;
            $change = array( 'kind' => 'attribute', 'field' => $identifier, 'type' => $attr['type'], 'from' => $from, 'to' => $n['value'] );
            if ( $n['convert'] )
            {
                // Converted rich text: a link to an address the URL table does not hold yet gets its id only when it
                // is stored, and a database sequence gives a different one to every dry run. The plan (and the
                // check before the apply) shows the XML with link ids as "*", and the source it is converted from.
                $change['to'] = preg_replace( '/ url_id="\d+"/', ' url_id="*"', $n['value'] );
                $change['source'] = array( 'format' => $n['convert'][0], 'text' => $n['convert'][1] );
            }
            $changes[] = $change;
        }
        ksort( $values );
        return array( $values, $changes );
    }

    /** The values to store: rich text converted again, now registering its links. */
    private static function stored( array $values, ?callable $xml ): array
    {
        $out = array();
        foreach ( $values as $k => $n )
            $out[$k] = $n['convert'] && $xml ? (string)call_user_func( $xml, $n['convert'][0], $n['convert'][1], true ) : $n['value'];
        return $out;
    }

    private static function public( array $p ): array
    {
        return array( 'changes' => $p['changes'], 'state' => $p['state'], 'effects' => $p['effects'] );
    }

    private static function planCreate( tronContentDraftSource $source, array $a, tronCallContext $ctx, ?callable $xml ): array
    {
        $uid = $ctx->principal->userId;
        $fields = (array)( $a['fields'] ?? array() );
        if ( isset( $a['object_id'] ) )
        {
            $o = $source->object( (int)$a['object_id'] );
            if ( !$o || !$source->canReadObject( (int)$a['object_id'], $uid ) )
                throw new tronToolError( "There is no object {$a['object_id']}" );
            $lang = self::language( $source, $a, (string)$o['language'] );
            if ( !$source->canEdit( (int)$a['object_id'], $lang, $uid ) )
                throw new tronToolError( "Permission denied: you may not edit object {$a['object_id']} in $lang (the kernel's object check refuses it)" );
            $current = $source->version( (int)$a['object_id'], (int)$o['current_version'] );
            $attrs = $current ? $current['attributes'] : array();
            list( $values, $changes ) = self::values( $source, $attrs, $fields, $uid, $xml, (string)$o['class'] );
            array_unshift( $changes, array( 'kind' => 'version', 'target' => 'object ' . $o['object_id'], 'op' => 'create', 'status' => 'draft',
                                            'language' => $lang, 'from_version' => (int)$o['current_version'] ) );
            return array( 'object_id' => (int)$o['object_id'], 'parent_node_id' => 0, 'class' => (string)$o['class'], 'language' => $lang,
                          'values' => $values, 'changes' => $changes,
                          'state' => array( 'object_id' => (int)$o['object_id'], 'current_version' => (int)$o['current_version'], 'modified' => $o['modified'] ),
                          'effects' => array( 'a new draft version of object ' . $o['object_id'] . ' in ' . $lang . ', copied from version ' . $o['current_version'] . ', owned by you; nothing is published' ) );
        }
        if ( !isset( $a['parent_node_id'], $a['class'] ) )
            throw new tronToolError( 'Give parent_node_id and class for a new object, or object_id for a new version of one' );
        $parent = $source->node( (int)$a['parent_node_id'] );
        if ( !$parent || !$source->canReadNode( (int)$a['parent_node_id'], $uid ) )
            throw new tronToolError( "There is no node {$a['parent_node_id']}" );
        $class = $source->classInfo( (string)$a['class'] );
        if ( !$class )
            throw new tronToolError( "There is no content class '{$a['class']}'" );
        $lang = self::language( $source, $a, $source->languages()[0] ?? '' );
        if ( !$source->canCreate( (int)$a['parent_node_id'], (string)$a['class'], $lang, $uid ) )
            throw new tronToolError( "Permission denied: you may not create {$a['class']} in $lang under node {$a['parent_node_id']} (the kernel's content/create check refuses it)" );
        $attrs = array();
        foreach ( $class['attributes'] as $k => $x )
            $attrs[$k] = $x + array( 'value' => '' );
        list( $values, $changes ) = self::values( $source, $attrs, $fields, $uid, $xml, (string)$a['class'] );
        $missing = array();
        foreach ( $class['attributes'] as $k => $x )
            if ( !empty( $x['required'] ) && !isset( $values[$k] ) )
                $missing[] = $k;
        array_unshift( $changes, array( 'kind' => 'object', 'target' => 'node ' . $parent['node_id'], 'op' => 'create', 'class' => (string)$a['class'],
                                        'language' => $lang, 'status' => 'draft' ) );
        $effects = array( "a new $a[class] object under node {$parent['node_id']} ({$parent['name']}), version 1 a draft in $lang owned by you; nothing is published",
                          'the new object has no node until its draft is published (content_version_publish)' );
        if ( $missing )
            $effects[] = 'required fields still empty (publishing needs them): ' . implode( ', ', $missing );
        return array( 'object_id' => 0, 'parent_node_id' => (int)$parent['node_id'], 'class' => (string)$a['class'], 'language' => $lang,
                      'values' => $values, 'changes' => $changes,
                      'state' => array( 'parent_node_id' => (int)$parent['node_id'], 'parent_object_id' => (int)$parent['object_id'], 'class_id' => (int)$class['id'],
                                        'fields' => array_map( function ( $x ) { return $x['type']; }, $class['attributes'] ) ),
                      'effects' => $effects );
    }

    private static function planUpdate( tronContentDraftSource $source, array $a, tronCallContext $ctx, ?callable $xml ): array
    {
        $uid = $ctx->principal->userId;
        $v = self::ownDraft( $source, $a, $uid );
        if ( !(array)$a['fields'] )
            throw new tronToolError( 'Give at least one field in fields' );
        list( $values, $changes ) = self::values( $source, $v['attributes'], (array)$a['fields'], $uid, $xml, (string)$v['class'] );
        if ( !$changes )
            throw new tronToolError( 'Nothing to change: every given value equals the draft\'s' );
        $state = array( 'object_id' => (int)$v['object_id'], 'version' => (int)$v['version'], 'status' => $v['status'], 'modified' => $v['modified'], 'values' => array() );
        foreach ( $v['attributes'] as $k => $x )
            $state['values'][$k] = $x['value'];
        return array( 'values' => $values, 'changes' => $changes, 'state' => $state,
                      'effects' => array( 'the draft stays a draft; its name is computed again from the class name pattern' ) );
    }

    private static function planPublish( tronContentDraftSource $source, array $a, tronCallContext $ctx ): array
    {
        $uid = $ctx->principal->userId;
        $v = self::ownDraft( $source, $a, $uid );
        $why = $source->publishRefusal( (int)$a['object_id'], $uid );
        if ( $why !== null )
            throw new tronToolError( "Permission denied: $why" );
        $missing = array();
        foreach ( $v['attributes'] as $k => $x )
            if ( !empty( $x['required'] ) && ( $x['value'] === null || $x['value'] === '' ) )
                $missing[] = $k;
        if ( $missing )
            throw new tronToolError( 'Required fields are empty: ' . implode( ', ', $missing ) . '. Set them with content_draft_update first.' );
        $o = $source->object( (int)$a['object_id'] );
        return array(
            'changes' => array(
                array( 'kind' => 'version', 'target' => 'object ' . $a['object_id'], 'field' => 'status', 'version' => (int)$a['version'], 'from' => $v['status'], 'to' => 'published' ),
                array( 'kind' => 'object', 'target' => 'object ' . $a['object_id'], 'field' => 'current_version', 'from' => $o ? (int)$o['current_version'] : 0, 'to' => (int)$a['version'] ),
            ),
            'state' => array( 'object_id' => (int)$v['object_id'], 'version' => (int)$v['version'], 'status' => $v['status'], 'modified' => $v['modified'],
                              'current_version' => $o ? (int)$o['current_version'] : 0, 'values' => array_map( function ( $x ) { return $x['value']; }, $v['attributes'] ) ),
            'effects' => array(
                'the installation\'s content/publish operation runs: workflows and triggers may hold the version (deferred) instead of publishing it',
                $v['published'] ? 'the previous published version is archived' : 'the object gets its node(s) under ' . implode( ', ', array_map( 'strval', (array)$v['parent_node_ids'] ) ),
                'the object name and URL alias are computed again, view caches cleared and the search index updated',
            ) );
    }

    private static function planDiscard( tronContentDraftSource $source, array $a, tronCallContext $ctx ): array
    {
        $v = self::ownDraft( $source, $a, $ctx->principal->userId );
        $changes = array( array( 'kind' => 'version', 'target' => 'object ' . $a['object_id'], 'op' => 'delete', 'version' => (int)$a['version'], 'status' => $v['status'] ) );
        if ( !$v['published'] )
            $changes[] = array( 'kind' => 'object', 'target' => 'object ' . $a['object_id'], 'op' => 'delete', 'reason' => 'it was never published' );
        return array( 'changes' => $changes,
                      'state' => array( 'object_id' => (int)$v['object_id'], 'version' => (int)$v['version'], 'status' => $v['status'], 'modified' => $v['modified'] ),
                      'effects' => array( $v['published'] ? 'the published version stays as it is' : 'the object, which has no published version, is removed with the draft' ) );
    }

    private static function objectTarget( tronContentDraftSource $source, string $what ): callable
    {
        return function ( string $target, tronPrincipal $p, tronEnvironment $env ) use ( $source, $what ) {
            if ( !ctype_digit( $target ) || !( $o = $source->object( (int)$target ) ) || !$source->canReadObject( (int)$target, $p->userId ) )
                return array( 'allowed' => false, 'reason' => "there is no object $target" );
            if ( !$source->canEdit( (int)$target, (string)$o['language'], $p->userId ) )
                return array( 'allowed' => false, 'reason' => "the object check of object $target refuses $what for this user (its class, section, subtree, owner or language limitations)" );
            return array( 'allowed' => true, 'reason' => "the object check of object $target allows $what for this user" );
        };
    }

    /** A version for the answer: its fields only when $fields (rich text and long text cut for size). */
    public static function shape( array $v, bool $fields = true ): array
    {
        $out = array( 'object_id' => (int)$v['object_id'], 'version' => (int)$v['version'], 'status' => (string)$v['status'],
                      'language' => (string)$v['language'], 'name' => (string)( $v['name'] ?? '' ), 'class' => (string)$v['class'],
                      'published' => (bool)( $v['published'] ?? false ),
                      'modified' => !empty( $v['modified'] ) ? gmdate( 'Y-m-d\TH:i:s\Z', (int)$v['modified'] ) : null,
                      'parent_node_ids' => array_map( 'intval', array_values( (array)( $v['parent_node_ids'] ?? array() ) ) ) );
        if ( $fields )
        {
            $f = array();
            foreach ( (array)( $v['attributes'] ?? array() ) as $k => $x )
                if ( !empty( $x['editable'] ) )
                {
                    $s = $x['value'] === null ? null : (string)$x['value'];
                    $f[$k] = $s !== null && strlen( $s ) > 4000 ? ( function_exists( 'mb_strcut' ) ? mb_strcut( $s, 0, 4000, 'UTF-8' ) : substr( $s, 0, 4000 ) ) . ' [cut]' : $s;
                }
            $out['fields'] = (object)$f;
        }
        return $out;
    }
}
