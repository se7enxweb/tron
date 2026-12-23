<?php
/**
 * @copyright Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package tron
 */

/**
 * Drafts through the installation's kernel, the way the editor makes them: eZContentObject::createWithNodeAssignment()
 * for a new object (its version becomes a draft, as the edit form makes it), createNewVersionIn() for a new version,
 * fromString() per field, the class name pattern for the name, the content/publish operation (workflows and triggers
 * run) and eZContentObjectVersion::removeThis() for a discard. Every change runs while the user is the request's
 * current user (set only in the user instance cache, never in the session, and put back afterwards), so owner,
 * creator and the kernel's own checks are that user's.
 */
final class tronContentDraftKernelSource implements tronContentDraftSource
{
    const STATUS = array( 0 => 'draft', 1 => 'published', 2 => 'pending', 3 => 'archived', 4 => 'rejected', 5 => 'internal_draft', 6 => 'repeat', 7 => 'queued' );

    public function available(): bool
    {
        return class_exists( 'eZContentObject' ) && class_exists( 'eZOperationHandler' ) && method_exists( 'eZContentObject', 'createWithNodeAssignment' );
    }

    public function reason(): string
    {
        return $this->available() ? '' : 'needs the Exponential kernel (eZContentObject::createWithNodeAssignment)';
    }

    public function languages(): array
    {
        $out = array();
        $top = eZContentLanguage::topPriorityLanguage();
        if ( $top )
            $out[] = (string)$top->attribute( 'locale' );
        foreach ( (array)eZContentLanguage::fetchList() as $l )
            if ( !in_array( (string)$l->attribute( 'locale' ), $out, true ) )
                $out[] = (string)$l->attribute( 'locale' );
        return $out;
    }

    public function classInfo( string $identifier ): ?array
    {
        $class = eZContentClass::fetchByIdentifier( $identifier );
        if ( !$class instanceof eZContentClass )
            return null;
        $attrs = array();
        foreach ( (array)$class->fetchAttributes() as $ca )
            $attrs[(string)$ca->attribute( 'identifier' )] = self::classAttribute( $ca );
        return array( 'id' => (int)$class->attribute( 'id' ), 'identifier' => $identifier, 'name' => (string)$class->attribute( 'name' ), 'attributes' => $attrs );
    }

    public function node( int $nodeId ): ?array
    {
        $node = $nodeId > 0 ? eZContentObjectTreeNode::fetch( $nodeId ) : null;
        if ( !$node instanceof eZContentObjectTreeNode )
            return null;
        return array( 'node_id' => $nodeId, 'object_id' => (int)$node->attribute( 'contentobject_id' ), 'name' => (string)$node->attribute( 'name' ),
                      'class' => (string)$node->attribute( 'class_identifier' ) );
    }

    public function canReadNode( int $nodeId, int $userId ): bool
    {
        $node = $nodeId > 0 ? eZContentObjectTreeNode::fetch( $nodeId ) : null;
        return $node instanceof eZContentObjectTreeNode && self::yes( $node->checkAccess( 'read', false, false, false, false, $userId ) );
    }

    public function canCreate( int $parentNodeId, string $classIdentifier, string $language, int $userId ): bool
    {
        $node = $parentNodeId > 0 ? eZContentObjectTreeNode::fetch( $parentNodeId ) : null;
        $class = eZContentClass::fetchByIdentifier( $classIdentifier );
        if ( !$node instanceof eZContentObjectTreeNode || !$class instanceof eZContentClass )
            return false;
        $object = $node->object();
        return $object instanceof eZContentObject
            && self::yes( $object->checkAccess( 'create', (int)$class->attribute( 'id' ), false, false, $language, $userId ) );
    }

    public function object( int $objectId ): ?array
    {
        $o = $objectId > 0 ? eZContentObject::fetch( $objectId ) : null;
        if ( !$o instanceof eZContentObject )
            return null;
        $language = eZContentLanguage::fetch( (int)$o->attribute( 'initial_language_id' ) );
        return array( 'object_id' => $objectId, 'class' => (string)$o->attribute( 'class_identifier' ), 'name' => (string)$o->attribute( 'name' ),
                      'published' => (int)$o->attribute( 'status' ) === eZContentObject::STATUS_PUBLISHED,
                      'current_version' => (int)$o->attribute( 'current_version' ), 'language' => $language ? (string)$language->attribute( 'locale' ) : '',
                      'modified' => (int)$o->attribute( 'modified' ) );
    }

