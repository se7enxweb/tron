<?php
/**
 * @copyright Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package tron
 */

/**
 * Field values as an agent gives them, turned into the string form the kernel's datatypes read (fromString()).
 * Pure: refusals are tronToolErrors naming the field and what it takes.
 *
 *   ezstring, eztext        text (ezstring: one line, at most 255 characters)
 *   ezxmltext               plain text, or {"format": "text|markdown|html|xml", "text": "..."}; converted by the
 *                           installation's rich text parser (richtext_convert)
 *   ezinteger, ezfloat      numbers;  ezboolean: true/false/1/0
 *   ezdate, ezdatetime      a Unix timestamp, or ISO 8601 ("2026-12-24", "2026-12-24T18:00:00+01:00"); null clears
 *   ezurl                   "https://..." or {"url": "...", "text": "..."}: http, https, mailto, ftp or a path
 *   ezemail                 an e-mail address, "" clears
 *   ezkeyword               a list of keywords, or one comma-separated string
 *   ezselection             option names (a list for a multiple selection), as the class defines them
 *   ezobjectrelation        an object id, null clears;  ezobjectrelationlist: a list of object ids
 */
final class tronContentValues
{
    /**
     * @param array $attr array( type, options, multiple ) of the field
     * @param callable $objectOk function ( int $objectId ): bool, whether a related object exists and may be read
     * @return array( 'value' => string, 'convert' => array( format, text )|null )
     */
    public static function normalise( string $identifier, array $attr, $value, callable $objectOk, ?callable $xml = null ): array
    {
        $type = (string)$attr['type'];
        switch ( $type )
        {
            case 'ezxmltext':
                return self::xml( $identifier, $value, $xml );
            case 'ezdate':
            case 'ezdatetime':
                return array( 'value' => self::time( $identifier, $value, $type === 'ezdate' ), 'convert' => null );
            case 'ezurl':
                return array( 'value' => self::url( $identifier, $value ), 'convert' => null );
            case 'ezemail':
                $s = self::scalarText( $identifier, $value );
                $s = trim( $s );
                if ( $s !== '' && ( filter_var( $s, FILTER_VALIDATE_EMAIL ) === false || strlen( $s ) > 254 ) )
                    throw new tronToolError( "'$identifier' is an e-mail address field: give a valid address, or \"\" to clear it" );
                return array( 'value' => $s, 'convert' => null );
            case 'ezkeyword':
                $list = is_array( $value ) ? $value : ( $value === null ? array() : explode( ',', self::scalarText( $identifier, $value ) ) );
                $out = array();
                foreach ( $list as $k )
                {
                    if ( !is_scalar( $k ) )
                        throw new tronToolError( "'$identifier' takes keywords: a list of strings" );
                    $k = trim( (string)$k );
                    if ( $k === '' )
                        continue;
                    if ( strpos( $k, ',' ) !== false || strlen( $k ) > 255 )
                        throw new tronToolError( "'$identifier': a keyword holds no comma and at most 255 characters" );
                    if ( !in_array( $k, $out, true ) )
                        $out[] = $k;
                }
                return array( 'value' => implode( ', ', $out ), 'convert' => null );
            case 'ezselection':
                return array( 'value' => self::selection( $identifier, $attr, $value ), 'convert' => null );
            case 'ezobjectrelation':
                if ( $value === null || $value === '' )
                    return array( 'value' => '', 'convert' => null );
                return array( 'value' => (string)self::objectId( $identifier, $value, $objectOk ), 'convert' => null );
            case 'ezobjectrelationlist':
                if ( $value === null )
                    $value = array();
                if ( !is_array( $value ) )
                    $value = array( $value );
                if ( count( $value ) > 500 )
                    throw new tronToolError( "'$identifier': at most 500 related objects" );
                $ids = array();
                foreach ( $value as $v )
                {
                    $id = self::objectId( $identifier, $v, $objectOk );
                    if ( !in_array( $id, $ids, true ) )
                        $ids[] = $id;
                }
                return array( 'value' => implode( '-', $ids ), 'convert' => null );
        }
        return array( 'value' => self::simple( $type, $value, $identifier ), 'convert' => null );
    }

