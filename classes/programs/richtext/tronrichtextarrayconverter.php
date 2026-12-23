<?php
/**
 * @copyright Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package tron
 */

/**
 * A stand-in of the kernel parser for tests: maps the HTML the markup converter makes (p, br, strong, em, code,
 * a, h1-h6, ul, ol, li, pre, blockquote) to the kernel's section XML, drops other tags with a warning. Deterministic,
 * no kernel. Links get url ids from a counter, and are listed as links.
 */
final class tronRichTextArrayConverter implements tronRichTextConverter
{
    const MAP = array( 'p' => 'paragraph', 'strong' => 'strong', 'b' => 'strong', 'em' => 'emphasize', 'i' => 'emphasize',
                       'code' => 'literal', 'pre' => 'literal', 'ul' => 'ul', 'ol' => 'ol', 'li' => 'li', 'blockquote' => 'custom' );

    public function available(): bool
    {
        return class_exists( 'DOMDocument' );
    }

    public function reason(): string
    {
        return $this->available() ? '' : 'needs the PHP DOM extension';
    }

    public function targets(): array
    {
        return array( 'ezxmltext' );
    }

    public function parser(): string
    {
        return 'array';
    }

    /** @var bool */ private $store = false;

    public function htmlToXml( string $html, string $target, bool $store ): array
    {
        $this->store = $store;
        $warnings = array();
        $links = array();
        $in = new DOMDocument();
        $prev = libxml_use_internal_errors( true );
        $in->loadHTML( '<?xml encoding="UTF-8"?><div>' . $html . '</div>', LIBXML_NONET );
        libxml_clear_errors();
        libxml_use_internal_errors( $prev );
        $out = new DOMDocument( '1.0', 'utf-8' );
        $root = $out->createElement( 'section' );
        $root->setAttribute( 'xmlns:custom', 'http://ez.no/namespaces/ezpublish3/custom/' );
        $out->appendChild( $root );
        $div = $in->getElementsByTagName( 'div' )->item( 0 );
        if ( $div )
            $this->copy( $div, $root, $out, $warnings, $links );
        return array( 'xml' => $out->saveXML(), 'warnings' => array_values( array_unique( $warnings ) ), 'links' => $links );
    }

    private function copy( DOMNode $from, DOMElement $to, DOMDocument $out, array &$warnings, array &$links ): void
    {
        foreach ( $from->childNodes as $c )
        {
            if ( $c instanceof DOMText )
            {
                if ( trim( $c->nodeValue ) !== '' || $to->nodeName !== 'section' )
                    $to->appendChild( $out->createTextNode( $c->nodeValue ) );
                continue;
            }
            if ( !$c instanceof DOMElement )
                continue;
            $tag = strtolower( $c->nodeName );
            if ( preg_match( '/^h([1-6])$/', $tag, $m ) )
            {
                $e = $out->createElement( 'header' );
                $e->setAttribute( 'level', $m[1] );
            }
            elseif ( $tag === 'br' )
            {
                $e = $out->createElement( 'line' );
            }
            elseif ( $tag === 'a' )
            {
                $e = $out->createElement( 'link' );
                $links[] = array( 'url' => (string)$c->getAttribute( 'href' ), 'registered' => $this->store );
                $e->setAttribute( 'url_id', (string)count( $links ) );
            }
            elseif ( isset( self::MAP[$tag] ) )
            {
                $e = $out->createElement( self::MAP[$tag] );
                if ( $tag === 'blockquote' )
                    $e->setAttribute( 'name', 'quote' );
            }
            else
            {
                $warnings[] = "The tag <$tag> has no rich text form; its text was kept";
                $this->copy( $c, $to, $out, $warnings, $links );
                continue;
            }
            $to->appendChild( $e );
            $this->copy( $c, $e, $out, $warnings, $links );
        }
    }
}
