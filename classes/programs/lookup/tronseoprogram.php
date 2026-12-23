<?php
/**
 * @copyright Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package tron
 */

/**
 * The program "seo": seo_missing_meta_title, the objects whose meta title field is empty. Which fields are meta
 * titles is the site's choice: [SeoSettings] MetaTitleAttributes[] (identifiers) and MetaTitleDatatypes[]
 * (datatypes such as xrowmetadata, whose title element counts) in tron.ini.
 */
final class tronSeoProgram implements tronProgram
{
    public function register( tronRegistry $registry, tronEnvironment $env ): void
    {
        $source = tronLookupPrograms::source( $env );
        if ( tronLookupPrograms::unavailable( $registry, $source, array( 'seo_missing_meta_title' ) ) )
            return;
        $ids = array_values( array_filter( array_map( 'strval', (array)$env->setting( 'SeoSettings', 'MetaTitleAttributes', array( 'meta_title', 'seo_title' ) ) ), 'strlen' ) );
        $types = array_values( array_filter( array_map( 'strval', (array)$env->setting( 'SeoSettings', 'MetaTitleDatatypes', array( 'xrowmetadata' ) ) ), 'strlen' ) );
        $registry->tool( tronTool::define( array(
            'name' => 'seo_missing_meta_title', 'title' => 'Content without a meta title',
            'description' => 'Published objects (main locations) whose meta title is empty, in tree order: node, object, name, class, the field and the language. Meta title fields here: ' . ( $ids ? 'identifiers ' . implode( ', ', $ids ) : 'no identifiers' ) . ( $types ? '; datatypes ' . implode( ', ', $types ) : '' ) . ' ([SeoSettings] in tron.ini); fields lists the class fields checked, so classes without one are not in the answer. Page with offset = next_offset. Only objects you may read appear.',
            'inputSchema' => array( 'type' => 'object', 'additionalProperties' => false, 'properties' => array(
                'language' => array( 'type' => 'string', 'pattern' => '^[a-z]{2,3}-[A-Z]{2,3}$', 'description' => 'Only this translation; default: every translation.' ),
            ) + tronLookupPrograms::scopeProperties() ),
            'policy' => tronLookupPrograms::POLICY, 'limitedOk' => true,
            'outputSchema' => tronLookupPrograms::pageSchema( array( 'type' => 'object', 'required' => array( 'node_id', 'object_id', 'field', 'language' ), 'properties' => array(
                'node_id' => array( 'type' => 'integer' ), 'object_id' => array( 'type' => 'integer' ), 'name' => array( 'type' => 'string' ),
                'class' => array( 'type' => 'string' ), 'field' => array( 'type' => 'string' ), 'language' => array( 'type' => 'string' ) ) ),
                array( 'fields' => array( 'type' => 'array', 'items' => array( 'type' => 'string' ) ) ) ),
            'handler' => function ( array $a, tronCallContext $ctx ) use ( $source, $ids, $types ) {
                tronLookupPrograms::checkScope( $source, $a, $ctx->principal->userId );
                return $source->missingMetaTitle( $ids, $types, (int)$a['subtree_node_id'], (array)( $a['classes'] ?? array() ),
                                                  isset( $a['language'] ) ? (string)$a['language'] : null, (int)$a['limit'], (int)$a['offset'], $ctx->principal->userId );
            },
        ) ) );
    }
}