    /** ezstring, eztext, ezinteger, ezfloat, ezboolean (and content_node_update's types). */
    public static function simple( string $type, $value, string $identifier ): string
    {
        if ( is_array( $value ) || is_object( $value ) || $value === null )
            throw new tronToolError( "The value of '$identifier' must be a string, a number or a boolean" );
        switch ( $type )
        {
            case 'ezboolean':
                if ( is_bool( $value ) )
                    return $value ? '1' : '0';
                if ( in_array( (string)$value, array( '0', '1' ), true ) )
                    return (string)$value;
                throw new tronToolError( "'$identifier' is a checkbox: give true, false, 1 or 0" );
            case 'ezinteger':
                if ( is_int( $value ) || ( is_string( $value ) && preg_match( '/^-?\d{1,18}$/', $value ) ) )
                    return (string)(int)$value;
                throw new tronToolError( "'$identifier' is an integer" );
            case 'ezfloat':
                if ( is_int( $value ) || is_float( $value ) || ( is_string( $value ) && is_numeric( $value ) ) )
                {
                    $f = (float)$value;
                    if ( !is_finite( $f ) )
                        throw new tronToolError( "'$identifier' is a finite number" );
                    return (string)$f;
                }
                throw new tronToolError( "'$identifier' is a number" );
        }
        $s = is_bool( $value ) ? ( $value ? '1' : '0' ) : (string)$value;
        self::checkText( $identifier, $s );
        if ( $type === 'ezstring' && ( strpos( $s, "\n" ) !== false || ( function_exists( 'mb_strlen' ) ? mb_strlen( $s, 'UTF-8' ) : strlen( $s ) ) > 255 ) )
            throw new tronToolError( "'$identifier' is a text line: one line, at most 255 characters" );
        return $s;
    }

    private static function scalarText( string $identifier, $value ): string
    {
        if ( $value === null )
            return '';
        if ( !is_scalar( $value ) || is_bool( $value ) )
            throw new tronToolError( "The value of '$identifier' must be a string" );
        $s = (string)$value;
        self::checkText( $identifier, $s );
        return $s;
    }

    private static function checkText( string $identifier, string $s ): void
    {
        if ( strlen( $s ) > 65000 )
            throw new tronToolError( "'$identifier' is longer than 65000 bytes" );
        if ( function_exists( 'mb_check_encoding' ) && !mb_check_encoding( $s, 'UTF-8' ) )
            throw new tronToolError( "'$identifier' is not valid UTF-8" );
    }

    private static function xml( string $identifier, $value, ?callable $xml ): array
    {
        if ( is_string( $value ) )
            $value = array( 'format' => 'text', 'text' => $value );
        if ( !is_array( $value ) || !isset( $value['text'] ) || !is_string( $value['text'] ) || array_diff( array_keys( $value ), array( 'format', 'text' ) ) )
            throw new tronToolError( "'$identifier' is a rich text field: give text, or {\"format\": \"text|markdown|html|xml\", \"text\": \"...\"}" );
        $format = isset( $value['format'] ) && is_string( $value['format'] ) ? $value['format'] : 'text';
        $text = $value['text'];
        if ( strlen( $text ) > tronRichTextProgram::MAX_BYTES )
            throw new tronToolError( "'$identifier' is longer than " . tronRichTextProgram::MAX_BYTES . ' bytes' );
        if ( $format === 'xml' )
        {
            $doc = new DOMDocument();
            $prev = libxml_use_internal_errors( true );
            $ok = $text !== '' && $doc->loadXML( $text, LIBXML_NONET );
            libxml_clear_errors();
            libxml_use_internal_errors( $prev );
            if ( !$ok || !$doc->documentElement || $doc->documentElement->nodeName !== 'section' )
                throw new tronToolError( "'$identifier': the xml format takes the stored XML, a <section> document (richtext_convert makes one)" );
            return array( 'value' => $text, 'convert' => null );
        }
        if ( !in_array( $format, tronRichTextMarkup::FORMATS, true ) )
            throw new tronToolError( "'$identifier': format must be text, markdown, html or xml" );
        if ( $xml === null )
            throw new tronToolError( "'$identifier' is a rich text field, and there is no rich text converter here: give the format xml" );
        return array( 'value' => (string)call_user_func( $xml, $format, $text, false ), 'convert' => array( $format, $text ) );
    }

