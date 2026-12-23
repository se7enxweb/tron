<?php
/**
 * @copyright Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package tron
 */

/**
 * A typed handler: a tool whose handler takes its arguments as PHP parameters instead of one array.
 *
 *   tronTool::define( array(
 *       'name' => 'content_node_peek',
 *       'description' => 'One node, briefly.',
 *       'policy' => array( 'content', 'read' ),
 *       'handler' =>
 *           /**
 *            * @param int    $node_id The node to read
 *            * @param string $language A locale such as eng-GB; empty: the node's main language
 *            * @param bool   $hidden  Include hidden attributes
 *            *\/
 *           function ( int $node_id, string $language = '', bool $hidden = false, ?tronCallContext $ctx = null ) { ... },
 *   ) );
 *
 * Without an inputSchema the schema is derived from the signature by reflection: int -> integer, float -> number,
 * string, bool -> boolean, array -> array (items from a docblock type such as int[] or string[]), a backed enum ->
 * its values as an enum list (PHP 8.1 and later; the argument reaches the handler as the enum case), a nullable type
 * also accepts null; a parameter without a default is required, a default becomes the schema's default; the
 * description of each property is the text after "@param type $name" in the docblock, and the docblock's first
 * paragraph is the tool's description when the declaration has none. A parameter typed tronCallContext receives the
 * call context. Anything the reflection cannot express (an untyped parameter, a union, an object other than an
 * enum) makes the declaration fail with the request for a hand-written inputSchema, which always wins over the
 * derived one when both are there.
 *
 * Every line here parses on PHP 7.4; enums are only looked at where PHP has them (8.1).
 */
final class tronToolSignature
{
    /** @var ReflectionFunctionAbstract */ private $fn;
    /** @var array<string,array> name => array( 'type' => string, 'nullable' => bool, 'optional' => bool, 'default' => mixed, 'enum' => class|null, 'context' => bool ) */
    private $params = array();
    /** @var array<string,array> name => array( 'type' => docblock type, 'text' => description ) */
    private $doc = array();
    /** @var string */ private $summary = '';

    private function __construct( ReflectionFunctionAbstract $fn )
    {
        $this->fn = $fn;
    }

    public static function reflect( callable $handler ): ReflectionFunctionAbstract
    {
        if ( is_array( $handler ) )
            return new ReflectionMethod( $handler[0], $handler[1] );
        if ( is_string( $handler ) && strpos( $handler, '::' ) !== false )
            return new ReflectionMethod( $handler );
        if ( is_object( $handler ) && !( $handler instanceof Closure ) )
            return new ReflectionMethod( $handler, '__invoke' );
        return new ReflectionFunction( Closure::fromCallable( $handler ) );
    }

    /**
     * Whether the handler is typed: the classic handler is function ( array $args, tronCallContext $ctx ) (or takes
     * nothing, or an untyped first parameter); a typed one names its arguments. $explicit (the declaration's 'typed')
     * decides when given.
     */
    public static function isTyped( callable $handler, $explicit = null ): bool
    {
        if ( $explicit !== null )
            return (bool)$explicit;
        $params = self::reflect( $handler )->getParameters();
        if ( !$params )
            return false;
        $type = $params[0]->getType();
        if ( $type === null || !( $type instanceof ReflectionNamedType ) )
            return false;
        $name = $type->getName();
        return $name !== 'array' && $name !== 'tronCallContext';
    }

    /** @throws InvalidArgumentException naming what reflection could not express */
    public static function of( callable $handler, string $tool ): self
    {
        $s = new self( self::reflect( $handler ) );
        $s->readDoc();
        foreach ( $s->fn->getParameters() as $p )
        {
            $name = $p->getName();
            $type = $p->getType();
            if ( $type === null )
                throw new InvalidArgumentException( "Tool '$tool': the parameter \$$name has no type; type it or give an inputSchema" );
            if ( !( $type instanceof ReflectionNamedType ) )
                throw new InvalidArgumentException( "Tool '$tool': the parameter \$$name has a union or intersection type; give an inputSchema" );
            if ( $p->isVariadic() )
                throw new InvalidArgumentException( "Tool '$tool': the parameter \$$name is variadic; give an inputSchema" );
            $tn = $type->getName();
            $row = array( 'type' => $tn, 'nullable' => $type->allowsNull(), 'optional' => $p->isDefaultValueAvailable(),
                          'default' => null, 'enum' => null, 'context' => false );
            if ( $row['optional'] )
                $row['default'] = $p->getDefaultValue();
            if ( $tn === 'tronCallContext' )
                $row['context'] = true;
            else if ( !in_array( $tn, array( 'int', 'float', 'string', 'bool', 'array' ), true ) )
            {
                if ( !self::isBackedEnum( $tn ) )
                    throw new InvalidArgumentException( "Tool '$tool': the parameter \$$name is a $tn, which has no JSON schema; give an inputSchema" );
                $row['enum'] = $tn;
            }
            if ( !$row['context'] && !preg_match( '/^[a-z][a-zA-Z0-9_]{0,63}$/', $name ) )
                throw new InvalidArgumentException( "Tool '$tool': the argument name \$$name is not a plain identifier" );
            $s->params[$name] = $row;
        }
        return $s;
    }

    /** The docblock's first paragraph, for a tool declared without a description. */
    public function summary(): string
    {
        return $this->summary;
    }

