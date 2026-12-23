<?php
/**
 * @copyright Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package tron
 */

/**
 * The write tools of the program "class", with the class editor's semantics: class_create (a new class, as a draft),
 * class_draft_create (a draft of a defined class), class_field_add, class_field_update, class_field_remove (on the
 * draft), class_draft_publish (the draft becomes the class) and class_draft_discard. Policy class/* as for the class
 * editor. A draft another user changed within [ClassSettings] DraftTimeout is locked, as in the editor.
 *
 * Removing a field deletes the data of that field in every object of the class when the draft is published, so
 * class_field_remove, and class_draft_publish of a draft that removes fields, run only through tron_plan then
 * tron_apply: a direct call is refused.
 */
final class tronClassEditTools
{
    const POLICY = array( 'class', '*' );

    /** @var array plan markers: id => WeakReference of the call context whose plan was just computed */
    private static $planned = array();

    public static function register( tronRegistry $registry, tronEnvironment $env ): void
    {
        $tools = array( 'class_create', 'class_draft_create', 'class_field_add', 'class_field_update', 'class_field_remove', 'class_draft_publish', 'class_draft_discard' );
        $source = $env->has( 'class.edit' ) ? $env->get( 'class.edit' ) : null;
        if ( $source === null && class_exists( 'eZContentClass' ) && class_exists( 'eZContentClassAttribute' ) )
            $source = new tronClassEditKernelSource();
        if ( !$source instanceof tronClassEditSource || !$source->available() )
        {
            foreach ( $tools as $t )
                $registry->unavailable( $t, $source instanceof tronClassEditSource ? $source->reason() : 'needs the Exponential kernel or a class source' );
            return;
        }

        $ref = array( 'type' => 'string', 'pattern' => '^[A-Za-z0-9_]{1,100}$', 'description' => 'A class identifier (or id).' );
        $fieldIdent = array( 'type' => 'string', 'pattern' => '^[a-z][a-z0-9_]{0,49}$', 'description' => 'The field identifier: a-z, 0-9 and _.' );
        $language = array( 'type' => 'string', 'pattern' => '^[a-z]{2,3}-[A-Z]{2,3}$', 'description' => 'The language of the names; default: the installation\'s default.' );
        $fieldProps = array(
            'name' => array( 'type' => 'string', 'minLength' => 1, 'maxLength' => 255 ),
            'required' => array( 'type' => 'boolean' ), 'searchable' => array( 'type' => 'boolean' ),
            'translatable' => array( 'type' => 'boolean' ), 'information_collector' => array( 'type' => 'boolean' ),
            'category' => array( 'type' => 'string', 'pattern' => '^[a-z0-9_]{0,50}$', 'description' => 'The edit form category (content.ini [ClassAttributeSettings] CategoryList), empty for the default.' ),
            'description' => array( 'type' => 'string', 'maxLength' => 1000 ),
            'position' => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 1000, 'description' => '1 is first; default: last.' ),
        );
        $fieldDef = array( 'type' => 'object', 'additionalProperties' => false, 'required' => array( 'identifier', 'name', 'datatype' ),
                           'properties' => array( 'identifier' => $fieldIdent, 'datatype' => array( 'type' => 'string', 'pattern' => '^[a-z0-9_]{1,50}$' ) ) + $fieldProps );
        $classOut = array( 'type' => 'object', 'required' => array( 'id', 'identifier', 'name', 'attributes' ), 'properties' => array(
            'id' => array( 'type' => 'integer' ), 'identifier' => array( 'type' => 'string' ), 'name' => array( 'type' => 'string' ),
            'groups' => array( 'type' => 'array', 'items' => array( 'type' => 'string' ) ), 'is_container' => array( 'type' => 'boolean' ),
            'always_available' => array( 'type' => 'boolean' ), 'object_name_pattern' => array( 'type' => 'string' ), 'url_alias_pattern' => array( 'type' => 'string' ),
            'modified' => array( 'type' => array( 'string', 'null' ) ),
            'attributes' => array( 'type' => 'array', 'items' => array( 'type' => 'object', 'required' => array( 'identifier', 'datatype' ) ) ),
        ) );
        $out = array( 'type' => 'object', 'required' => array( 'class', 'state' ), 'properties' => array(
            'class' => $classOut, 'state' => array( 'type' => 'string', 'enum' => array( 'draft', 'defined', 'discarded' ) ),
            'objects' => array( 'type' => 'integer' ), 'removed_fields' => array( 'type' => 'array', 'items' => array( 'type' => 'string' ) ),
            'added_fields' => array( 'type' => 'array', 'items' => array( 'type' => 'string' ) ) ) );

