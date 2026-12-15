<?php

namespace WeDevs\PM\User\Helper;

use WeDevs\PM\Core\Router\WP_Router;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * The user object every pm/v2 response nests (creator, updater, assignees):
 * the WordPress user, PM capabilities and the PM roles, either in the
 * request's project or across all projects.
 */
class User_Response {

    /**
     * Prepared users by "id:project".
     *
     * @var array
     */
    private static $cache = [];

    /**
     * Forget prepared users after a write (roles, profile).
     *
     * @return void
     */
    public static function flush() {
        self::$cache = [];
    }

    /**
     * A user wrapped as { data: {...} }, or { data: [] } when there is none.
     *
     * @param int|\WP_User|null $user       User or id.
     * @param int|null          $project_id Project for the roles; null reads it from the route.
     *
     * @return array
     */
    public static function item( $user, $project_id = null ) {
        return [ 'data' => self::prepare( $user, $project_id ) ];
    }

    /**
     * Users wrapped as { data: [ {...}, ... ] }.
     *
     * @param array    $users      Users or ids.
     * @param int|null $project_id Project for the roles; null reads it from the route.
     *
     * @return array
     */
    public static function collection( array $users, $project_id = null ) {
        return [ 'data' => array_values( array_filter( array_map( function ( $user ) use ( $project_id ) {
            return self::prepare( $user, $project_id );
        }, $users ) ) ) ];
    }

    /**
     * @param int|\WP_User|null $user       User or id.
     * @param int|null          $project_id Project for the roles; null reads it from the route.
     *
     * @return array
     */
    public static function prepare( $user, $project_id = null ) {
        $user = $user instanceof \WP_User ? $user : get_userdata( is_scalar( $user ) ? absint( $user ) : 0 );

        if ( ! $user ) {
            return [];
        }

        $project_id = null === $project_id ? self::route_project_id() : (int) $project_id;
        $key        = $user->ID . ':' . $project_id;

        if ( isset( self::$cache[ $key ] ) ) {
            return self::$cache[ $key ];
        }

        return self::$cache[ $key ] = [
            'id'                => (int) $user->ID,
            'username'          => $user->user_login,
            'nicename'          => $user->user_nicename,
            'email'             => self::visible_email( $user->ID, $user->user_email ),
            'profile_url'       => $user->user_url,
            'display_name'      => $user->display_name ?: $user->user_login ?: $user->user_email,
            'manage_capability' => (int) wedevs_pm_has_manage_capability( $user->ID ),
            'create_capability' => (int) wedevs_pm_has_project_create_capability( $user->ID ),
            'avatar_url'        => Avatar::get_url( $user->ID ),
            'github'            => get_user_meta( $user->ID, 'github', true ),
            'bitbucket'         => get_user_meta( $user->ID, 'bitbucket', true ),
            'roles'             => [ 'data' => self::roles( $user->ID, $project_id ) ],
        ];
    }

    /**
     * A user's email as the current viewer may see it: their own, or anyone's
     * for PM managers. Others get '' (the key stays for API clients).
     *
     * @param int    $user_id User id.
     * @param string $email   The user's email.
     *
     * @return string
     */
    public static function visible_email( $user_id, $email ) {
        return ( (int) $user_id === get_current_user_id() || wedevs_pm_has_manage_capability() ) ? (string) $email : '';
    }

    /**
     * The user's PM roles in a project, or each distinct role across projects.
     *
     * @param int $user_id    User id.
     * @param int $project_id Project id, or 0.
     *
     * @return array
     */
    private static function roles( $user_id, $project_id ) {
        global $wpdb;

        $tb_role_user = esc_sql( wedevs_pm_tb_prefix() . 'pm_role_user' );
        $tb_roles     = esc_sql( wedevs_pm_tb_prefix() . 'pm_roles' );
        $sql          = "SELECT r.id, r.title, r.description, r.created_at, r.slug FROM {$tb_role_user} ru INNER JOIN {$tb_roles} r ON r.id = ru.role_id WHERE ru.user_id = %d";
        $args         = [ $user_id ];

        if ( $project_id ) {
            $sql   .= ' AND ru.project_id = %d';
            $args[] = $project_id;
        }

        $roles = [];

        foreach ( (array) $wpdb->get_results( $wpdb->prepare( $sql, $args ) ) as $role ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- tables escaped, values prepared.
            if ( isset( $roles[ $role->id ] ) ) {
                continue;
            }

            $roles[ $role->id ] = [
                'id'          => (int) $role->id,
                'title'       => $role->title,
                'description' => $role->description,
                'created_at'  => wedevs_pm_format_date( $role->created_at ),
                'slug'        => $role->slug,
            ];
        }

        return array_values( $roles );
    }

    /**
     * The project in the current request's route (projects/{id}/...), or 0.
     *
     * @return int
     */
    private static function route_project_id() {
        $route = WP_Router::$request ? WP_Router::$request->get_route() : '';

        return preg_match( '#projects/(\d+)#', $route, $match ) ? (int) $match[1] : 0;
    }
}