    private static function time( string $identifier, $value, bool $dateOnly ): string
    {
        if ( $value === null || $value === '' )
            return '';
        if ( is_int( $value ) || ( is_string( $value ) && preg_match( '/^-?\d{1,12}$/', $value ) ) )
            return (string)(int)$value;
        if ( is_string( $value ) && preg_match( '/^\d{4}-\d{2}-\d{2}([T ]\d{2}:\d{2}(:\d{2})?(\.\d+)?(Z|[+-]\d{2}:?\d{2})?)?$/', $value ) )
        {
            try
            {
                $d = new DateTime( $value );
            }
            catch ( Exception $e )
            {
                $d = null;
            }
            $parts = explode( '-', substr( $value, 0, 10 ) );
            if ( $d && checkdate( (int)$parts[1], (int)$parts[2], (int)$parts[0] ) )
            {
                if ( $dateOnly )
                    $d->setTime( 0, 0, 0 );
                return (string)$d->getTimestamp();
            }
        }
        throw new tronToolError( "'$identifier' is a " . ( $dateOnly ? 'date' : 'date and time' ) . ': give a Unix timestamp or ISO 8601 ("2026-12-24" or "2026-12-24T18:00:00+01:00"), or null to clear it' );
    }

    private static function url( string $identifier, $value ): string
    {
        $text = '';
        if ( is_array( $value ) )
        {
            if ( !isset( $value['url'] ) || !is_string( $value['url'] ) || array_diff( array_keys( $value ), array( 'url', 'text' ) )
                 || ( isset( $value['text'] ) && !is_string( $value['text'] ) ) )
                throw new tronToolError( "'$identifier' is a link field: give the address, or {\"url\": \"...\", \"text\": \"...\"}" );
            $text = (string)( $value['text'] ?? '' );
            $value = $value['url'];
        }
        $url = trim( self::scalarText( $identifier, $value ) );
        if ( $url === '' && $text === '' )
            return '';
        if ( strpos( $url, '|' ) !== false || preg_match( '/[\x00-\x20\x7F]/', $url ) || strlen( $url ) > 2000
             || !preg_match( '#^(https?://[^/\s]+|mailto:[^\s]+|ftp://[^/\s]+|/)#i', $url ) )
            throw new tronToolError( "'$identifier': the address must be http, https, mailto, ftp or a path starting with /, without spaces or |" );
        if ( strpos( $text, "\n" ) !== false || strlen( $text ) > 255 )
            throw new tronToolError( "'$identifier': the link text is one line of at most 255 characters" );
        return $text === '' ? $url : $url . '|' . $text;
    }

    private static function selection( string $identifier, array $attr, $value ): string
    {
        $options = array_map( 'strval', (array)( $attr['options'] ?? array() ) );
        $list = $value === null || $value === '' ? array() : ( is_array( $value ) ? $value : array( $value ) );
        $out = array();
        foreach ( $list as $v )
        {
            if ( !is_scalar( $v ) || is_bool( $v ) || !in_array( (string)$v, $options, true ) )
                throw new tronToolError( "'$identifier' is a selection: give option names", array( 'options' => $options ) );
            if ( !in_array( (string)$v, $out, true ) )
                $out[] = (string)$v;
        }
        if ( count( $out ) > 1 && empty( $attr['multiple'] ) )
            throw new tronToolError( "'$identifier' takes one option" );
        // the order of the class, as the edit form stores it
        $ordered = array_values( array_filter( $options, function ( $o ) use ( $out ) { return in_array( $o, $out, true ); } ) );
        return implode( '|', $ordered );
    }

    private static function objectId( string $identifier, $v, callable $objectOk ): int
    {
        if ( !( is_int( $v ) && $v > 0 ) && !( is_string( $v ) && preg_match( '/^[1-9]\d{0,9}$/', $v ) ) )
            throw new tronToolError( "'$identifier' takes object ids (positive integers)" );
        $id = (int)$v;
        if ( !call_user_func( $objectOk, $id ) )
            throw new tronToolError( "'$identifier': there is no object $id" );
        return $id;
    }
}
