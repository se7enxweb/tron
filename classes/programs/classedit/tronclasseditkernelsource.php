<?php
/**
 * @copyright Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package tron
 */

/**
 * Classes through the installation's kernel, as the class editor (class/edit) changes them: the draft is the class's
 * temporary version, fields are eZContentClassAttribute rows of it initialised by their datatype, and publishing is
 * the editor's store: the [ContentSettings] ContentClassEditHandler when objects of the class exist (it removes the
 * data of removed fields and adds the new fields to every object), else storeVersioned(). Changes run while the user
 * is the request's current user (the user instance cache only), so creator and modifier are that user.
 */
final class tronClassEditKernelSource implements tronClassEditSource
{
    public function available(): bool
    {
        return class_exists( 'eZContentClass' ) && class_exists( 'eZContentClassAttribute' ) && class_exists( 'eZContentClassClassGroup' );
    }

    public function reason(): string
    {
        return $this->available() ? '' : 'needs the Exponential kernel (eZContentClass)';
    }

    public function find( string $ref ): ?array
    {
        $defined = $draft = null;
        if ( ctype_digit( $ref ) )
        {
            $defined = eZContentClass::fetch( (int)$ref, true, eZContentClass::VERSION_STATUS_DEFINED );
            $draft = eZContentClass::fetch( (int)$ref, true, eZContentClass::VERSION_STATUS_TEMPORARY );
        }
        else
        {
            $defined = eZContentClass::fetchByIdentifier( $ref, true, eZContentClass::VERSION_STATUS_DEFINED );
            if ( $defined instanceof eZContentClass )
                $draft = eZContentClass::fetch( (int)$defined->attribute( 'id' ), true, eZContentClass::VERSION_STATUS_TEMPORARY );
            else
            {
                $list = eZPersistentObject::fetchObjectList( eZContentClass::definition(), null,
                                                             array( 'identifier' => $ref, 'version' => eZContentClass::VERSION_STATUS_TEMPORARY ), null, null, true );
                $draft = $list ? $list[0] : null;
            }
        }
        $defined = $defined instanceof eZContentClass && $defined->attribute( 'id' ) ? $defined : null;
        $draft = $draft instanceof eZContentClass && $draft->attribute( 'id' ) ? $draft : null;
        if ( !$defined && !$draft )
            return null;
        $any = $draft ?: $defined;
        return array( 'id' => (int)$any->attribute( 'id' ), 'identifier' => (string)$any->attribute( 'identifier' ),
                      'defined' => $defined ? self::shape( $defined, eZContentClass::VERSION_STATUS_DEFINED ) : null,
                      'draft' => $draft ? self::shape( $draft, eZContentClass::VERSION_STATUS_TEMPORARY ) : null );
    }

    public function groups(): array
    {
        $out = array();
        foreach ( (array)eZContentClassGroup::fetchList() as $g )
            $out[] = array( 'id' => (int)$g->attribute( 'id' ), 'name' => (string)$g->attribute( 'name' ) );
        return $out;
    }

    public function datatypes(): array
    {
        return array_values( array_map( 'strval', (array)eZDataType::allowedTypes() ) );
    }

    public function languages(): array
    {
        return ( new tronContentDraftKernelSource() )->languages();
    }

    public function objectCount( int $classId ): int
    {
        return (int)eZContentObject::fetchSameClassListCount( $classId );
    }

    public function lockTimeout(): int
    {
        return (int)eZINI::instance( 'content.ini' )->variable( 'ClassSettings', 'DraftTimeout' );
    }

    public function identifierTaken( string $identifier, int $exceptId ): bool
    {
        $c = eZContentClass::fetchByIdentifier( $identifier, true, eZContentClass::VERSION_STATUS_DEFINED );
        return $c instanceof eZContentClass && (int)$c->attribute( 'id' ) !== $exceptId;
    }