        $define = function ( array $d ) use ( $registry, $source, $out ) {
            $plan = $d['plan'];
            $run = $d['run'];
            $planOnly = $d['planOnly'] ?? null;
            $registry->tool( tronTool::define( array(
                'name' => $d['name'], 'title' => $d['title'], 'description' => $d['description'], 'inputSchema' => $d['inputSchema'],
                'policy' => self::POLICY, 'write' => true, 'destructive' => $d['destructive'], 'idempotent' => false,
                'outputSchema' => $out,
                'plan' => function ( array $a, tronCallContext $ctx ) use ( $plan, $source ) {
                    $p = $plan( $source, $a, $ctx );
                    self::mark( $ctx, $a );
                    return array( 'changes' => $p['changes'], 'state' => $p['state'], 'effects' => $p['effects'] );
                },
                'handler' => function ( array $a, tronCallContext $ctx ) use ( $plan, $run, $source, $planOnly, $d ) {
                    $p = $plan( $source, $a, $ctx );
                    if ( ( $planOnly === true || ( is_callable( $planOnly ) && $planOnly( $p ) ) ) && !self::marked( $ctx, $a ) )
                        throw new tronToolError( "{$d['name']} deletes the data of fields in every object of the class, so it runs only as a planned change: make a dry run with tron_plan, read it, then tron_apply it." );
                    return $run( $source, $a, $ctx, $p );
                },
            ) ) );
        };

