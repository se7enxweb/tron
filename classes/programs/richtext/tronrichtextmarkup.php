<?php
/**
 * @copyright Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package tron
 */

/**
 * Plain text and Markdown as HTML, the input the kernel's rich text parser reads. Pure: no kernel, no state.
 *
 * Markdown covered: ATX headings (# to ######), paragraphs, hard breaks (two spaces or a backslash at the line end),
 * **strong**, __strong__, *emphasis*, _emphasis_, `code`, [links](url), bullet and numbered lists (one level, nested
 * items are flattened with a warning), fenced and indented code blocks, block quotes and horizontal rules. Images,
 * tables and raw HTML are not Markdown this converter keeps: they come out as text with a warning, never as markup.
 */
final class tronRichTextMarkup
{
    const FORMATS = array( 'text', 'markdown', 'html' );

    /** @return array( 'html' => string, 'warnings' => string[] ) */
    public static function toHtml( string $format, string $source ): array
    {
        $source = str_replace( array( "\r\n", "\r" ), "\n", $source );
        if ( $format === 'html' )
            return array( 'html' => $source, 'warnings' => array() );
        if ( $format === 'text' )
            return array( 'html' => self::text( $source ), 'warnings' => array() );
        if ( $format === 'markdown' )
            return self::markdown( $source );
        throw new InvalidArgumentException( "Unknown format $format" );
    }

    /** Paragraphs at blank lines, a line break at each single newline; everything escaped. */
    public static function text( string $s ): string
    {
        $out = array();
        foreach ( preg_split( "/\n\s*\n/", trim( $s ) ) as $para )
        {
            if ( trim( $para ) === '' )
                continue;
            $lines = array_map( function ( $l ) { return self::e( rtrim( $l ) ); }, explode( "\n", trim( $para ) ) );
            $out[] = '<p>' . implode( '<br />', $lines ) . '</p>';
        }
        return implode( "\n", $out );
    }

    /** @return array( 'html' => string, 'warnings' => string[] ) */
    public static function markdown( string $s ): array
    {
        $warnings = array();
        $lines = explode( "\n", $s );
        $out = array();
        $para = array();
        $list = null;          // array( 'tag' => ul|ol, 'items' => string[] )
        $quote = array();
        $n = count( $lines );
        $flushPara = function () use ( &$para, &$out, &$warnings ) {
            if ( $para )
                $out[] = '<p>' . self::inlineLines( $para, $warnings ) . '</p>';
            $para = array();
        };
        $flushList = function () use ( &$list, &$out ) {
            if ( $list )
                $out[] = '<' . $list['tag'] . '>' . implode( '', array_map( function ( $i ) { return '<li>' . $i . '</li>'; }, $list['items'] ) ) . '</' . $list['tag'] . '>';
            $list = null;
        };
        $flushQuote = function () use ( &$quote, &$out, &$warnings ) {
            if ( $quote )
            {
                $inner = self::markdown( implode( "\n", $quote ) );
                foreach ( $inner['warnings'] as $w )
                    $warnings[] = $w;
                $out[] = '<blockquote>' . $inner['html'] . '</blockquote>';
            }
            $quote = array();
        };
        for ( $i = 0; $i < $n; $i++ )
        {
            $line = $lines[$i];
            if ( preg_match( '/^\s*(```|~~~)/', $line, $m ) )
            {
                $flushPara(); $flushList(); $flushQuote();
                $code = array();
                for ( $i++; $i < $n && !preg_match( '/^\s*' . preg_quote( $m[1], '/' ) . '\s*$/', $lines[$i] ); $i++ )
                    $code[] = $lines[$i];
                $out[] = '<pre>' . self::e( implode( "\n", $code ) ) . '</pre>';
                continue;
            }
            if ( preg_match( '/^>\s?(.*)$/', $line, $m ) )
            {
                $flushPara(); $flushList();
                $quote[] = $m[1];
                continue;
            }
            $flushQuote();
            if ( trim( $line ) === '' )
            {
                $flushPara(); $flushList();
                continue;
            }
            if ( preg_match( '/^(#{1,6})\s+(.*?)\s*#*\s*$/', $line, $m ) )
            {
                $flushPara(); $flushList();
                $l = strlen( $m[1] );
                $out[] = "<h$l>" . self::inline( $m[2], $warnings ) . "</h$l>";
                continue;
            }
            if ( preg_match( '/^\s{0,3}([-*_])(\s*\1){2,}\s*$/', $line ) && !$para )
            {
                $flushList();
                $warnings[] = 'A horizontal rule has no rich text form; it became an empty paragraph';
                continue;
            }
            if ( preg_match( '/^(\s*)([-*+]|\d{1,9}[.)])\s+(.*)$/', $line, $m ) )
            {
                $flushPara();
                $tag = ctype_digit( substr( $m[2], 0, 1 ) ) ? 'ol' : 'ul';
                if ( strlen( $m[1] ) >= 2 && $list )
                    $warnings[] = 'Nested list items were put into the list around them';
                elseif ( $list && $list['tag'] !== $tag )
                    $flushList();
                if ( !$list )
                    $list = array( 'tag' => $tag, 'items' => array() );
                $list['items'][] = self::inline( $m[3], $warnings );
                continue;
            }
            if ( preg_match( '/^( {4}|\t)(.*)$/', $line, $m ) && !$para && !$list )
            {
                $code = array( $m[2] );
                while ( $i + 1 < $n && preg_match( '/^( {4}|\t)(.*)$/', $lines[$i + 1], $mm ) )
                {
                    $code[] = $mm[2];
                    $i++;
                }
                $out[] = '<pre>' . self::e( implode( "\n", $code ) ) . '</pre>';
                continue;
            }
            if ( $list )
            {
                // a lazy continuation line of the last item
                $list['items'][count( $list['items'] ) - 1] .= ' ' . self::inline( trim( $line ), $warnings );
                continue;
            }
            $para[] = $line;
        }
        $flushPara(); $flushList(); $flushQuote();
        return array( 'html' => implode( "\n", $out ), 'warnings' => array_values( array_unique( $warnings ) ) );
    }