    /** The derived input schema. */
    public function inputSchema(): array
    {
        $props = array();
        $required = array();
        foreach ( $this->params as $name => $p )
        {
            if ( $p['context'] )
                continue;
            $prop = $this->propertyType( $name, $p );
            if ( isset( $this->doc[$name] ) && $this->doc[$name]['text'] !== '' )
                $prop['description'] = $this->doc[$name]['text'];
            if ( $p['optional'] )
            {
                $default = $p['default'];
                if ( $p['enum'] !== null && is_object( $default ) )
                    $default = $default->value;
                if ( $default !== null || $p['nullable'] )
                    $prop['default'] = $default;
            }
            else if ( !$p['nullable'] )
                $required[] = $name;
            $props[$name] = $prop;
        }
        $schema = array( 'type' => 'object', 'properties' => $props, 'additionalProperties' => false );
        if ( $required )
            $schema['required'] = $required;
        return $schema;
    }

    /** The classic handler around the typed one: function ( array $args, tronCallContext $ctx ). */
    public function adapter( callable $handler ): Closure
    {
        $params = $this->params;
        return function ( array $args, tronCallContext $ctx ) use ( $handler, $params ) {
            $call = array();
            foreach ( $params as $name => $p )
            {
                if ( $p['context'] )
                {
                    $call[] = $ctx;
                    continue;
                }
                if ( !array_key_exists( $name, $args ) )
                {
                    if ( $p['optional'] )
                        $call[] = $p['default'];
                    else if ( $p['nullable'] )
                        $call[] = null;
                    else
                        throw new tronToolError( "The argument $name is required" );
                    continue;
                }
                $v = $args[$name];
                if ( $v !== null )
                {
                    if ( $p['enum'] !== null )
                        $v = call_user_func( array( $p['enum'], 'from' ), $v );
                    else if ( $p['type'] === 'float' && is_int( $v ) )
                        $v = (float)$v;
                    else if ( $p['type'] === 'int' && is_float( $v ) && floor( $v ) === $v )
                        $v = (int)$v;
                }
                $call[] = $v;
            }
            return call_user_func_array( $handler, $call );
        };
    }

    private function propertyType( string $name, array $p ): array
    {
        $map = array( 'int' => 'integer', 'float' => 'number', 'string' => 'string', 'bool' => 'boolean', 'array' => 'array' );
        if ( $p['enum'] !== null )
        {
            $values = array();
            foreach ( call_user_func( array( $p['enum'], 'cases' ) ) as $case )
                $values[] = $case->value;
            $jsonType = $values && is_int( $values[0] ) ? 'integer' : 'string';
            $prop = array( 'type' => $p['nullable'] ? array( $jsonType, 'null' ) : $jsonType, 'enum' => $p['nullable'] ? array_merge( $values, array( null ) ) : $values );
            return $prop;
        }
        $t = $map[$p['type']];
        $prop = array( 'type' => $p['nullable'] ? array( $t, 'null' ) : $t );
        if ( $t === 'array' && isset( $this->doc[$name] ) )
        {
            $item = self::itemType( $this->doc[$name]['type'] );
            if ( $item !== null )
                $prop['items'] = array( 'type' => $item );
        }
        return $prop;
    }

    /** int[], string[], array<int>, list<string>, array<int,string> -> the JSON type of the items, or null. */
    private static function itemType( string $doc ): ?string
    {
        $map = array( 'int' => 'integer', 'integer' => 'integer', 'float' => 'number', 'string' => 'string', 'bool' => 'boolean', 'boolean' => 'boolean' );
        $doc = strtolower( trim( $doc ) );
        if ( preg_match( '/^(\w+)\[\]$/', $doc, $m ) && isset( $map[$m[1]] ) )
            return $map[$m[1]];
        if ( preg_match( '/^(?:array|list)<(?:\s*int\s*,)?\s*(\w+)\s*>$/', $doc, $m ) && isset( $map[$m[1]] ) )
            return $map[$m[1]];
        return null;
    }

    private static function isBackedEnum( string $class ): bool
    {
        if ( !function_exists( 'enum_exists' ) || !enum_exists( $class ) )
            return false;
        return is_subclass_of( $class, 'BackedEnum' );
    }

    private function readDoc(): void
    {
        $doc = $this->fn->getDocComment();
        if ( !is_string( $doc ) || $doc === '' )
            return;
        $lines = array();
        foreach ( preg_split( '/\R/', $doc ) as $line )
        {
            $line = preg_replace( '#^\s*/\*\*\s?|\s*\*/\s*$|^\s*\*\s?#', '', $line );
            $lines[] = rtrim( (string)$line );
        }
        $summary = array();
        $current = null;
        $inSummary = true;
        foreach ( $lines as $line )
        {
            $t = trim( $line );
            if ( $t !== '' && $t[0] === '@' )
            {
                $inSummary = false;
                $current = null;
                if ( preg_match( '/^@param\s+(\S+)\s+\$(\w+)\s*(.*)$/', $t, $m ) )
                {
                    $this->doc[$m[2]] = array( 'type' => $m[1], 'text' => trim( $m[3] ) );
                    $current = $m[2];
                }
                continue;
            }
            if ( $current !== null )
            {
                if ( $t !== '' )
                    $this->doc[$current]['text'] = trim( $this->doc[$current]['text'] . ' ' . $t );
                continue;
            }
            if ( $inSummary )
            {
                if ( $t === '' && $summary )
                    $inSummary = false;
                else if ( $t !== '' )
                    $summary[] = $t;
            }
        }
        $this->summary = implode( ' ', $summary );
    }
}
