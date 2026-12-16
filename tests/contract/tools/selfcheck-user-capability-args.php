<?php
/**
 * Self-check: wedevs_pm_has_project_create_capability( $user_id ) answers for
 * $user_id, not the viewer; wedevs_pm_current_user_is_manager_anywhere() gives
 * the same answer as the old COUNT query for every member, from one cached
 * membership read.
 *
 * Run inside WordPress: wp eval-file tests/contract/tools/selfcheck-user-capability-args.php
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

global $wpdb;

$fail   = [];
$admins = get_users( [ 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ] );
$admin  = (int) $admins[0];
$plain  = (int) $wpdb->get_var( "SELECT ID FROM {$wpdb->users} u WHERE NOT EXISTS ( SELECT 1 FROM {$wpdb->usermeta} m WHERE m.user_id = u.ID AND m.meta_key = '{$wpdb->prefix}capabilities' AND ( m.meta_value LIKE '%administrator%' OR m.meta_value LIKE '%pm_manager%' ) ) ORDER BY ID LIMIT 1" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

wp_set_current_user( $admin );
\WeDevs\PM\REST\Manager::flush_caches();
if ( wedevs_pm_has_project_create_capability( $plain ) ) {
    $fail[] = "admin viewer: user {$plain} without the capability reported as able to create projects";
}

wp_set_current_user( $plain );
\WeDevs\PM\REST\Manager::flush_caches();
if ( ! wedevs_pm_has_project_create_capability( $admin ) ) {
    $fail[] = "user {$plain} viewer: admin reported as unable to create projects";
}

foreach ( $wpdb->get_col( "SELECT DISTINCT user_id FROM {$wpdb->prefix}pm_role_user" ) as $user_id ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
    $old = wedevs_pm_has_manage_capability( $user_id ) || (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}pm_role_user WHERE user_id = %d AND role_id = 1", $user_id ) ) > 0; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

    if ( $old !== wedevs_pm_current_user_is_manager_anywhere( $user_id ) ) {
        $fail[] = "manager anywhere differs for user {$user_id}";
    }
}

wedevs_pm_current_user_is_manager_anywhere( $plain );
$before = $wpdb->num_queries;
wedevs_pm_current_user_is_manager_anywhere( $plain );
if ( $wpdb->num_queries - $before > 0 ) {
    $fail[] = 'manager anywhere ran ' . ( $wpdb->num_queries - $before ) . ' queries on its second call';
}

if ( $fail ) {
    echo 'FAIL: ' . implode( "\nFAIL: ", $fail ) . "\n";
    exit( 1 );
}

echo "User capability args self-check passed.\n";
