<?php
/**
 * Self-check: deleting a project id that does not exist answers 404, not
 * "deleted successfully"; a real project is still deleted.
 *
 * Run inside WordPress: wp eval-file tests/contract/tools/selfcheck-project-delete.php
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

global $wpdb;

$admins = get_users( [ 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ] );
wp_set_current_user( (int) $admins[0] );

$fail    = [];
$missing = (int) $wpdb->get_var( "SELECT COALESCE( MAX( id ), 0 ) + 1000 FROM {$wpdb->prefix}pm_projects" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$res     = rest_do_request( new WP_REST_Request( 'POST', '/pm/v2/projects/' . $missing . '/delete' ) );

if ( 404 !== $res->get_status() ) {
    $fail[] = "missing project {$missing} delete answered " . $res->get_status() . ' ' . wp_json_encode( $res->get_data() );
}

$req = new WP_REST_Request( 'POST', '/pm/v2/projects' );
$req->set_body_params( [ 'title' => 'selfcheck-project-delete' ] );
$project = (int) rest_do_request( $req )->get_data()['data']['id'];

$res = rest_do_request( new WP_REST_Request( 'POST', '/pm/v2/projects/' . $project . '/delete' ) );

if ( 200 !== $res->get_status() ) {
    $fail[] = 'project delete answered ' . $res->get_status();
}

if ( ( new \WeDevs\PM\Project\DataStore\Project_Store() )->read( $project ) ) {
    $fail[] = 'project still there after the delete';
}

if ( $fail ) {
    echo 'FAIL: ' . implode( "\nFAIL: ", $fail ) . "\n";
    exit( 1 );
}

echo "Project delete self-check passed.\n";
