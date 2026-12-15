<?php

namespace WeDevs\PM\User\DataStore;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Reads of the WordPress users table for the users endpoints: ids only, the
 * responses load each user through get_userdata().
 */
class User_Store {

    /**
     * Ids of the users among $ids that exist, by id (the table order the ORM read them in).
     *
     * @param int[] $ids User ids.
     *
     * @return int[]
     */
    public function existing( array $ids ) {
        global $wpdb;

        $ids = array_values( array_filter( array_map( 'absint', $ids ) ) );

        if ( ! $ids ) {
            return [];
        }

        $users = esc_sql( $wpdb->users );

        return array_map( 'intval', (array) $wpdb->get_col( "SELECT ID FROM {$users} WHERE ID IN (" . implode( ',', $ids ) . ') ORDER BY ID' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- table escaped, absint ids.
    }

    /**
     * A page of user ids with the total, counted first.
     *
     * @param int $per_page Page size.
     * @param int $page     1-based page.
     *
     * @return array { ids: int[], total: int }
     */
    public function page( $per_page, $page ) {
        global $wpdb;

        $users = esc_sql( $wpdb->users );
        $total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$users}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table escaped.
        $ids   = $total ? $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$users} ORDER BY ID LIMIT %d OFFSET %d", $per_page, ( max( 1, (int) $page ) - 1 ) * $per_page ) ) : []; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table escaped.

        return [ 'ids' => array_map( 'intval', (array) $ids ), 'total' => $total ];
    }

    /**
     * Ids of users whose login, nicename, display name (or email) match.
     *
     * @param string $like      LIKE pattern, unescaped.
     * @param bool   $by_email  Match the email too.
     * @param int    $limit     Most results, 0 for all.
     * @param bool   $this_site On multisite, members of this site only.
     *
     * @return int[]
     */
    public function search( $like, $by_email, $limit, $this_site = true ) {
        global $wpdb;

        $users   = esc_sql( $wpdb->users );
        $columns = $by_email ? [ 'user_login', 'user_nicename', 'display_name', 'user_email' ] : [ 'user_login', 'user_nicename', 'display_name' ];
        $match   = implode( ' OR ', array_map( function ( $column ) use ( $wpdb, $users, $like ) {
            return $wpdb->prepare( "{$users}.{$column} LIKE %s", $like ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table escaped, columns from code.
        }, $columns ) );
        $join    = '';
        $scope   = '';

        if ( $this_site && is_multisite() ) {
            $usermeta = esc_sql( $wpdb->base_prefix . 'usermeta' );
            $join     = " LEFT JOIN {$usermeta} AS umeta ON umeta.user_id = {$users}.ID";
            $scope    = $wpdb->prepare( ' AND umeta.meta_key = %s', wedevs_pm_user_meta_key() );
        }

        return array_map( 'intval', (array) $wpdb->get_col( "SELECT {$users}.ID FROM {$users}{$join} WHERE ( {$match} ){$scope} ORDER BY {$users}.ID" . ( $limit > 0 ? $wpdb->prepare( ' LIMIT %d', $limit ) : '' ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- table escaped, conditions prepared.
    }
}