    public function canReadObject( int $objectId, int $userId ): bool
    {
        $o = $objectId > 0 ? eZContentObject::fetch( $objectId ) : null;
        if ( !$o instanceof eZContentObject )
            return false;
        if ( self::yes( $o->checkAccess( 'read', false, false, false, false, $userId ) ) )
            return true;
        // a never published object: its creator reads it, as the edit form does
        return (int)$o->attribute( 'status' ) !== eZContentObject::STATUS_PUBLISHED && (int)$o->attribute( 'owner_id' ) === $userId;
    }

    public function canEdit( int $objectId, string $language, int $userId ): bool
    {
        $o = $objectId > 0 ? eZContentObject::fetch( $objectId ) : null;
        if ( !$o instanceof eZContentObject )
            return false;
        if ( self::yes( $o->checkAccess( 'edit', false, false, false, $language, $userId ) ) )
            return true;
        if ( (int)$o->attribute( 'status' ) === eZContentObject::STATUS_PUBLISHED || !method_exists( $o, 'draftCreateAccess' ) )
            return false;
        // a never published object may be edited by whoever may create it under its parent (the kernel's rule)
        return (bool)$o->draftCreateAccess( $language, $userId );
    }

    public function version( int $objectId, int $version ): ?array
    {
        $v = eZContentObjectVersion::fetchVersion( $version, $objectId );
        $o = eZContentObject::fetch( $objectId );
        if ( !$v instanceof eZContentObjectVersion || !$o instanceof eZContentObject )
            return null;
        $lang = (string)$v->initialLanguageCode();
        $attrs = array();
        foreach ( (array)$v->contentObjectAttributes( $lang ) as $a )
        {
            $type = (string)$a->attribute( 'data_type_string' );
            $editable = in_array( $type, self::EDITABLE, true );
            $ca = $a->contentClassAttribute();
            $attrs[(string)$a->attribute( 'contentclass_attribute_identifier' )] = array(
                'value' => $editable ? (string)$a->toString() : null, 'editable' => $editable ) + ( $ca ? self::classAttribute( $ca ) : array( 'type' => $type, 'required' => false ) );
        }
        ksort( $attrs );
        $parents = array();
        foreach ( (array)$v->nodeAssignments() as $na )
            $parents[] = (int)$na->attribute( 'parent_node' );
        return array( 'object_id' => $objectId, 'version' => $version, 'status' => self::STATUS[(int)$v->attribute( 'status' )] ?? 'unknown',
                      'creator_id' => (int)$v->attribute( 'creator_id' ), 'language' => $lang, 'name' => (string)$v->name( $lang ),
                      'class' => (string)$o->attribute( 'class_identifier' ), 'published' => (int)$o->attribute( 'status' ) === eZContentObject::STATUS_PUBLISHED,
                      'current_version' => (int)$o->attribute( 'current_version' ), 'modified' => (int)$v->attribute( 'modified' ),
                      'parent_node_ids' => array_values( array_unique( $parents ) ), 'attributes' => $attrs );
    }

    public function createObject( int $parentNodeId, string $classIdentifier, string $language, int $userId ): array
    {
        $object = self::asUser( $userId, function () use ( $parentNodeId, $classIdentifier, $language ) {
            $node = eZContentObjectTreeNode::fetch( $parentNodeId );
            $class = eZContentClass::fetchByIdentifier( $classIdentifier );
            if ( !$node instanceof eZContentObjectTreeNode || !$class instanceof eZContentClass )
                throw new tronToolError( 'The parent node or the class is gone' );
            $o = eZContentObject::createWithNodeAssignment( $node, (int)$class->attribute( 'id' ), $language );
            if ( !$o instanceof eZContentObject )
                throw new tronToolError( "Permission denied: the kernel refused to create $classIdentifier under node $parentNodeId" );
            // the edit form turns the internal draft into a draft on its first store; so does this
            $v = $o->version( (int)$o->attribute( 'current_version' ) );
            if ( $v instanceof eZContentObjectVersion && (int)$v->attribute( 'status' ) === eZContentObjectVersion::STATUS_INTERNAL_DRAFT )
            {
                $v->setAttribute( 'status', eZContentObjectVersion::STATUS_DRAFT );
                $v->setAttribute( 'modified', time() );
                $v->store();
            }
            return $o;
        } );
        return $this->version( (int)$object->attribute( 'id' ), (int)$object->attribute( 'current_version' ) );
    }

