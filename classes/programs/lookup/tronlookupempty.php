<?php
/**
 * @copyright Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package tron
 */

/** When a stored meta title counts as empty. Pure. */
final class tronLookupEmpty
{
    /**
     * Text fields: empty after trimming. Metadata datatypes that store XML (xrowmetadata and the like): the title
     * element is missing or empty. ezxmltext: no text in the XML.
     */
    public static function metaTitle( string $datatype, ?string $stored ): bool
    {
        $s = trim( (string)$stored );
        if ( $s === '' )
            return true;
        if ( $datatype === 'ezxmltext' )
            return trim( html_entity_decode( strip_tags( $s ), ENT_QUOTES, 'UTF-8' ) ) === '';
        if ( $s[0] === '<' )
        {
            if ( preg_match( '#<(?:[a-z0-9_-]+:)?title\b[^>]*>(.*?)</(?:[a-z0-9_-]+:)?title>#is', $s, $m ) )
                return trim( html_entity_decode( strip_tags( $m[1] ), ENT_QUOTES, 'UTF-8' ) ) === '';
            if ( preg_match( '#<(?:[a-z0-9_-]+:)?title\b[^>]*/>#i', $s ) || stripos( $s, 'title' ) === false )
                return true;
            return false;
        }
        return false;
    }
}
