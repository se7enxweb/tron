<?php
/**
 * The programs content (drafts), class (writes), user, richtext, seo and translation on a real installation, as real
 * users through the real policy check:
 *
 *   TRON_PROOF_USER=<an administrator's login> [TRON_PROOF_DENIED=anonymous] [TRON_PROOF_PARENT=2] [TRON_PROOF_CLASS=folder] \
 *       php bin/php/ezexec.php <tron>/tests/kernel/programs_live.php --allow-root-user
 *
 * Run from a clone of tron (outside the installation), its classes are put in front of the installed ones, so a
 * branch can be proven before it is released.
 *
 * What it does, and leaves behind nothing of: richtext_convert (no URL row written); a draft created under the parent
 * node (each dry run leaves the object tables unchanged), its fields set (rich text from Markdown), listed, published,
 * a second version drafted and discarded, then the object removed; a class created with fields, a field removed
 * (a direct call refused, the planned one applied), published, drafted and the draft discarded, then the class
 * removed; the user tools (no password hash, e-mail masked); the lookups; and the permission rows of the denied user.
 * Prints PASS/FAIL per check; exit 1 on a failure.
 *
 * @copyright Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package tron
 */

// This tree's classes first, before the installed copy's (whose loader may be the one already defined)
$tronClasses = array();
foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( dirname( __DIR__, 2 ) . '/classes', FilesystemIterator::SKIP_DOTS ) ) as $f )
    if ( substr( $f->getFilename(), -4 ) === '.php' )
        $tronClasses[strtolower( substr( $f->getFilename(), 0, -4 ) )] = $f->getPathname();
spl_autoload_register( function ( $class ) use ( $tronClasses ) {
    $k = strtolower( $class );
    if ( strncmp( $k, 'tron', 4 ) === 0 && isset( $tronClasses[$k] ) )
        require_once $tronClasses[$k];
}, true, true );
if ( class_exists( 'tronFactory', false ) )
    echo "NOTE tronFactory was loaded before this script; the installed copy's classes are in use\n";

