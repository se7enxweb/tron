<?php
/**
 * @copyright Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package tron
 */

/**
 * The installation's own rich text input parser: eZOEInputParser (the online editor's, which reads HTML) when the
 * ezoe extension is there, else the kernel's eZSimplifiedXMLInputParser. The XML is what the parser makes and what
 * the editor would store, so it is valid for the ezxmltext datatype.
 *
 * The parsers register the addresses of links in the shared URL table while they parse. When nothing may be written
 * ($store false, richtext_convert), the parse runs inside a database transaction that is rolled back; links to
 * addresses the table did not hold yet are then reported as unregistered (their url ids in that XML are not valid:
 * store the source text through content_draft_update instead, which registers them).
 */
final class tronRichTextKernelConverter implements tronRichTextConverter
{
    public function available(): bool
    {
        return class_exists( 'eZXMLTextType' ) && ( class_exists( 'eZOEInputParser' ) || class_exists( 'eZSimplifiedXMLInputParser' ) );
    }

    public function reason(): string
    {
        return $this->available() ? '' : 'needs the Exponential kernel with the ezxmltext datatype';
    }

    public function targets(): array
    {
        $t = array( 'ezxmltext' );
        if ( class_exists( 'eZRichTextType' ) )
            $t[] = 'ezrichtext';
        return $t;
    }

    public function parser(): string
    {
        return class_exists( 'eZOEInputParser' ) ? 'eZOEInputParser' : 'eZSimplifiedXMLInputParser';
    }

    public function htmlToXml( string $html, string $target, bool $store ): array
    {
        if ( $target !== 'ezxmltext' )
            throw new tronToolError( "This installation converts into ezxmltext only, not $target" );
        $hrefs = array();
        if ( preg_match_all( '/<a\s[^>]*href\s*=\s*("([^"]*)"|\'([^\']*)\')/i', $html, $m ) )
            foreach ( $m[2] as $k => $v )
                $hrefs[] = html_entity_decode( $v !== '' ? $v : $m[3][$k], ENT_QUOTES, 'UTF-8' );
        $hrefs = array_values( array_unique( array_filter( $hrefs, function ( $h ) { return $h !== '' && $h[0] !== '#' && strpos( $h, 'ezobject://' ) !== 0 && strpos( $h, 'eznode://' ) !== 0; } ) ) );
        $known = array();
        foreach ( $hrefs as $h )
            $known[$h] = method_exists( 'eZURL', 'fetchExactByUrl' ) ? (bool)eZURL::fetchExactByUrl( $h ) : (bool)eZURL::fetchByUrl( $h );

        $db = eZDB::instance();
        $rollback = !$store && $db->transactionCounter() === 0;
        if ( $rollback )
            $db->begin();
        try
        {
            if ( class_exists( 'eZOEInputParser' ) )
            {
                $parser = new eZOEInputParser();
                $document = $parser->process( $html );
            }
            else
            {
                $parser = new eZSimplifiedXMLInputParser( 0, eZXMLInputParser::ERROR_NONE, eZXMLInputParser::ERROR_ALL );
                $document = $parser->process( $html );
            }
            $messages = array_map( 'strval', (array)$parser->getMessages() );
            $xml = $document instanceof DOMDocument ? (string)eZXMLTextType::domString( $document ) : '';
        }
        finally
        {
            if ( $rollback )
                $db->rollback();
        }
        if ( $xml === '' )
            throw new tronToolError( 'The rich text parser could not read the input' . ( $messages ? ': ' . implode( '; ', $messages ) : '' ) );
        $warnings = array();
        foreach ( $messages as $msg )
            $warnings[] = trim( strip_tags( $msg ) );
        $links = array();
        foreach ( $hrefs as $h )
            $links[] = array( 'url' => $h, 'registered' => $store || $known[$h] );
        if ( !$store && in_array( false, array_column( $links, 'registered' ), true ) )
            $warnings[] = 'Some links point to addresses this installation has not registered yet; their url ids in this XML are not valid. Store the source text with content_draft_update (it registers them) rather than this XML.';
        if ( !$store && !$rollback && $hrefs )
            $warnings[] = 'A transaction was already open, so link addresses may have been registered';
        return array( 'xml' => $xml, 'warnings' => array_values( array_filter( array_unique( $warnings ), 'strlen' ) ), 'links' => $links );
    }
}