        $define( array(
            'name' => 'class_create', 'title' => 'Create a content class', 'destructive' => false,
            'description' => 'Makes a new content class as a draft, in a class group, with its fields (each identifier, name, datatype and flags; datatype settings start at the datatype\'s defaults). Nothing uses it until class_draft_publish makes it a defined class. Dry run first with tron_plan, then tron_apply.',
            'inputSchema' => array( 'type' => 'object', 'additionalProperties' => false, 'required' => array( 'identifier', 'name', 'group' ), 'properties' => array(
                'identifier' => array( 'type' => 'string', 'pattern' => '^[a-z][a-z0-9_]{0,49}$' ),
                'name' => array( 'type' => 'string', 'minLength' => 1, 'maxLength' => 255 ),
                'group' => array( 'type' => 'string', 'minLength' => 1, 'maxLength' => 255, 'description' => 'A class group, by name or id.' ),
                'language' => $language, 'description' => array( 'type' => 'string', 'maxLength' => 1000 ),
                'is_container' => array( 'type' => 'boolean', 'default' => false ), 'always_available' => array( 'type' => 'boolean', 'default' => false ),
                'object_name_pattern' => array( 'type' => 'string', 'maxLength' => 255, 'description' => 'e.g. <title>; default: the first field.' ),
                'url_alias_pattern' => array( 'type' => 'string', 'maxLength' => 255 ),
                'fields' => array( 'type' => 'array', 'maxItems' => 100, 'items' => $fieldDef ),
            ) ),
            'plan' => function ( tronClassEditSource $s, array $a, tronCallContext $ctx ) {
                if ( $s->find( (string)$a['identifier'] ) || $s->identifierTaken( (string)$a['identifier'], 0 ) )
                    throw new tronToolError( "There is a class '{$a['identifier']}' already" );
                $group = self::group( $s, (string)$a['group'] );
                $lang = self::language( $s, $a );
                $changes = array( array( 'kind' => 'class', 'op' => 'create', 'target' => 'class ' . $a['identifier'], 'group' => $group['name'], 'state' => 'draft',
                                         'settings' => array( 'name' => $a['name'], 'is_container' => (bool)$a['is_container'], 'always_available' => (bool)$a['always_available'],
                                                              'object_name_pattern' => (string)( $a['object_name_pattern'] ?? '' ), 'url_alias_pattern' => (string)( $a['url_alias_pattern'] ?? '' ) ) ) );
                $seen = array();
                foreach ( (array)( $a['fields'] ?? array() ) as $f )
                {
                    if ( isset( $seen[$f['identifier']] ) )
                        throw new tronToolError( "The field '{$f['identifier']}' is given twice" );
                    $seen[$f['identifier']] = true;
                    self::datatype( $s, (string)$f['datatype'] );
                    $changes[] = array( 'kind' => 'field', 'op' => 'add', 'target' => 'class ' . $a['identifier'], 'field' => $f['identifier'], 'datatype' => $f['datatype'] );
                }
                return array( 'changes' => $changes, 'state' => array( 'exists' => false, 'group' => $group ),
                              'effects' => array( 'a new class draft owned by you; no object can use it until class_draft_publish' ), 'group' => $group, 'language' => $lang );
            },
            'run' => function ( tronClassEditSource $s, array $a, tronCallContext $ctx, array $p ) {
                $c = $s->create( array( 'identifier' => $a['identifier'], 'name' => $a['name'], 'group_id' => (int)$p['group']['id'], 'group_name' => $p['group']['name'],
                                        'language' => $p['language'], 'description' => (string)( $a['description'] ?? '' ), 'is_container' => (bool)$a['is_container'],
                                        'always_available' => (bool)$a['always_available'], 'object_name_pattern' => (string)( $a['object_name_pattern'] ?? '' ),
                                        'url_alias_pattern' => (string)( $a['url_alias_pattern'] ?? '' ) ), $ctx->principal->userId );
                foreach ( (array)( $a['fields'] ?? array() ) as $f )
                    $c = $s->addField( (int)$c['id'], $f, $p['language'], $ctx->principal->userId );
                return array( 'class' => self::shape( $c ), 'state' => 'draft' );
            },
        ) );

        $define( array(
            'name' => 'class_draft_create', 'title' => 'Open a class draft', 'destructive' => false,
            'description' => 'Opens a draft of a defined class (a copy that the class field tools change), as the class editor does. If you have a draft of it already, that one is used. Dry run first with tron_plan, then tron_apply.',
            'inputSchema' => array( 'type' => 'object', 'additionalProperties' => false, 'required' => array( 'class' ), 'properties' => array( 'class' => $ref ) ),
            'plan' => function ( tronClassEditSource $s, array $a, tronCallContext $ctx ) {
                $f = self::find( $s, (string)$a['class'] );
                if ( !$f['defined'] )
                    throw new tronToolError( "The class '{$a['class']}' is new and not defined yet; its draft is the only version" );
                if ( $f['draft'] )
                {
                    self::lock( $s, $f['draft'], $ctx );
                    throw new tronToolError( "The class '{$f['identifier']}' has a draft already (yours); change it with the class field tools" );
                }
                return array( 'changes' => array( array( 'kind' => 'class', 'op' => 'draft', 'target' => 'class ' . $f['identifier'], 'fields' => count( $f['defined']['attributes'] ) ) ),
                              'state' => self::hash( $f ), 'effects' => array( 'a draft of the class owned by you; the defined class and its objects stay as they are until class_draft_publish' ) );
            },
            'run' => function ( tronClassEditSource $s, array $a, tronCallContext $ctx, array $p ) {
                $f = $s->find( (string)$a['class'] );
                return array( 'class' => self::shape( $s->draftFrom( (int)$f['id'], $ctx->principal->userId ) ), 'state' => 'draft' );
            },
        ) );