    public function create( array $s, int $userId ): array
    {
        $id = tronContentDraftKernelSource::asUser( $userId, function () use ( $s, $userId ) {
            $db = eZDB::instance();
            $db->begin();
            try
            {
                $class = eZContentClass::create( $userId, array( 'identifier' => $s['identifier'], 'name' => $s['name'], 'description' => $s['description'],
                                                                 'is_container' => $s['is_container'] ? 1 : 0, 'always_available' => $s['always_available'] ? 1 : 0,
                                                                 'contentobject_name' => $s['object_name_pattern'], 'url_alias_name' => $s['url_alias_pattern'] ), $s['language'] );
                $class->store();
                $class->setAlwaysAvailableLanguageID( eZContentLanguage::idByLocale( $s['language'] ) );
                $id = (int)$class->attribute( 'id' );
                eZContentClassClassGroup::create( $id, eZContentClass::VERSION_STATUS_TEMPORARY, (int)$s['group_id'], (string)$s['group_name'] )->store();
            }
            catch ( Throwable $e )
            {
                if ( $db->transactionCounter() > 0 )
                    $db->rollback();
                throw $e;
            }
            $db->commit();
            return $id;
        } );
        return $this->draftOf( $id );
    }

    public function draftFrom( int $classId, int $userId ): array
    {
        tronContentDraftKernelSource::asUser( $userId, function () use ( $classId, $userId ) {
            $class = eZContentClass::fetch( $classId, true, eZContentClass::VERSION_STATUS_DEFINED );
            if ( !$class instanceof eZContentClass )
                throw new tronToolError( "Class $classId is gone" );
            $attributes = $class->fetchAttributes();
            $groups = eZContentClassClassGroup::fetchGroupList( $classId, eZContentClass::VERSION_STATUS_DEFINED );
            $db = eZDB::instance();
            $db->begin();
            try
            {
                // what class/edit does when it opens a class that has no temporary version (the plan refuses when one is
                // there): the groups, then the class and its attributes copied as the temporary version
                if ( eZContentClass::fetch( $classId, true, eZContentClass::VERSION_STATUS_TEMPORARY ) instanceof eZContentClass )
                    throw new tronToolError( "Class $classId has a draft already" );
                foreach ( $groups as $g )
                    eZContentClassClassGroup::create( $classId, eZContentClass::VERSION_STATUS_TEMPORARY, (int)$g->attribute( 'group_id' ), (string)$g->attribute( 'group_name' ) )->store();
                $class->setVersion( eZContentClass::VERSION_STATUS_TEMPORARY, $attributes );
                $class->setAttribute( 'modifier_id', $userId );
                $class->setAttribute( 'modified', time() );
                $class->NameList->setHasDirtyData();
                $class->store( $attributes );
            }
            catch ( Throwable $e )
            {
                if ( $db->transactionCounter() > 0 )
                    $db->rollback();
                throw $e;
            }
            $db->commit();
        } );
        return $this->draftOf( $classId );
    }

    public function addField( int $classId, array $f, string $language, int $userId ): array
    {
        tronContentDraftKernelSource::asUser( $userId, function () use ( $classId, $f, $language ) {
            $db = eZDB::instance();
            $db->begin();
            try
            {
                $attr = eZContentClassAttribute::create( $classId, (string)$f['datatype'], array(
                    'identifier' => (string)$f['identifier'], 'name' => (string)$f['name'], 'description' => (string)( $f['description'] ?? '' ),
                    'is_required' => !empty( $f['required'] ) ? 1 : 0, 'is_searchable' => array_key_exists( 'searchable', $f ) ? ( $f['searchable'] ? 1 : 0 ) : 1,
                    'can_translate' => array_key_exists( 'translatable', $f ) ? ( $f['translatable'] ? 1 : 0 ) : 1,
                    'is_information_collector' => !empty( $f['information_collector'] ) ? 1 : 0, 'category' => (string)( $f['category'] ?? '' ),
                ), $language );
                $dt = $attr->dataType();
                if ( !$dt )
                    throw new tronToolError( "There is no datatype '{$f['datatype']}' here" );
                $dt->initializeClassAttribute( $attr );
                $attr->store();
                self::order( $classId, (int)$attr->attribute( 'id' ), isset( $f['position'] ) ? (int)$f['position'] : null );
                self::touch( $classId );
            }
            catch ( Throwable $e )
            {
                if ( $db->transactionCounter() > 0 )
                    $db->rollback();
                throw $e;
            }
            $db->commit();
        } );
        return $this->draftOf( $classId );
    }

