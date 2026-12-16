<?php
/**
 * Self-check: the project webhook token (pm-pro/v2/integrations/{id}?token=)
 * must not be derivable from the project. Old tokens were sha1( time . id ),
 * and the creation time is in every project response.
 *
 * Run inside WordPress: wp eval-file tests/contract/tools/selfcheck-webhook-token.php
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

$admins = get_users( [ 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ] );
wp_set_current_user( (int) $admins[0] );
do_action( 'rest_api_init', rest_get_server() );

$fail = [];
$ids  = [];

$create = function () use ( &$ids ) {
    $req = new WP_REST_Request( 'POST', '/pm/v2/projects' );
    $req->set_body_params( [ 'title' => 'selfcheck-webhook-' . wp_generate_password( 6, false ) ] );
    $res   = rest_do_request( $req );
    $ids[] = (int) $res->get_data()['data']['id'];

    return end( $ids );
};

$derivable = function ( $id ) {
    global $wpdb;
    $token   = (string) get_option( 'projectId_git_bit_hash_' . $id );
    $created = strtotime( $wpdb->get_var( $wpdb->prepare( "SELECT created_at FROM {$wpdb->prefix}pm_projects WHERE id = %d", $id ) ) . ' UTC' );

    for ( $d = -5; $d <= 5; $d++ ) {
        if ( hash_equals( sha1( ( $created + $d ) . $id ), $token ) ) {
            return true;
        }
    }

    return false;
};

$show = function ( $id ) {
    rest_do_request( new WP_REST_Request( 'GET', '/pm/v2/projects/' . $id ) );
};

// 1. A new project gets a random token.
$new = $create();
if ( $derivable( $new ) || strlen( (string) get_option( 'projectId_git_bit_hash_' . $new ) ) < 32 ) {
    $fail[] = 'new project token is derivable from its creation time';
}

// 2. A stored old-style token is replaced when no live integration uses it.
$old = $create();
update_option( 'projectId_git_bit_hash_' . $old, sha1( time() . $old ) );
$show( $old );
if ( preg_match( '/^[0-9a-f]{40}$/', (string) get_option( 'projectId_git_bit_hash_' . $old ) ) ) {
    $fail[] = 'old-style token kept on a project without an enabled integration';
}

// 3. Control: an enabled integration keeps its token, so its webhook keeps working.
$live  = $create();
$token = sha1( time() . $live );
update_option( 'projectId_git_bit_hash_' . $live, $token );
wedevs_pm_set_settings( 'git_bit', [ 'status' => 'enable' ], $live );
$show( $live );
if ( get_option( 'projectId_git_bit_hash_' . $live ) !== $token ) {
    $fail[] = 'token of an enabled integration was changed';
}

foreach ( $ids as $id ) {
    rest_do_request( new WP_REST_Request( 'POST', '/pm/v2/projects/' . $id . '/delete' ) );
    delete_option( 'projectId_git_bit_hash_' . $id );
}

if ( $fail ) {
    echo 'FAIL: ' . implode( "\nFAIL: ", $fail ) . "\n";
    exit( 1 );
}

echo "Webhook token self-check passed.\n";