    public function createVersion( int $objectId, string $language, int $userId ): array
    {
        $v = self::asUser( $userId, function () use ( $objectId, $language ) {
            $o = eZContentObject::fetch( $objectId );
            if ( !$o instanceof eZContentObject )
                throw new tronToolError( "Object $objectId is gone" );
            $initial = eZContentLanguage::fetch( (int)$o->attribute( 'initial_language_id' ) );
            $from = in_array( $language, (array)$o->availableLanguages(), true ) ? false : ( $initial ? (string)$initial->attribute( 'locale' ) : false );
            $db = eZDB::instance();
            $db->begin();
            try
            {
                $v = $o->createNewVersionIn( $language, $from, false, true );
                if ( !$v instanceof eZContentObjectVersion )
                    throw new RuntimeException( "No new version of object $objectId" );
                $v->setAttribute( 'modified', time() );
                $v->store();
            }
            catch ( Throwable $e )
            {
                if ( $db->transactionCounter() > 0 )
                    $db->rollback();
                throw $e;
            }
            $db->commit();
            return $v;
        } );
        return $this->version( $objectId, (int)$v->attribute( 'version' ) );
    }

    public function setValues( int $objectId, int $version, array $values, int $userId ): array
    {
        self::asUser( $userId, function () use ( $objectId, $version, $values ) {
            $o = eZContentObject::fetch( $objectId );
            $v = eZContentObjectVersion::fetchVersion( $version, $objectId );
            if ( !$o instanceof eZContentObject || !$v instanceof eZContentObjectVersion )
                throw new tronToolError( "Version $version of object $objectId is gone" );
            $lang = (string)$v->initialLanguageCode();
            $db = eZDB::instance();
            $db->begin();
            try
            {
                foreach ( (array)$v->contentObjectAttributes( $lang ) as $a )
                {
                    $id = (string)$a->attribute( 'contentclass_attribute_identifier' );
                    if ( !array_key_exists( $id, $values ) )
                        continue;
                    if ( $a->fromString( (string)$values[$id] ) === false )
                        throw new tronToolError( "The field '$id' refused the value" );
                    $a->store();
                }
                $class = $o->contentClass();
                if ( $class instanceof eZContentClass )
                {
                    $name = $class->contentObjectName( $o, $version, $lang );
                    $o->setName( $name, $version, $lang );
                }
                $v->setAttribute( 'modified', time() );
                $v->store();
            }
            catch ( Throwable $e )
            {
                if ( $db->transactionCounter() > 0 )
                    $db->rollback();
                throw $e;
            }
            $db->commit();
        } );
        eZContentObject::clearCache( array( $objectId ) );
        return $this->version( $objectId, $version );
    }

    public function publishRefusal( int $objectId, int $userId ): ?string
    {
        $o = eZContentObject::fetch( $objectId );
        if ( !$o instanceof eZContentObject || !class_exists( 'expReviewHold' ) || !expReviewHold::isHeld( $o ) )
            return null;
        if ( self::yes( $o->checkAccess( 'publish', false, false, false, false, $userId ) ) )
            return null;
        return "object $objectId is held for review, and you may not publish it (content/publish)";
    }

