<?php
/**
 * @copyright Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package tron
 */

/**
 * The program "richtext": richtext_convert turns plain text, Markdown or HTML into the stored XML of a rich text field
 * with the installation's own input parser, so the XML is what the editor would store. It reads and changes nothing
 * (the parse runs in a transaction that is rolled back), so it needs only tron/use.
 *
 * The converter is the environment service "richtext.converter" (a tronRichTextConverter), else the kernel's.
 * content_draft_update uses the same converter for rich text fields.
 */
final class tronRichTextProgram implements tronProgram
{
    const MAX_BYTES = 262144;

    public function register( tronRegistry $registry, tronEnvironment $env ): void
    {
        $converter = self::converter( $env );
        if ( !$converter || !$converter->available() )
        {
            $registry->unavailable( 'richtext_convert', $converter ? $converter->reason() : 'needs the Exponential kernel (the ezxmltext input parser)' );
            return;
        }
        $registry->tool( tronTool::define( array(
            'name' => 'richtext_convert', 'title' => 'Convert text to rich text XML',
            'description' => 'Converts plain text, Markdown or HTML into the XML a rich text field (ezxmltext) stores, with this installation\'s own input parser, and returns the XML, the parser\'s warnings and the links found. Plain text: paragraphs at blank lines, a line break at each newline. Markdown: headings, paragraphs, bold, italic, code, links, lists, code blocks, quotes. HTML: what the online editor accepts. Changes nothing. To put the text into content, give the same source to content_draft_update ({"format": "markdown", "text": "..."}) rather than the XML.',
            'inputSchema' => array( 'type' => 'object', 'additionalProperties' => false, 'required' => array( 'text' ), 'properties' => array(
                'text' => array( 'type' => 'string', 'maxLength' => self::MAX_BYTES, 'description' => 'The source text.' ),
                'format' => array( 'type' => 'string', 'enum' => tronRichTextMarkup::FORMATS, 'default' => 'markdown' ),
                'target' => array( 'type' => 'string', 'enum' => array( 'ezxmltext', 'ezrichtext' ), 'default' => 'ezxmltext', 'description' => 'The datatype to write for; ezrichtext only where the installation has it.' ),
            ) ),
            'policy' => array( 'tron', 'use' ),
            'outputSchema' => array( 'type' => 'object', 'required' => array( 'target', 'format', 'parser', 'xml', 'warnings', 'links' ), 'properties' => array(
                'target' => array( 'type' => 'string' ), 'format' => array( 'type' => 'string' ), 'parser' => array( 'type' => 'string' ),
                'xml' => array( 'type' => 'string' ), 'html' => array( 'type' => 'string' ),
                'warnings' => array( 'type' => 'array', 'items' => array( 'type' => 'string' ) ),
                'links' => array( 'type' => 'array', 'items' => array( 'type' => 'object', 'required' => array( 'url', 'registered' ), 'properties' => array(
                    'url' => array( 'type' => 'string' ), 'registered' => array( 'type' => 'boolean' ) ) ) ),
            ) ),
            'handler' => function ( array $a, tronCallContext $ctx ) use ( $converter ) {
                $r = self::convert( $converter, (string)$a['format'], (string)$a['text'], (string)$a['target'], false );
                return array( 'target' => (string)$a['target'], 'format' => (string)$a['format'], 'parser' => $converter->parser() ) + $r;
            },
        ) ) );
    }

    /** @return tronRichTextConverter|null */
    public static function converter( tronEnvironment $env )
    {
        if ( $env->has( 'richtext.converter' ) )
        {
            $c = $env->get( 'richtext.converter' );
            return $c instanceof tronRichTextConverter ? $c : null;
        }
        if ( class_exists( 'eZXMLTextType' ) )
        {
            $c = new tronRichTextKernelConverter();
            $env->set( 'richtext.converter', $c );
            return $c;
        }
        return null;
    }

    /**
     * Source text to the target's XML. @return array( 'xml', 'html', 'warnings', 'links' )
     */
    public static function convert( tronRichTextConverter $converter, string $format, string $text, string $target, bool $store ): array
    {
        if ( !in_array( $format, tronRichTextMarkup::FORMATS, true ) )
            throw new tronToolError( 'format must be one of ' . implode( ', ', tronRichTextMarkup::FORMATS ) );
        if ( !in_array( $target, $converter->targets(), true ) )
            throw new tronToolError( "This installation has no rich text datatype $target; it converts into " . implode( ', ', $converter->targets() ) );
        if ( strlen( $text ) > self::MAX_BYTES )
            throw new tronToolError( 'The text is longer than ' . self::MAX_BYTES . ' bytes' );
        if ( function_exists( 'mb_check_encoding' ) && !mb_check_encoding( $text, 'UTF-8' ) )
            throw new tronToolError( 'The text is not valid UTF-8' );
        $h = tronRichTextMarkup::toHtml( $format, $text );
        $x = $converter->htmlToXml( $h['html'], $target, $store );
        return array( 'xml' => (string)$x['xml'], 'html' => $h['html'],
                      'warnings' => array_values( array_unique( array_merge( $h['warnings'], (array)$x['warnings'] ) ) ),
                      'links' => array_values( (array)$x['links'] ) );
    }
}