        $define( array(
            'name' => 'class_field_add', 'title' => 'Add a field to a class draft', 'destructive' => false,
            'description' => 'Adds a field to your draft of a class (class_create or class_draft_create first): identifier, name, datatype, flags and position. Datatype settings start at the datatype\'s defaults. Objects get the field when the draft is published. Dry run first with tron_plan, then tron_apply.',
            'inputSchema' => array( 'type' => 'object', 'additionalProperties' => false, 'required' => array( 'class', 'identifier', 'name', 'datatype' ),
                                    'properties' => array( 'class' => $ref, 'language' => $language ) + $fieldDef['properties'] ),
            'plan' => function ( tronClassEditSource $s, array $a, tronCallContext $ctx ) {
                $f = self::find( $s, (string)$a['class'] );
                $d = self::draft( $s, $f, $ctx );
                foreach ( $d['attributes'] as $x )
                    if ( $x['identifier'] === $a['identifier'] )
                        throw new tronToolError( "The draft of '{$f['identifier']}' has a field '{$a['identifier']}' already" );
                self::datatype( $s, (string)$a['datatype'] );
                return array( 'changes' => array( array( 'kind' => 'field', 'op' => 'add', 'target' => 'class ' . $f['identifier'], 'field' => $a['identifier'],
                                                         'datatype' => $a['datatype'], 'position' => (int)( $a['position'] ?? count( $d['attributes'] ) + 1 ) ) ),
                              'state' => self::hash( $f ), 'effects' => array( 'when the draft is published, every object of the class (' . $s->objectCount( (int)$f['id'] ) . ') gets the field, empty' ),
                              'language' => self::language( $s, $a ) );
            },
            'run' => function ( tronClassEditSource $s, array $a, tronCallContext $ctx, array $p ) {
                $f = $s->find( (string)$a['class'] );
                $field = array_intersect_key( $a, array_flip( array( 'identifier', 'name', 'datatype', 'required', 'searchable', 'translatable', 'information_collector', 'category', 'description', 'position' ) ) );
                return array( 'class' => self::shape( $s->addField( (int)$f['id'], $field, $p['language'], $ctx->principal->userId ) ), 'state' => 'draft' );
            },
        ) );

        $define( array(
            'name' => 'class_field_update', 'title' => 'Change a field of a class draft', 'destructive' => false,
            'description' => 'Changes a field of your class draft: name, flags (required, searchable, translatable, information collector), category, description, position. The datatype and the identifier stay. Dry run first with tron_plan, then tron_apply.',
            'inputSchema' => array( 'type' => 'object', 'additionalProperties' => false, 'required' => array( 'class', 'identifier' ), 'minProperties' => 3,
                                    'properties' => array( 'class' => $ref, 'identifier' => $fieldIdent, 'language' => $language ) + $fieldProps ),
            'plan' => function ( tronClassEditSource $s, array $a, tronCallContext $ctx ) {
                $f = self::find( $s, (string)$a['class'] );
                $d = self::draft( $s, $f, $ctx );
                $field = self::field( $d, (string)$a['identifier'] );
                $changes = array();
                foreach ( array( 'name', 'required', 'searchable', 'translatable', 'information_collector', 'category', 'description', 'position' ) as $k )
                {
                    if ( !array_key_exists( $k, $a ) )
                        continue;
                    $from = $k === 'position' ? (int)$field['placement'] : $field[$k];
                    if ( $from !== $a[$k] )
                        $changes[] = array( 'kind' => 'field', 'op' => 'update', 'target' => 'class ' . $f['identifier'], 'field' => $a['identifier'], 'property' => $k, 'from' => $from, 'to' => $a[$k] );
                }
                if ( !$changes )
                    throw new tronToolError( 'Nothing to change: every given value equals the field\'s' );
                $effects = array( 'the draft changes; objects follow when it is published' );
                if ( !empty( $a['required'] ) && !$field['required'] )
                    $effects[] = 'objects whose field is empty must be given a value at their next edit';
                return array( 'changes' => $changes, 'state' => self::hash( $f ), 'effects' => $effects, 'language' => self::language( $s, $a ) );
            },
            'run' => function ( tronClassEditSource $s, array $a, tronCallContext $ctx, array $p ) {
                $f = $s->find( (string)$a['class'] );
                $changes = array_intersect_key( $a, array_flip( array( 'name', 'required', 'searchable', 'translatable', 'information_collector', 'category', 'description', 'position' ) ) );
                return array( 'class' => self::shape( $s->updateField( (int)$f['id'], (string)$a['identifier'], $changes, $p['language'], $ctx->principal->userId ) ), 'state' => 'draft' );
            },
        ) );