    private static function inlineLines( array $lines, array &$warnings ): string
    {
        $parts = array();
        $last = count( $lines ) - 1;
        foreach ( $lines as $k => $l )
        {
            $hard = $k < $last && ( preg_match( '/ {2,}$/', $l ) || substr( rtrim( $l, ' ' ), -1 ) === '\\' );
            $l = trim( $l );
            if ( $hard && substr( $l, -1 ) === '\\' )
                $l = substr( $l, 0, -1 );
            $parts[] = self::inline( $l, $warnings ) . ( $k < $last ? ( $hard ? '<br />' : ' ' ) : '' );
        }
        return implode( '', $parts );
    }

    /** Inline Markdown of one line, escaped. */
    public static function inline( string $s, array &$warnings ): string
    {
        $tokens = array();
        $keep = function ( string $html ) use ( &$tokens ) {
            $tokens[] = $html;
            return "\x01" . ( count( $tokens ) - 1 ) . "\x02";
        };
        $s = str_replace( array( "\x01", "\x02" ), '', $s );
        // code spans first: nothing inside them is markup
        $s = preg_replace_callback( '/`([^`]+)`/', function ( $m ) use ( $keep ) { return $keep( '<code>' . self::e( $m[1] ) . '</code>' ); }, $s );
        $s = preg_replace_callback( '/!\[([^\]]*)\]\(([^)\s]+)[^)]*\)/', function ( $m ) use ( $keep, &$warnings ) {
            $warnings[] = 'Images are not converted; the alternative text was kept';
            return $keep( self::e( $m[1] ) );
        }, $s );
        $s = preg_replace_callback( '/\[([^\]]+)\]\(([^)\s]+)(?:\s+"[^"]*")?\)/', function ( $m ) use ( $keep, &$warnings ) {
            $url = $m[2];
            if ( !preg_match( '#^(https?://|mailto:|/|\#)#i', $url ) )
            {
                $warnings[] = "The link target '" . substr( $url, 0, 80 ) . "' is not http, https, mailto or a path; its text was kept without the link";
                return $keep( self::e( $m[1] ) );
            }
            return $keep( '<a href="' . self::e( $url ) . '">' . self::e( $m[1] ) . '</a>' );
        }, $s );
        if ( preg_match( '/<[a-zA-Z\/!][^>]*>/', $s ) )
            $warnings[] = 'HTML inside Markdown is kept as text; use the format html for markup';
        $s = self::e( $s );
        $s = preg_replace( '/(\*\*|__)(?=\S)(.+?)(?<=\S)\1/', '<strong>$2</strong>', $s );
        $s = preg_replace( '/(?<![\w*])\*(?=\S)(.+?)(?<=\S)\*(?!\*)/', '<em>$1</em>', $s );
        $s = preg_replace( '/(?<![\w_])_(?=\S)(.+?)(?<=\S)_(?![\w_])/', '<em>$1</em>', $s );
        return preg_replace_callback( "/\x01(\d+)\x02/", function ( $m ) use ( $tokens ) { return $tokens[(int)$m[1]]; }, $s );
    }

    public static function e( string $s ): string
    {
        return htmlspecialchars( $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
    }
}
