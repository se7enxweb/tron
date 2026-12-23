<?php
/**
 * @copyright Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package tron
 */

/**
 * Classes in an array, for tests: id => array( 'defined' => class|null, 'draft' => class|null, 'objects' => n ),
 * the class shape of tronClassEditSource. publish() records the object data a removal deletes in $deleted.
 */
final class tronClassEditArraySource implements tronClassEditSource
{
    /** @var array */ public $classes = array();
    /** @var array field data deleted by publishing: "class.field" => objects */ public $deleted = array();
    /** @var array */ private $groups;
    /** @var callable */ private $clock;
    /** @var int */ private $next = 100;

    public function __construct( array $classes, array $groups = array( array( 'id' => 1, 'name' => 'Content' ), array( 'id' => 2, 'name' => 'Users' ) ), ?callable $clock = null )
    {
        $this->classes = $classes;
        $this->groups = $groups;
        $this->clock = $clock ?: function () { return time(); };
    }

    public function available(): bool
    {
        return true;
    }

    public function reason(): string
    {
        return '';
    }

    public function find( string $ref ): ?array
    {
        foreach ( $this->classes as $id => $c )
        {
            $x = $c['draft'] ?? $c['defined'];
            if ( (string)$id === $ref || ( $c['defined']['identifier'] ?? null ) === $ref || ( $c['draft']['identifier'] ?? null ) === $ref )
                return array( 'id' => (int)$id, 'identifier' => (string)$x['identifier'], 'defined' => $c['defined'] ?? null, 'draft' => $c['draft'] ?? null );
        }
        return null;
    }

    public function groups(): array
    {
        return $this->groups;
    }

    public function datatypes(): array
    {
        return array( 'ezstring', 'eztext', 'ezxmltext', 'ezinteger', 'ezfloat', 'ezboolean', 'ezdate', 'ezdatetime', 'ezurl', 'ezemail',
                      'ezkeyword', 'ezselection', 'ezobjectrelation', 'ezobjectrelationlist', 'ezimage' );
    }

    public function languages(): array
    {
        return array( 'eng-GB', 'ger-DE' );
    }

    public function objectCount( int $classId ): int
    {
        return (int)( $this->classes[$classId]['objects'] ?? 0 );
    }

    public function lockTimeout(): int
    {
        return 3600;
    }

    public function identifierTaken( string $identifier, int $exceptId ): bool
    {
        foreach ( $this->classes as $id => $c )
            if ( (int)$id !== $exceptId && ( $c['defined']['identifier'] ?? null ) === $identifier )
                return true;
        return false;
    }

    public function create( array $s, int $userId ): array
    {
        $id = $this->next++;
        $this->classes[$id] = array( 'defined' => null, 'objects' => 0, 'draft' => array(
            'id' => $id, 'identifier' => $s['identifier'], 'name' => $s['name'], 'groups' => array( $s['group_name'] ),
            'is_container' => $s['is_container'], 'always_available' => $s['always_available'], 'object_name_pattern' => $s['object_name_pattern'],
            'url_alias_pattern' => $s['url_alias_pattern'], 'modifier_id' => $userId, 'modified' => $this->now(), 'attributes' => array() ) );
        return $this->classes[$id]['draft'];
    }

    public function draftFrom( int $classId, int $userId ): array
    {
        $d = $this->classes[$classId]['defined'];
        $d['modifier_id'] = $userId;
        $d['modified'] = $this->now();
        return $this->classes[$classId]['draft'] = $d;
    }

    public function addField( int $classId, array $f, string $language, int $userId ): array
    {
        $d = &$this->classes[$classId]['draft'];
        $attr = array( 'id' => $this->next++, 'identifier' => $f['identifier'], 'name' => $f['name'], 'datatype' => $f['datatype'],
                       'required' => (bool)( $f['required'] ?? false ), 'searchable' => (bool)( $f['searchable'] ?? true ),
                       'translatable' => (bool)( $f['translatable'] ?? true ), 'information_collector' => (bool)( $f['information_collector'] ?? false ),
                       'category' => (string)( $f['category'] ?? '' ), 'description' => (string)( $f['description'] ?? '' ), 'placement' => 0 );
        $pos = isset( $f['position'] ) ? max( 1, min( (int)$f['position'], count( $d['attributes'] ) + 1 ) ) : count( $d['attributes'] ) + 1;
        array_splice( $d['attributes'], $pos - 1, 0, array( $attr ) );
        return $this->touch( $classId, $userId );
    }

    public function updateField( int $classId, string $identifier, array $changes, string $language, int $userId ): array
    {
        $d = &$this->classes[$classId]['draft'];
        foreach ( $d['attributes'] as $i => $x )
            if ( $x['identifier'] === $identifier )
            {
                foreach ( $changes as $k => $v )
                    if ( $k !== 'position' )
                        $d['attributes'][$i][$k] = $v;
                if ( isset( $changes['position'] ) )
                {
                    $moved = array_splice( $d['attributes'], $i, 1 );
                    $pos = max( 1, min( (int)$changes['position'], count( $d['attributes'] ) + 1 ) );
                    array_splice( $d['attributes'], $pos - 1, 0, $moved );
                }
                break;
            }
        return $this->touch( $classId, $userId );
    }

    public function removeField( int $classId, string $identifier, int $userId ): array
    {
        $d = &$this->classes[$classId]['draft'];
        $d['attributes'] = array_values( array_filter( $d['attributes'], function ( $x ) use ( $identifier ) { return $x['identifier'] !== $identifier; } ) );
        return $this->touch( $classId, $userId );
    }

    public function publish( int $classId, int $userId ): array
    {
        $c = &$this->classes[$classId];
        $before = $c['defined'] ? array_column( $c['defined']['attributes'], 'identifier' ) : array();
        foreach ( array_diff( $before, array_column( $c['draft']['attributes'], 'identifier' ) ) as $gone )
            $this->deleted[$c['draft']['identifier'] . '.' . $gone] = (int)$c['objects'];
        $c['defined'] = $c['draft'];
        $c['defined']['modified'] = $this->now();
        $c['draft'] = null;
        return $c['defined'];
    }

    public function discard( int $classId, int $userId ): void
    {
        if ( !$this->classes[$classId]['defined'] )
            unset( $this->classes[$classId] );
        else
            $this->classes[$classId]['draft'] = null;
    }

    private function touch( int $classId, int $userId ): array
    {
        $d = &$this->classes[$classId]['draft'];
        foreach ( $d['attributes'] as $i => $x )
            $d['attributes'][$i]['placement'] = $i + 1;
        $d['modifier_id'] = $userId;
        $d['modified'] = $this->now();
        return $d;
    }

    private function now(): int
    {
        return (int)call_user_func( $this->clock );
    }
}
