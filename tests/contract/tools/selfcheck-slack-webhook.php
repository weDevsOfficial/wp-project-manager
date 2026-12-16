<?php
/**
 * Self-check: a project's Slack webhook URL is a secret. GET
 * projects/{id}/settings must not return it to a member who cannot manage
 * the project (a co-worker here; Free has no client role); a manager still reads it.
 *
 * Run inside WordPress: wp eval-file tests/contract/tools/selfcheck-slack-webhook.php
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

$admins = get_users( [ 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ] );
$admin    = (int) $admins[0];
$coworker = wp_insert_user( [
    'user_login' => 'selfcheck_coworker_' . wp_generate_password( 6, false, false ),
    'user_pass'  => wp_generate_password(),
    'role'       => 'subscriber',
] );

wp_set_current_user( $admin );
do_action( 'rest_api_init', rest_get_server() );

$req = new WP_REST_Request( 'POST', '/pm/v2/projects' );
$req->set_body_params( [
    'title'     => 'selfcheck-slack-' . wp_generate_password( 6, false ),
    'assignees' => [ [ 'user_id' => $coworker, 'role_id' => 2 ] ],
] );
$project = (int) rest_do_request( $req )->get_data()['data']['id'];
$webhook = 'https://hooks.slack.com/services/T0SELF/B0CHECK/' . wp_generate_password( 24, false );
wedevs_pm_set_settings( 'slack', [ 'status' => 'enable', 'webhook' => $webhook ], $project );
// The reads below stand for new requests: drop this request's role and settings caches.
\WeDevs\PM\REST\Manager::flush_caches();

$read = function ( $user, $params ) use ( $project ) {
    wp_set_current_user( $user );
    $req = new WP_REST_Request( 'GET', '/pm/v2/projects/' . $project . '/settings' );
    $req->set_query_params( $params );
    $res = rest_do_request( $req );

    return [ $res->get_status(), wp_json_encode( $res->get_data() ) ];
};

$fail = [];

foreach ( [ [], [ 'key' => 'slack' ] ] as $params ) {
    list( $status, $body ) = $read( $coworker, $params );
    if ( 200 !== $status ) {
        $fail[] = "co-worker read settings: status $status (expected 200)";
    }
    if ( false !== strpos( $body, 'B0CHECK' ) ) {
        $fail[] = 'co-worker read the Slack webhook URL (' . wp_json_encode( $params ) . ')';
    }

    list( , $body ) = $read( $admin, $params );
    if ( false === strpos( $body, 'B0CHECK' ) ) {
        $fail[] = 'manager no longer reads the Slack webhook URL (' . wp_json_encode( $params ) . ')';
    }
}

wp_set_current_user( $admin );
rest_do_request( new WP_REST_Request( 'POST', '/pm/v2/projects/' . $project . '/delete' ) );
delete_option( 'projectId_git_bit_hash_' . $project );
require_once ABSPATH . 'wp-admin/includes/user.php';
wp_delete_user( $coworker );

if ( $fail ) {
    echo 'FAIL: ' . implode( "\nFAIL: ", $fail ) . "\n";
    exit( 1 );
}

echo "Slack webhook self-check passed.\n";