$fails = 0;
$passes = 0;
$check = function ( bool $ok, string $what ) use ( &$fails, &$passes ) {
    echo ( $ok ? 'PASS ' : 'FAIL ' ) . $what . "\n";
    $ok ? $passes++ : $fails++;
};
$users = new tronKernelUserDirectory();
$admin = $users->byLogin( (string)getenv( 'TRON_PROOF_USER' ) );
$denied = $users->byLogin( (string)( getenv( 'TRON_PROOF_DENIED' ) ?: 'anonymous' ) );
$parent = (int)( getenv( 'TRON_PROOF_PARENT' ) ?: 2 );
$classIdent = (string)( getenv( 'TRON_PROOF_CLASS' ) ?: 'folder' );
if ( !$admin || !$denied )
{
    echo "FAIL: set TRON_PROOF_USER (and TRON_PROOF_DENIED) to existing logins\n";
    return 1;
}
$server = tronKernel::server( function ( $level, $message ) { echo "      [log] $level $message\n"; } );
$db = tronKernel::db();
$session = function ( array $u ) { return new tronSession( new tronPrincipal( (int)$u['id'], $u['login'] ), 'stdio', false, '2025-11-25', 'proof' ); };
$call = function ( array $u, string $tool, array $args = array() ) use ( $server, $session ) {
    $r = $server->handle( array( 'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => array( 'name' => $tool, 'arguments' => $args ) ), $session( $u ) );
    $text = (string)( $r['result']['content'][0]['text'] ?? json_encode( $r['error'] ?? null ) );
    $body = json_decode( $text, true );
    if ( is_array( $body ) && $tool === 'tron_apply' && array_key_exists( 'result', $body ) )
        $body = $body['result'];
    return array( empty( $r['result']['isError'] ) && !isset( $r['error'] ), $body, $text );
};
$planApply = function ( array $u, string $tool, array $args ) use ( $call ) {
    list( $ok, $plan, $text ) = $call( $u, 'tron_plan', array( 'tool' => $tool, 'arguments' => $args ) );
    if ( !$ok )
        return array( false, $plan, $text );
    return $call( $u, 'tron_apply', array( 'plan_id' => $plan['plan_id'], 'tool' => $tool, 'arguments' => $args ) );
};
$count = function ( string $table ) use ( $db ) {
    return (int)$db->select( "SELECT COUNT(*) AS n FROM $table" )[0]['n'];
};
$tables = function () use ( $count ) {
    $s = array();
    foreach ( array( 'ezcontentobject', 'ezcontentobject_version', 'ezcontentobject_attribute', 'ezcontentclass', 'ezcontentclass_attribute', 'ezurl' ) as $t )
        $s[$t] = $count( $t );
    return $s;
};

// ---- status
list( $ok, $st, $text ) = $call( $admin, 'tron_status' );
foreach ( array( 'content', 'class', 'user', 'richtext', 'seo', 'translation' ) as $p )
    $check( $ok && strpos( $text, '"' . $p . '"' ) !== false, "program $p is listed" );

// ---- richtext
$before = $tables();
$t0 = microtime( true );
list( $ok, $rt, $text ) = $call( $admin, 'richtext_convert', array( 'text' => "## Proof\n\nSome **bold** and a [link](https://example.org/tron-proof-" . time() . ").\n\n- a\n- b" ) );
$check( $ok && strpos( (string)( $rt['xml'] ?? '' ), '<header' ) !== false && strpos( (string)$rt['xml'], '<strong>' ) !== false,
        'richtext_convert: Markdown to ezxmltext with ' . ( $rt['parser'] ?? '?' ) . sprintf( ' (%.0f ms)', ( microtime( true ) - $t0 ) * 1000 ) . ( $ok ? '' : ": $text" ) );
$check( $ok && ( $rt['links'][0]['registered'] ?? null ) === false, 'richtext_convert: the new link is reported as not registered' );
$check( $tables() === $before, 'richtext_convert: no row written (ezurl ' . $before['ezurl'] . ')' );

// ---- content drafts
$info = ( new tronContentDraftKernelSource() )->classInfo( $classIdent );
$check( $info !== null, "class $classIdent is there" );
$fields = array();
foreach ( (array)( $info['attributes'] ?? array() ) as $k => $x )
{
    if ( $x['type'] === 'ezstring' && !isset( $fields[$k] ) && count( $fields ) === 0 )
        $fields[$k] = 'tron proof ' . gmdate( 'Y-m-d H:i:s' );
    if ( $x['type'] === 'ezxmltext' && !isset( $xmlField ) )
        $xmlField = $k;
}
$before = $tables();
list( $ok, $plan, $text ) = $call( $admin, 'tron_plan', array( 'tool' => 'content_draft_create', 'arguments' => array( 'parent_node_id' => $parent, 'class' => $classIdent, 'fields' => $fields ) ) );
$check( $ok && $tables() === $before, 'content_draft_create: the dry run leaves every table unchanged' . ( $ok ? '' : ": $text" ) );
list( $ok, $d, $text ) = $planApply( $admin, 'content_draft_create', array( 'parent_node_id' => $parent, 'class' => $classIdent, 'fields' => $fields ) );
$objectId = (int)( $d['draft']['object_id'] ?? 0 );
$check( $ok && $objectId > 0 && $d['draft']['status'] === 'draft', "content_draft_create: object $objectId, version 1 a draft" . ( $ok ? '' : ": $text" ) );
if ( $objectId )
{
    $upd = isset( $xmlField ) ? array( $xmlField => array( 'format' => 'markdown', 'text' => "Proof **text** with a [link](https://example.org/)." ) ) : $fields;
    if ( !isset( $xmlField ) )
        $upd[key( $fields )] .= ' (2)';
    list( $ok, $u, $text ) = $planApply( $admin, 'content_draft_update', array( 'object_id' => $objectId, 'version' => 1, 'fields' => $upd ) );
    $check( $ok && $u['changed'] === array_keys( $upd ), 'content_draft_update: ' . implode( ', ', array_keys( $upd ) ) . ( $ok ? '' : ": $text" ) );
    if ( isset( $xmlField ) )
        $check( strpos( (string)( $u['draft']['fields'][$xmlField] ?? '' ), '<strong>text</strong>' ) !== false, "content_draft_update: $xmlField stored as XML" );
    list( $ok, $l ) = $call( $admin, 'content_draft_list', array( 'object_id' => $objectId ) );
    $check( $ok && (int)( $l['total'] ?? 0 ) === 1, 'content_draft_list: the draft is listed' );
    list( $ok, $p, $text ) = $planApply( $admin, 'content_version_publish', array( 'object_id' => $objectId, 'version' => 1 ) );
    $check( $ok && in_array( $p['status'] ?? '', array( 'published', 'deferred' ), true ), 'content_version_publish: ' . ( $p['status'] ?? $text ) . ' node ' . ( $p['node_id'] ?? '-' ) );
    list( $ok, $v, $text ) = $planApply( $admin, 'content_version_create', array( 'object_id' => $objectId ) );
    $v2 = (int)( $v['draft']['version'] ?? 0 );
    $check( $ok && $v2 === 2, 'content_version_create: version 2 a draft' . ( $ok ? '' : ": $text" ) );
    list( $ok, $x, $text ) = $planApply( $admin, 'content_draft_discard', array( 'object_id' => $objectId, 'version' => $v2 ) );
    $check( $ok && $x['object_removed'] === false, 'content_draft_discard: version 2 gone, the object stays' . ( $ok ? '' : ": $text" ) );
    // clean up: the proof object goes, not to the trash
    $o = eZContentObject::fetch( $objectId );
    if ( $o instanceof eZContentObject )
        tronContentDraftKernelSource::asUser( (int)$admin['id'], function () use ( $o ) { $o->purge(); } );
    $check( !$db->select( 'SELECT id FROM ezcontentobject WHERE id = :o', array( 'o' => $objectId ) ), "cleanup: object $objectId removed" );
}

// ---- class writes
$ident = 'tron_proof_' . gmdate( 'YmdHis' );
$before = $tables();
list( $ok, , $text ) = $call( $admin, 'tron_plan', array( 'tool' => 'class_create', 'arguments' => array( 'identifier' => $ident, 'name' => 'Tron proof', 'group' => '1',
    'fields' => array( array( 'identifier' => 'title', 'name' => 'Title', 'datatype' => 'ezstring', 'required' => true ), array( 'identifier' => 'extra', 'name' => 'Extra', 'datatype' => 'eztext' ) ) ) ) );
$check( $ok && $tables() === $before, 'class_create: the dry run leaves every table unchanged' . ( $ok ? '' : ": $text" ) );
list( $ok, $c, $text ) = $planApply( $admin, 'class_create', array( 'identifier' => $ident, 'name' => 'Tron proof', 'group' => '1',
    'fields' => array( array( 'identifier' => 'title', 'name' => 'Title', 'datatype' => 'ezstring', 'required' => true ), array( 'identifier' => 'extra', 'name' => 'Extra', 'datatype' => 'eztext' ) ) ) );
$classId = (int)( $c['class']['id'] ?? 0 );
$check( $ok && $classId > 0 && count( $c['class']['attributes'] ) === 2, "class_create: class $classId as a draft with 2 fields" . ( $ok ? '' : ": $text" ) );
if ( $classId )
{
    list( $ok, $f, $text ) = $planApply( $admin, 'class_field_add', array( 'class' => $ident, 'identifier' => 'when', 'name' => 'When', 'datatype' => 'ezdatetime', 'position' => 2 ) );
    $check( $ok && array_column( $f['class']['attributes'], 'identifier' ) === array( 'title', 'when', 'extra' ), 'class_field_add: at position 2' . ( $ok ? '' : ": $text" ) );
    list( $ok, , $text ) = $call( $admin, 'class_field_remove', array( 'class' => $ident, 'identifier' => 'extra' ) );
    $check( !$ok && strpos( $text, 'planned change' ) !== false, 'class_field_remove: a direct call is refused' );
    list( $ok, $f, $text ) = $planApply( $admin, 'class_field_remove', array( 'class' => $ident, 'identifier' => 'extra' ) );
    $check( $ok && array_column( $f['class']['attributes'], 'identifier' ) === array( 'title', 'when' ), 'class_field_remove: planned and applied' . ( $ok ? '' : ": $text" ) );
    list( $ok, $f, $text ) = $planApply( $admin, 'class_field_update', array( 'class' => $ident, 'identifier' => 'when', 'required' => true, 'name' => 'Starts' ) );
    $check( $ok, 'class_field_update' . ( $ok ? '' : ": $text" ) );
    list( $ok, $p, $text ) = $planApply( $admin, 'class_draft_publish', array( 'class' => $ident ) );
    $check( $ok && $p['state'] === 'defined', 'class_draft_publish: defined' . ( $ok ? '' : ": $text" ) );
    $check( eZContentClass::fetchByIdentifier( $ident ) instanceof eZContentClass, 'the kernel knows the class' );
    list( $ok, , $text ) = $planApply( $admin, 'class_draft_create', array( 'class' => $ident ) );
    $check( $ok, 'class_draft_create' . ( $ok ? '' : ": $text" ) );
    list( $ok, $x, $text ) = $planApply( $admin, 'class_draft_discard', array( 'class' => $ident ) );
    $check( $ok && !eZContentClass::fetch( $classId, true, eZContentClass::VERSION_STATUS_TEMPORARY ) instanceof eZContentClass && eZContentClass::fetch( $classId ) instanceof eZContentClass,
            'class_draft_discard: the draft gone, the class stays' . ( $ok ? '' : ": $text" ) );
    tronContentDraftKernelSource::asUser( (int)$admin['id'], function () use ( $classId ) { eZContentClassOperations::remove( $classId ); } );
    $check( !$db->select( 'SELECT id FROM ezcontentclass WHERE id = :c', array( 'c' => $classId ) ), "cleanup: class $classId removed" );
}

// ---- users
list( $ok, $g, $text ) = $call( $admin, 'user_group_list' );
$check( $ok && count( $g['items'] ?? array() ) > 0, 'user_group_list: ' . count( $g['items'] ?? array() ) . ' groups' . ( $ok ? '' : ": $text" ) );
if ( $ok && $g['items'] )
{
    list( $ok, $ul, $text ) = $call( $admin, 'user_list', array( 'group_node_id' => (int)$g['items'][0]['node_id'], 'limit' => 5 ) );
    $check( $ok, 'user_list: ' . ( $ul['total'] ?? '?' ) . ' users in ' . $g['items'][0]['name'] );
}
list( $ok, $ug, $text ) = $call( $admin, 'user_get', array( 'login' => $admin['login'] ) );
$check( $ok && (int)$ug['id'] === (int)$admin['id'], 'user_get: by login' );
$check( stripos( $text, 'password' ) === false && !preg_match( '/\$2y\$|[a-f0-9]{32}/', $text ), 'user_get: no password hash in the answer' );
$check( strpos( (string)( $ug['email'] ?? '' ), '***' ) !== false || strpos( (string)( $ug['email'] ?? '' ), '[redacted' ) !== false || ( $ug['email'] ?? '' ) === '', 'user_get: the e-mail address is masked' );

// ---- lookups
list( $ok, $tl, $text ) = $call( $admin, 'translation_languages' );
$check( $ok && count( $tl['languages'] ?? array() ) > 0, 'translation_languages: ' . implode( ', ', array_column( $tl['languages'] ?? array(), 'locale' ) ) );
$other = null;
foreach ( (array)( $tl['languages'] ?? array() ) as $x )
    if ( $x['locale'] !== $tl['default'] )
        $other = $x['locale'];
$t0 = microtime( true );
list( $ok, $tm, $text ) = $call( $admin, 'translation_missing', array( 'language' => $other ?: (string)$tl['default'], 'limit' => 5 ) );
$check( $ok, 'translation_missing ' . ( $other ?: $tl['default'] ) . ': ' . count( $tm['items'] ?? array() ) . ' shown, ' . ( $tm['scanned'] ?? '?' ) . ' scanned' . sprintf( ' (%.0f ms)', ( microtime( true ) - $t0 ) * 1000 ) . ( $ok ? '' : ": $text" ) );
$t0 = microtime( true );
list( $ok, $sm, $text ) = $call( $admin, 'seo_missing_meta_title', array( 'limit' => 5 ) );
$check( $ok, 'seo_missing_meta_title: ' . count( $sm['items'] ?? array() ) . ' shown, fields ' . implode( ', ', array_slice( (array)( $sm['fields'] ?? array() ), 0, 6 ) ) . sprintf( ' (%.0f ms)', ( microtime( true ) - $t0 ) * 1000 ) . ( $ok ? '' : ": $text" ) );

// ---- permission rows of the denied user
foreach ( array( array( 'content_draft_create', array( 'parent_node_id' => $parent, 'class' => $classIdent ) ), array( 'class_create', array( 'identifier' => 'nope_x', 'name' => 'N', 'group' => '1' ) ),
                 array( 'user_list', array( 'group_node_id' => 5 ) ), array( 'content_draft_update', array( 'object_id' => 1, 'version' => 1, 'fields' => array( 'x' => 1 ) ) ) ) as $row )
{
    list( $ok, , $text ) = $call( $denied, $row[0], $row[1] );
    $check( !$ok && ( strpos( $text, 'Permission denied' ) !== false || strpos( $text, 'There is no' ) !== false ), "{$denied['login']}: $row[0] refused (" . substr( $text, 0, 90 ) . ')' );
}

echo ( $fails ? 'FAIL' : 'PASS' ) . ": $passes passed, $fails failed\n";
return $fails ? 1 : 0;