        $define( array(
            'name' => 'class_field_remove', 'title' => 'Remove a field from a class draft', 'destructive' => true, 'planOnly' => true,
            'description' => 'Removes a field from your class draft. When the draft is published, the field\'s data is deleted in every object of the class, and that cannot be undone. Runs only as a planned change: tron_plan first (it says how many objects lose data), then tron_apply.',
            'inputSchema' => array( 'type' => 'object', 'additionalProperties' => false, 'required' => array( 'class', 'identifier' ), 'properties' => array( 'class' => $ref, 'identifier' => $fieldIdent ) ),
            'plan' => function ( tronClassEditSource $s, array $a, tronCallContext $ctx ) {
                $f = self::find( $s, (string)$a['class'] );
                $d = self::draft( $s, $f, $ctx );
                $field = self::field( $d, (string)$a['identifier'] );
                if ( count( $d['attributes'] ) === 1 )
                    throw new tronToolError( 'A class keeps at least one field' );
                $n = $s->objectCount( (int)$f['id'] );
                return array( 'changes' => array( array( 'kind' => 'field', 'op' => 'delete', 'target' => 'class ' . $f['identifier'], 'field' => $field['identifier'], 'datatype' => $field['datatype'] ) ),
                              'state' => self::hash( $f ),
                              'effects' => array( $n > 0 && $f['defined'] && self::field( $f['defined'], $field['identifier'], false )
                                                  ? "when the draft is published, the data of '{$field['identifier']}' is deleted in all $n objects of the class (all versions and languages); it cannot be undone"
                                                  : 'the field was never published, so no object holds data of it' ) );
            },
            'run' => function ( tronClassEditSource $s, array $a, tronCallContext $ctx, array $p ) {
                $f = $s->find( (string)$a['class'] );
                return array( 'class' => self::shape( $s->removeField( (int)$f['id'], (string)$a['identifier'], $ctx->principal->userId ) ), 'state' => 'draft' );
            },
        ) );