    public function updateField( int $classId, string $identifier, array $changes, string $language, int $userId ): array
    {
        tronContentDraftKernelSource::asUser( $userId, function () use ( $classId, $identifier, $changes, $language ) {
            $attr = self::draftAttribute( $classId, $identifier );
            $db = eZDB::instance();
            $db->begin();
            try
            {
                if ( isset( $changes['name'] ) )
                    $attr->setName( (string)$changes['name'], $language );
                if ( isset( $changes['description'] ) )
                    $attr->setDescription( (string)$changes['description'], $language );
                $map = array( 'required' => 'is_required', 'searchable' => 'is_searchable', 'translatable' => 'can_translate', 'information_collector' => 'is_information_collector' );
                foreach ( $map as $k => $col )
                    if ( array_key_exists( $k, $changes ) )
                        $attr->setAttribute( $col, $changes[$k] ? 1 : 0 );
                if ( array_key_exists( 'category', $changes ) )
                    $attr->setAttribute( 'category', (string)$changes['category'] );
                $attr->store();
                if ( isset( $changes['position'] ) )
                    self::order( $classId, (int)$attr->attribute( 'id' ), (int)$changes['position'] );
                self::touch( $classId );
            }
            catch ( Throwable $e )
            {
                if ( $db->transactionCounter() > 0 )
                    $db->rollback();
                throw $e;
            }
            $db->commit();
        } );
        return $this->draftOf( $classId );
    }

    public function removeField( int $classId, string $identifier, int $userId ): array
    {
        tronContentDraftKernelSource::asUser( $userId, function () use ( $classId, $identifier ) {
            $attr = self::draftAttribute( $classId, $identifier );
            if ( !$attr->removeThis( true ) )
                throw new tronToolError( "The datatype of '$identifier' refuses to be removed (" . (string)$attr->attribute( 'data_type_string' ) . ')' );
            self::order( $classId, 0, null );
            self::touch( $classId );
        } );
        return $this->draftOf( $classId );
    }

    public function publish( int $classId, int $userId ): array
    {
        tronContentDraftKernelSource::asUser( $userId, function () use ( $classId ) {
            $class = eZContentClass::fetch( $classId, true, eZContentClass::VERSION_STATUS_TEMPORARY );
            if ( !$class instanceof eZContentClass )
                throw new tronToolError( "Class $classId has no draft" );
            $attributes = $class->fetchAttributes( $classId, true, eZContentClass::VERSION_STATUS_TEMPORARY );
            $db = eZDB::instance();
            $db->begin();
            try
            {
                if ( eZContentObject::fetchSameClassListCount( $classId ) > 0 )
                {
                    $unordered = array( 'Language' => false );
                    eZExtension::getHandlerClass( new ezpExtensionOptions( array( 'iniFile' => 'site.ini', 'iniSection' => 'ContentSettings',
                                                                                  'iniVariable' => 'ContentClassEditHandler' ) ) )
                        ->store( $class, $attributes, $unordered );
                }
                else
                    $class->storeVersioned( $attributes, eZContentClass::VERSION_STATUS_DEFINED );
            }
            catch ( Throwable $e )
            {
                if ( $db->transactionCounter() > 0 )
                    $db->rollback();
                throw $e;
            }
            $db->commit();
            if ( class_exists( 'ezpEvent' ) )
                ezpEvent::getInstance()->notify( 'content/class/cache', array( $classId ) );
        } );
        $c = eZContentClass::fetch( $classId, true, eZContentClass::VERSION_STATUS_DEFINED );
        if ( !$c instanceof eZContentClass )
            throw new RuntimeException( "Class $classId has no defined version after the store" );
        return self::shape( $c, eZContentClass::VERSION_STATUS_DEFINED );
    }

    public function discard( int $classId, int $userId ): void
    {
        tronContentDraftKernelSource::asUser( $userId, function () use ( $classId ) {
            $class = eZContentClass::fetch( $classId, true, eZContentClass::VERSION_STATUS_TEMPORARY );
            if ( !$class instanceof eZContentClass )
                return;
            $db = eZDB::instance();
            $db->begin();
            try
            {
                // class/edit's DiscardButton
                $class->setVersion( eZContentClass::VERSION_STATUS_TEMPORARY );
                $class->remove( true, eZContentClass::VERSION_STATUS_TEMPORARY );
                eZContentClassClassGroup::removeClassMembers( $classId, eZContentClass::VERSION_STATUS_TEMPORARY );
            }
            catch ( Throwable $e )
            {
                if ( $db->transactionCounter() > 0 )
                    $db->rollback();
                throw $e;
            }
            $db->commit();
        } );
    }

