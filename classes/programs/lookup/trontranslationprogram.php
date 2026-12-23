<?php
/**
 * @copyright Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package tron
 */

/**
 * The program "translation": translation_languages (the installation's languages, with how many published objects
 * each has) and translation_missing (objects under a subtree without a translation in a language).
 */
final class tronTranslationProgram implements tronProgram
{
    public function register( tronRegistry $registry, tronEnvironment $env ): void
    {
        $source = tronLookupPrograms::source( $env );
        if ( tronLookupPrograms::unavailable( $registry, $source, array( 'translation_languages', 'translation_missing' ) ) )
            return;
        $registry->tool( tronTool::define( array(
            'name' => 'translation_languages', 'title' => 'Content languages',
            'description' => 'The installation\'s content languages, the default first: id, locale, name and how many published objects have a translation in it.',
            'inputSchema' => array( 'type' => 'object', 'additionalProperties' => false, 'properties' => array() ),
            'policy' => tronLookupPrograms::POLICY, 'limitedOk' => true,
            'outputSchema' => array( 'type' => 'object', 'required' => array( 'languages' ), 'properties' => array(
                'default' => array( 'type' => array( 'string', 'null' ) ),
                'languages' => array( 'type' => 'array', 'items' => array( 'type' => 'object', 'required' => array( 'locale', 'name' ), 'properties' => array(
                    'id' => array( 'type' => 'integer' ), 'locale' => array( 'type' => 'string' ), 'name' => array( 'type' => 'string' ), 'objects' => array( 'type' => 'integer' ) ) ) ) ) ),
            'handler' => function ( array $a, tronCallContext $ctx ) use ( $source ) {
                $l = array();
                foreach ( $source->languages() as $x )
                    $l[] = array( 'id' => (int)$x['id'], 'locale' => (string)$x['locale'], 'name' => (string)$x['name'], 'objects' => (int)$x['objects'] );
                return array( 'default' => $l ? $l[0]['locale'] : null, 'languages' => $l );
            },
        ) ) );
        $registry->tool( tronTool::define( array(
            'name' => 'translation_missing', 'title' => 'Content without a translation',
            'description' => 'Published objects (main locations) under a node without a translation in the given language, in tree order: node, object, name, class, the languages it has and its main language. Page with offset = next_offset. Only objects you may read appear.',
            'inputSchema' => array( 'type' => 'object', 'additionalProperties' => false, 'required' => array( 'language' ), 'properties' => array(
                'language' => array( 'type' => 'string', 'pattern' => '^[a-z]{2,3}-[A-Z]{2,3}$', 'description' => 'The locale, e.g. ger-DE (translation_languages lists them).' ),
            ) + tronLookupPrograms::scopeProperties() ),
            'policy' => tronLookupPrograms::POLICY, 'limitedOk' => true,
            'outputSchema' => tronLookupPrograms::pageSchema( array( 'type' => 'object', 'required' => array( 'node_id', 'object_id', 'languages' ), 'properties' => array(
                'node_id' => array( 'type' => 'integer' ), 'object_id' => array( 'type' => 'integer' ), 'name' => array( 'type' => 'string' ),
                'class' => array( 'type' => 'string' ), 'languages' => array( 'type' => 'array', 'items' => array( 'type' => 'string' ) ),
                'main_language' => array( 'type' => 'string' ) ) ) ),
            'handler' => function ( array $a, tronCallContext $ctx ) use ( $source ) {
                tronLookupPrograms::checkScope( $source, $a, $ctx->principal->userId );
                return $source->missingTranslation( (string)$a['language'], (int)$a['subtree_node_id'], (array)( $a['classes'] ?? array() ),
                                                    (int)$a['limit'], (int)$a['offset'], $ctx->principal->userId );
            },
        ) ) );
    }
}