        $define( array(
            'name' => 'class_draft_publish', 'title' => 'Publish a class draft', 'destructive' => true,
            'planOnly' => function ( array $p ) { return !empty( $p['removed'] ); },
            'description' => 'Makes your class draft the defined class, as the class editor\'s OK button: objects of the class get the added fields and lose the removed ones (their data is deleted). The identifier must be unique and the class must have a name and a field. A draft that removes fields runs only as a planned change (tron_plan, then tron_apply).',
            'inputSchema' => array( 'type' => 'object', 'additionalProperties' => false, 'required' => array( 'class' ), 'properties' => array( 'class' => $ref ) ),
            'plan' => function ( tronClassEditSource $s, array $a, tronCallContext $ctx ) {
                $f = self::find( $s, (string)$a['class'] );
                $d = self::draft( $s, $f, $ctx );
                if ( trim( (string)$d['name'] ) === '' )
                    throw new tronToolError( 'The class needs a name' );
                if ( !$d['attributes'] )
                    throw new tronToolError( 'The class needs at least one field' );
                if ( $s->identifierTaken( (string)$d['identifier'], (int)$f['id'] ) )
                    throw new tronToolError( "Another class has the identifier '{$d['identifier']}'" );
                $before = $f['defined'] ? array_column( $f['defined']['attributes'], 'identifier' ) : array();
                $after = array_column( $d['attributes'], 'identifier' );
                $removed = array_values( array_diff( $before, $after ) );
                $added = array_values( array_diff( $after, $before ) );
                $n = $f['defined'] ? $s->objectCount( (int)$f['id'] ) : 0;
                $changes = array( array( 'kind' => 'class', 'op' => $f['defined'] ? 'update' : 'define', 'target' => 'class ' . $d['identifier'] ) );
                foreach ( $added as $x )
                    $changes[] = array( 'kind' => 'field', 'op' => 'add', 'target' => 'class ' . $d['identifier'], 'field' => $x, 'objects' => $n );
                foreach ( $removed as $x )
                    $changes[] = array( 'kind' => 'field', 'op' => 'delete', 'target' => 'class ' . $d['identifier'], 'field' => $x, 'objects' => $n );
                $effects = array( 'the draft becomes the defined class, and the class caches are cleared' );
                if ( $added && $n )
                    $effects[] = "the $n objects of the class get the new fields (" . implode( ', ', $added ) . '), empty';
                if ( $removed && $n )
                    $effects[] = "the data of " . implode( ', ', $removed ) . " is deleted in the $n objects of the class (all versions and languages); it cannot be undone";
                return array( 'changes' => $changes, 'state' => self::hash( $f ), 'effects' => $effects, 'removed' => $removed, 'added' => $added, 'objects' => $n );
            },
            'run' => function ( tronClassEditSource $s, array $a, tronCallContext $ctx, array $p ) {
                $f = $s->find( (string)$a['class'] );
                return array( 'class' => self::shape( $s->publish( (int)$f['id'], $ctx->principal->userId ) ), 'state' => 'defined',
                              'objects' => (int)$p['objects'], 'removed_fields' => $p['removed'], 'added_fields' => $p['added'] );
            },
        ) );