    public function publish( int $objectId, int $version, int $userId ): array
    {
        $r = self::asUser( $userId, function () use ( $objectId, $version ) {
            return eZOperationHandler::execute( 'content', 'publish', array( 'object_id' => $objectId, 'version' => $version ) );
        } );
        eZContentObject::clearCache( array( $objectId ) );
        $o = eZContentObject::fetch( $objectId );
        $v = eZContentObjectVersion::fetchVersion( $version, $objectId );
        $published = $v instanceof eZContentObjectVersion && (int)$v->attribute( 'status' ) === eZContentObjectVersion::STATUS_PUBLISHED;
        if ( $published )
            return array( 'status' => 'published', 'node_id' => $o instanceof eZContentObject ? (int)$o->attribute( 'main_node_id' ) : null, 'message' => '' );
        $status = is_array( $r ) ? (int)( $r['status'] ?? 0 ) : 0;
        if ( in_array( $status, array( eZModuleOperationInfo::STATUS_HALTED, eZModuleOperationInfo::STATUS_REPEAT, eZModuleOperationInfo::STATUS_QUEUED ), true ) )
            return array( 'status' => 'deferred', 'node_id' => null,
                          'message' => 'a workflow holds the version (it is ' . ( $v instanceof eZContentObjectVersion ? ( self::STATUS[(int)$v->attribute( 'status' )] ?? 'unknown' ) : 'gone' ) . ')' );
        throw new RuntimeException( "Publishing version $version of object $objectId failed (operation status $status)" );
    }

    public function discard( int $objectId, int $version, int $userId ): array
    {
        self::asUser( $userId, function () use ( $objectId, $version ) {
            $v = eZContentObjectVersion::fetchVersion( $version, $objectId );
            if ( !$v instanceof eZContentObjectVersion )
                throw new tronToolError( "Version $version of object $objectId is gone" );
            $db = eZDB::instance();
            $db->begin();
            try
            {
                $v->removeThis();
            }
            catch ( Throwable $e )
            {
                if ( $db->transactionCounter() > 0 )
                    $db->rollback();
                throw $e;
            }
            $db->commit();
        } );
        eZContentObject::clearCache( array( $objectId ) );
        return array( 'object_removed' => !eZContentObject::fetch( $objectId ) instanceof eZContentObject );
    }

    public function drafts( int $userId, ?int $objectId ): array
    {
        $out = array();
        foreach ( (array)eZContentObjectVersion::fetchForUser( $userId, eZContentObjectVersion::STATUS_DRAFT ) as $v )
        {
            $oid = (int)$v->attribute( 'contentobject_id' );
            if ( $objectId !== null && $oid !== $objectId )
                continue;
            $row = $this->version( $oid, (int)$v->attribute( 'version' ) );
            if ( $row )
            {
                unset( $row['attributes'] );
                $out[] = $row;
            }
        }
        usort( $out, function ( $a, $b ) { return array( $b['modified'], $b['object_id'], $b['version'] ) <=> array( $a['modified'], $a['object_id'], $a['version'] ); } );
        return $out;
    }

    private static function classAttribute( $ca ): array
    {
        $type = (string)$ca->attribute( 'data_type_string' );
        $info = array( 'type' => $type, 'required' => (bool)$ca->attribute( 'is_required' ) );
        if ( $type === 'ezselection' )
        {
            $c = $ca->content();
            $info['options'] = array_values( array_map( function ( $o ) { return (string)$o['name']; }, (array)( $c['options'] ?? array() ) ) );
            $info['multiple'] = (bool)( $c['is_multiselect'] ?? $ca->attribute( 'data_int1' ) );
        }
        return $info;
    }

    private static function yes( $r ): bool
    {
        return !is_array( $r ) && (int)$r === 1;
    }

    /** Runs $fn while $userId is the current user of the request (the user instance cache only), then restores it. */
    public static function asUser( int $userId, callable $fn )
    {
        $user = eZUser::fetch( $userId );
        if ( !$user instanceof eZUser )
            throw new tronToolError( 'The user is gone' );
        $had = array_key_exists( 'eZUserGlobalInstance_', $GLOBALS );
        $before = $had ? $GLOBALS['eZUserGlobalInstance_'] : null;
        $GLOBALS['eZUserGlobalInstance_'] = $user;
        try
        {
            return $fn();
        }
        finally
        {
            if ( $had )
                $GLOBALS['eZUserGlobalInstance_'] = $before;
            else
                unset( $GLOBALS['eZUserGlobalInstance_'] );
        }
    }
}
