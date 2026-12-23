<?php
/**
 * @copyright Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package tron
 */

/**
 * A named endpoint: one MCP server address that offers a chosen set of programs (and, finer, tools) for one kind of
 * work, e.g. /tron/mcp/editor for editors and /tron/mcp/ops for operations. Declared in tron.ini:
 *
 *   [Endpoint_editor]
 *   Enabled=enabled
 *   Title=Exponential editor
 *   Instructions=You help editors find, read and improve content.
 *   Path=tron/mcp/editor          the address; another path is served through a URL alias (tron.php endpoint:alias)
 *   Policy=tron/use               the module/function a user needs to use the endpoint (besides tron/use)
 *   Programs[]=content            the programs offered ("tron", the core, always is)
 *   Tools[]                       optional, finer: a program with a tool listed here offers only its listed tools
 *
 * The endpoint narrows what a caller sees and may call, exactly like a token's scopes, and both apply: a tool is
 * offered when the token's scope and the endpoint both cover it, and the user's policies allow it. Resources and
 * prompts follow their program's membership. The default endpoint, /tron/mcp, has no group and offers everything.
 * A program the endpoint names that is not loaded here is skipped, and status() says so.
 */
final class tronEndpoint
{
    const ID_PATTERN = '/^[a-z][a-z0-9_]{0,31}$/';

    /** @var string */ public $id;
    /** @var bool */ public $enabled;
    /** @var string */ public $title;
    /** @var string */ public $instructions;
    /** @var string the address without a leading slash */ public $path;
    /** @var string[] module, function */ public $policy;
    /** @var string[] */ public $programs;
    /** @var string[] tools that narrow their program to the listed ones (a program with none listed offers all) */ public $tools;

    private function __construct()
    {
    }

    /** @throws InvalidArgumentException for a group that cannot be an endpoint */
    public static function fromGroup( string $id, array $g ): self
    {
        if ( !preg_match( self::ID_PATTERN, $id ) )
            throw new InvalidArgumentException( "Endpoint id '$id' must match " . self::ID_PATTERN );
        $e = new self();
        $e->id = $id;
        $e->enabled = in_array( strtolower( trim( (string)( $g['Enabled'] ?? 'disabled' ) ) ), array( 'enabled', 'true' ), true );
        $e->title = trim( (string)( $g['Title'] ?? '' ) );
        $e->instructions = trim( (string)( $g['Instructions'] ?? '' ) );
        $path = trim( (string)( $g['Path'] ?? '' ), " /" );
        $e->path = $path !== '' ? $path : 'tron/mcp/' . $id;
        if ( !preg_match( '#^[A-Za-z0-9_.~-]+(/[A-Za-z0-9_.~-]+)*$#', $e->path ) || preg_match( '#(^|/)\.{1,2}(/|$)#', $e->path ) )
            throw new InvalidArgumentException( "Endpoint '$id': Path '{$e->path}' is not a plain path" );
        $policy = trim( (string)( $g['Policy'] ?? '' ) );
        $parts = $policy === '' ? array( 'tron', 'use' ) : explode( '/', $policy );
        if ( count( $parts ) !== 2 || $parts[0] === '' || $parts[1] === '' )
            throw new InvalidArgumentException( "Endpoint '$id': Policy must be module/function, not '$policy'" );
        $e->policy = $parts;
        $e->programs = self::names( $g['Programs'] ?? array() );
        $e->tools = self::names( $g['Tools'] ?? array() );
        return $e;
    }

    /**
     * Every endpoint the settings declare, by id; a group that cannot be one is left out with its reason in $errors.
     * @return array<string,tronEndpoint>
     */
    public static function all( array $settings, ?array &$errors = null ): array
    {
        $errors = array();
        $out = array();
        foreach ( $settings as $group => $values )
        {
            if ( strpos( (string)$group, 'Endpoint_' ) !== 0 || !is_array( $values ) )
                continue;
            $id = substr( (string)$group, 9 );
            try
            {
                $out[$id] = self::fromGroup( $id, $values );
            }
            catch ( InvalidArgumentException $e )
            {
                $errors[$id] = $e->getMessage();
            }
        }
        ksort( $out );
        return $out;
    }

    /** The enabled endpoint $id, or null (unknown, disabled or broken: the address answers 404). */
    public static function find( array $settings, string $id ): ?self
    {
        if ( !preg_match( self::ID_PATTERN, $id ) )
            return null;
        $all = self::all( $settings );
        return isset( $all[$id] ) && $all[$id]->enabled ? $all[$id] : null;
    }

    /** Whether the endpoint offers the program, and with $tool that tool of it. The core program is always there. */
    public function covers( string $program, ?string $tool = null ): bool
    {
        if ( $program === 'tron' )
            return true;
        if ( !in_array( $program, $this->programs, true ) )
            return false;
        if ( $tool === null || in_array( $tool, $this->tools, true ) )
            return true;
        // Tools[] narrows only the programs it names a tool of: the others offer every tool
        foreach ( $this->tools as $t )
        {
            if ( strpos( $t, $program . '_' ) === 0 )
                return false;
        }
        return true;
    }

    /**
     * What the endpoint offers on this installation: the programs it names that are loaded, those it skips (with the
     * reason), the tools it names that do not exist.
     *
     * @param array $programs the loader's status rows (name, state, reason)
     * @param array<string,string> $tools the registered tools, name => program
     */
    public function status( array $programs, array $tools ): array
    {
        $states = array();
        foreach ( $programs as $row )
            $states[(string)$row['name']] = $row;
        $loaded = array();
        $skipped = array();
        foreach ( $this->programs as $p )
        {
            $state = isset( $states[$p] ) ? (string)$states[$p]['state'] : '';
            if ( $state === 'loaded' )
                $loaded[] = $p;
            else
                $skipped[$p] = $state === '' ? 'not installed here' : $state . ( ( $states[$p]['reason'] ?? '' ) !== '' ? ': ' . $states[$p]['reason'] : '' );
        }
        $offered = 0;
        foreach ( $tools as $n => $program )
        {
            if ( $program !== 'tron' && $this->covers( (string)$program, (string)$n ) )
                $offered++;
        }
        $unknownTools = array_values( array_diff( $this->tools, array_keys( $tools ) ) );
        return array( 'id' => $this->id, 'enabled' => $this->enabled, 'path' => '/' . $this->path, 'title' => $this->title,
                      'policy' => implode( '/', $this->policy ), 'programs' => $loaded, 'skipped' => $skipped,
                      'tools' => $offered, 'unknown_tools' => $unknownTools );
    }

    /** The default endpoint's row for the same lists: everything, at /tron/mcp. */
    public static function defaultStatus( array $programs, array $tools ): array
    {
        $loaded = array();
        foreach ( $programs as $row )
            if ( $row['state'] === 'loaded' && $row['name'] !== 'tron' )
                $loaded[] = (string)$row['name'];
        return array( 'id' => '', 'enabled' => true, 'path' => '/tron/mcp', 'title' => '', 'policy' => 'tron/use', 'programs' => $loaded,
                      'skipped' => array(), 'tools' => count( array_filter( $tools, function ( $p ) { return $p !== 'tron'; } ) ),
                      'unknown_tools' => array() );
    }

    /** @return string[] */
    private static function names( $list ): array
    {
        $out = array();
        foreach ( (array)$list as $n )
        {
            $n = trim( (string)$n );
            if ( $n !== '' && !in_array( $n, $out, true ) )
                $out[] = $n;
        }
        return $out;
    }
}
