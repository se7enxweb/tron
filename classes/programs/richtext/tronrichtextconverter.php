<?php
/**
 * @copyright Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package tron
 */

/**
 * Turns HTML into the stored XML of a rich text field: the installation's own input parser
 * (tronRichTextKernelConverter), or a stand-in in tests (tronRichTextArrayConverter).
 */
interface tronRichTextConverter
{
    public function available(): bool;

    public function reason(): string;

    /** The datatypes this converter writes, e.g. array( 'ezxmltext' ). */
    public function targets(): array;

    /** The parser used, for the answer (e.g. "eZOEInputParser"). */
    public function parser(): string;

    /**
     * HTML as the target's stored XML.
     * $store false: nothing may be written (links found are reported as unregistered instead of being registered).
     * @return array( 'xml' => string, 'warnings' => string[], 'links' => string[] )
     */
    public function htmlToXml( string $html, string $target, bool $store ): array;
}