    private function draftOf( int $classId ): array
    {
        $c = eZContentClass::fetch( $classId, true, eZContentClass::VERSION_STATUS_TEMPORARY );
        if ( !$c instanceof eZContentClass )
            throw new RuntimeException( "Class $classId has no draft" );
        return self::shape( $c, eZContentClass::VERSION_STATUS_TEMPORARY );
    }

    private static function draftAttribute( int $classId, string $identifier ): eZContentClassAttribute
    {
        $list = eZContentClassAttribute::fetchFilteredList( array( 'contentclass_id' => $classId, 'version' => eZContentClass::VERSION_STATUS_TEMPORARY,
                                                                   'identifier' => $identifier ) );
        if ( !$list )
            throw new tronToolError( "The class draft has no field '$identifier'" );
        return $list[0];
    }

    /** Placements 1..n in the current order, the attribute $moveId put at $position (null: where it is). */
    private static function order( int $classId, int $moveId, ?int $position ): void
    {
        $list = eZContentClassAttribute::fetchFilteredList( array( 'contentclass_id' => $classId, 'version' => eZContentClass::VERSION_STATUS_TEMPORARY ) );
        usort( $list, function ( $a, $b ) { return array( (int)$a->attribute( 'placement' ), (int)$a->attribute( 'id' ) ) <=> array( (int)$b->attribute( 'placement' ), (int)$b->attribute( 'id' ) ); } );
        if ( $moveId && $position !== null )
        {
            foreach ( $list as $i => $a )
                if ( (int)$a->attribute( 'id' ) === $moveId )
                {
                    $moved = array_splice( $list, $i, 1 );
                    array_splice( $list, max( 0, min( $position - 1, count( $list ) ) ), 0, $moved );
                    break;
                }
        }
        foreach ( array_values( $list ) as $i => $a )
            if ( (int)$a->attribute( 'placement' ) !== $i + 1 )
            {
                $a->setAttribute( 'placement', $i + 1 );
                $a->store();
            }
    }

    private static function touch( int $classId ): void
    {
        $c = eZContentClass::fetch( $classId, true, eZContentClass::VERSION_STATUS_TEMPORARY );
        if ( !$c instanceof eZContentClass )
            return;
        $c->setAttribute( 'modified', time() );
        $c->setAttribute( 'modifier_id', eZUser::currentUserID() );
        $c->store();
    }

    private static function shape( eZContentClass $c, int $version ): array
    {
        $attrs = array();
        foreach ( (array)$c->fetchAttributes( (int)$c->attribute( 'id' ), true, $version ) as $a )
            $attrs[] = array( 'id' => (int)$a->attribute( 'id' ), 'identifier' => (string)$a->attribute( 'identifier' ), 'name' => (string)$a->attribute( 'name' ),
                              'datatype' => (string)$a->attribute( 'data_type_string' ), 'required' => (bool)$a->attribute( 'is_required' ),
                              'searchable' => (bool)$a->attribute( 'is_searchable' ), 'translatable' => (bool)$a->attribute( 'can_translate' ),
                              'information_collector' => (bool)$a->attribute( 'is_information_collector' ), 'category' => (string)$a->attribute( 'category' ),
                              'description' => (string)$a->attribute( 'description' ), 'placement' => (int)$a->attribute( 'placement' ) );
        usort( $attrs, function ( $x, $y ) { return array( $x['placement'], $x['id'] ) <=> array( $y['placement'], $y['id'] ); } );
        $groups = array();
        foreach ( (array)eZContentClassClassGroup::fetchGroupList( (int)$c->attribute( 'id' ), $version ) as $g )
            $groups[] = (string)$g->attribute( 'group_name' );
        return array( 'id' => (int)$c->attribute( 'id' ), 'identifier' => (string)$c->attribute( 'identifier' ), 'name' => (string)$c->attribute( 'name' ),
                      'groups' => $groups, 'is_container' => (bool)$c->attribute( 'is_container' ), 'always_available' => (bool)$c->attribute( 'always_available' ),
                      'object_name_pattern' => (string)$c->attribute( 'contentobject_name' ), 'url_alias_pattern' => (string)$c->attribute( 'url_alias_name' ),
                      'modifier_id' => (int)$c->attribute( 'modifier_id' ), 'modified' => (int)$c->attribute( 'modified' ), 'attributes' => $attrs );
    }
}
