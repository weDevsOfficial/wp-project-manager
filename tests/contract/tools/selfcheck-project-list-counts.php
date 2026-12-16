<?php
/**
 * Self-check: the pm/v2/projects status counts (total_incomplete, ...) count
 * only the projects the viewer can see, as the list does.
 *
 * Run inside WordPress: wp eval-file tests/contract/tools/selfcheck-project-list-counts.php
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

$fail = [];
$keys = [ 'total_incomplete', 'total_complete', 'total_pending', 'total_archived', 'total_favourite' ];
$user = wp_insert_user( [ 'user_login' => 'selfcheck_counts_' . wp_generate_password( 6, false ), 'user_pass' => wp_generate_password(), 'role' => 'subscriber' ] );

// A user in no project sees no project, so every count is 0.
wp_set_current_user( $user );
\WeDevs\PM\REST\Manager::flush_caches();
$meta = \WeDevs\PM\Project\Helper\Project::get_results( [ 'per_page' => 1 ] )['meta'];

foreach ( $keys as $key ) {
    if ( 0 !== (int) $meta[ $key ] ) {
        $fail[] = "user in no project: {$key} = {$meta[ $key ]}";
    }
}

if ( 0 !== (int) $meta['pagination']['total'] ) {
    $fail[] = 'user in no project: pagination total = ' . $meta['pagination']['total'];
}

// Control: an admin still counts every project.
$admins = get_users( [ 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ] );
wp_set_current_user( (int) $admins[0] );
\WeDevs\PM\REST\Manager::flush_caches();
global $wpdb;
$meta = \WeDevs\PM\Project\Helper\Project::get_results( [ 'per_page' => 1 ] )['meta'];
$all  = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}pm_projects WHERE status = 0" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

if ( $all !== (int) $meta['total_incomplete'] ) {
    $fail[] = "admin: total_incomplete {$meta['total_incomplete']}, expected {$all}";
}

require_once ABSPATH . 'wp-admin/includes/user.php';
wp_delete_user( $user );

if ( $fail ) {
    echo 'FAIL: ' . implode( "\nFAIL: ", $fail ) . "\n";
    exit( 1 );
}

echo "Project list counts self-check passed.\n";