        $define( array(
            'name' => 'class_draft_discard', 'title' => 'Discard a class draft', 'destructive' => true,
            'description' => 'Drops your draft of a class with every change in it; the defined class stays as it was. A new class that was never published goes with its draft. Dry run first with tron_plan, then tron_apply.',
            'inputSchema' => array( 'type' => 'object', 'additionalProperties' => false, 'required' => array( 'class' ), 'properties' => array( 'class' => $ref ) ),
            'plan' => function ( tronClassEditSource $s, array $a, tronCallContext $ctx ) {
                $f = self::find( $s, (string)$a['class'] );
                self::draft( $s, $f, $ctx );
                return array( 'changes' => array( array( 'kind' => 'class', 'op' => 'discard', 'target' => 'class ' . $f['identifier'] ) ), 'state' => self::hash( $f ),
                              'effects' => array( $f['defined'] ? 'the defined class stays as it was' : 'the class was never published and is gone with its draft' ) );
            },
            'run' => function ( tronClassEditSource $s, array $a, tronCallContext $ctx, array $p ) {
                $f = $s->find( (string)$a['class'] );
                $shape = self::shape( $f['draft'] );
                $s->discard( (int)$f['id'], $ctx->principal->userId );
                return array( 'class' => $shape, 'state' => 'discarded' );
            },
        ) );
    }

    private static function mark( tronCallContext $ctx, array $a ): void
    {
        foreach ( self::$planned as $k => $ref )
            if ( $ref->get() === null )
                unset( self::$planned[$k] );
        self::$planned[spl_object_hash( $ctx ) . ':' . tronRowDiff::hash( $a )] = WeakReference::create( $ctx );
    }

    /** Whether the plan of exactly these arguments was computed for this very call context (tron_apply does that). */
    private static function marked( tronCallContext $ctx, array $a ): bool
    {
        $k = spl_object_hash( $ctx ) . ':' . tronRowDiff::hash( $a );
        $ok = isset( self::$planned[$k] ) && self::$planned[$k]->get() === $ctx;
        unset( self::$planned[$k] );
        return $ok;
    }

    private static function find( tronClassEditSource $s, string $ref ): array
    {
        $f = $s->find( $ref );
        if ( !$f )
            throw new tronToolError( "There is no content class '$ref'" );
        return $f;
    }

    /** The caller's draft of the class; another user's recent draft is locked, as in the editor. */
    private static function draft( tronClassEditSource $s, array $f, tronCallContext $ctx ): array
    {
        if ( !$f['draft'] )
            throw new tronToolError( "The class '{$f['identifier']}' has no draft: open one with class_draft_create" );
        self::lock( $s, $f['draft'], $ctx );
        return $f['draft'];
    }

    private static function lock( tronClassEditSource $s, array $d, tronCallContext $ctx ): void
    {
        if ( (int)$d['modifier_id'] !== $ctx->principal->userId && (int)$d['modified'] + $s->lockTimeout() > $ctx->env->now() )
            throw new tronToolError( "The class '{$d['identifier']}' is being edited by another user (its draft is locked until " . gmdate( 'Y-m-d\TH:i:s\Z', (int)$d['modified'] + $s->lockTimeout() ) . ')' );
    }

    private static function field( array $c, string $identifier, bool $must = true ): ?array
    {
        foreach ( $c['attributes'] as $x )
            if ( $x['identifier'] === $identifier )
                return $x;
        if ( $must )
            throw new tronToolError( "The draft of '{$c['identifier']}' has no field '$identifier'", array( 'fields' => array_column( $c['attributes'], 'identifier' ) ) );
        return null;
    }

    private static function group( tronClassEditSource $s, string $g ): array
    {
        foreach ( $s->groups() as $x )
            if ( (string)$x['id'] === $g || strcasecmp( (string)$x['name'], $g ) === 0 )
                return array( 'id' => (int)$x['id'], 'name' => (string)$x['name'] );
        throw new tronToolError( "There is no class group '$g'", array( 'groups' => array_column( $s->groups(), 'name' ) ) );
    }

    private static function datatype( tronClassEditSource $s, string $t ): void
    {
        if ( !in_array( $t, $s->datatypes(), true ) )
            throw new tronToolError( "There is no datatype '$t' here", array( 'datatypes' => $s->datatypes() ) );
    }

    private static function language( tronClassEditSource $s, array $a ): string
    {
        $langs = $s->languages();
        $l = isset( $a['language'] ) ? (string)$a['language'] : (string)( $langs[0] ?? '' );
        if ( !in_array( $l, $langs, true ) )
            throw new tronToolError( "The language $l is not one of this installation's", array( 'languages' => $langs ) );
        return $l;
    }

    /** The state a class plan depends on: both versions as they are. */
    private static function hash( array $f ): array
    {
        return array( 'id' => (int)$f['id'], 'defined' => $f['defined'] ? self::shape( $f['defined'] ) : null, 'draft' => $f['draft'] ? self::shape( $f['draft'] ) + array( 'modifier_id' => (int)$f['draft']['modifier_id'] ) : null );
    }

    public static function shape( array $c ): array
    {
        $attrs = array();
        foreach ( $c['attributes'] as $x )
            $attrs[] = array( 'identifier' => (string)$x['identifier'], 'name' => (string)$x['name'], 'datatype' => (string)$x['datatype'],
                              'required' => (bool)$x['required'], 'searchable' => (bool)$x['searchable'], 'translatable' => (bool)$x['translatable'],
                              'information_collector' => (bool)$x['information_collector'], 'category' => (string)$x['category'],
                              'description' => (string)$x['description'], 'position' => (int)$x['placement'] );
        return array( 'id' => (int)$c['id'], 'identifier' => (string)$c['identifier'], 'name' => (string)$c['name'],
                      'groups' => array_values( array_map( 'strval', (array)$c['groups'] ) ), 'is_container' => (bool)$c['is_container'],
                      'always_available' => (bool)$c['always_available'], 'object_name_pattern' => (string)$c['object_name_pattern'],
                      'url_alias_pattern' => (string)$c['url_alias_pattern'],
                      'modified' => !empty( $c['modified'] ) ? gmdate( 'Y-m-d\TH:i:s\Z', (int)$c['modified'] ) : null, 'attributes' => $attrs );
    }
}
