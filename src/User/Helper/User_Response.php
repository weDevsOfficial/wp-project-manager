<?php

namespace WeDevs\PM\User\Helper;

use WeDevs\PM\Core\Router\WP_Router;
use WeDevs\PM\User\DataStore\User_Role_Store;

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
     * Prepared users by "id:project:viewer".
     *
     * @var array
     */
    private static $cache = [];

    /**
     * PM roles by "id:project".
     *
     * @var array
     */
    private static $roles = [];

    /**
     * Per viewer: ids of the members of the projects the viewer manages (as keys).
     *
     * @var array
     */
    private static $managed_members = [];

    /**
     * Forget prepared users after a write (roles, profile).
     *
     * @return void
     */
    public static function flush() {
        self::$cache           = [];
        self::$roles           = [];
        self::$managed_members = [];
    }

    /**
     * Load users and their roles in a project for later prepare() calls:
     * two queries for the users and one for the roles, not three per user.
     *
     * @param array    $users      User ids.
     * @param int|null $project_id Project for the roles; null reads it from the route.
     *
     * @return void
     */
    public static function prime( array $users, $project_id = null ) {
        $project_id = null === $project_id ? self::route_project_id() : (int) $project_id;
        $ids        = [];

        foreach ( $users as $user ) {
            $id = is_scalar( $user ) ? absint( $user ) : 0;

            if ( $id && ! isset( self::$roles[ $id . ':' . $project_id ] ) ) {
                $ids[ $id ] = $id;
            }
        }

        if ( ! $ids ) {
            return;
        }

        cache_users( array_values( $ids ) );

        $roles = self::role_rows( array_values( $ids ), $project_id );

        foreach ( $ids as $id ) {
            self::$roles[ $id . ':' . $project_id ] = isset( $roles[ $id ] ) ? $roles[ $id ] : [];
        }
    }

    /**
     * prime() for the members of many projects: one query for all their roles.
     *
     * @param array $members Project id => user ids.
     *
     * @return void
     */
    public static function prime_members( array $members ) {
        global $wpdb;

        $pairs = [];

        foreach ( $members as $project_id => $user_ids ) {
            foreach ( (array) $user_ids as $user_id ) {
                $key = absint( $user_id ) . ':' . absint( $project_id );

                if ( absint( $user_id ) && absint( $project_id ) && ! isset( self::$roles[ $key ] ) ) {
                    $pairs[ $key ] = [ absint( $user_id ), absint( $project_id ) ];
                }
            }
        }

        if ( ! $pairs ) {
            return;
        }

        $user_ids     = array_unique( array_column( $pairs, 0 ) );
        $project_ids  = array_unique( array_column( $pairs, 1 ) );
        $tb_role_user = esc_sql( wedevs_pm_tb_prefix() . 'pm_role_user' );
        $tb_roles     = esc_sql( wedevs_pm_tb_prefix() . 'pm_roles' );
        $roles        = [];

        cache_users( array_values( $user_ids ) );

        foreach ( (array) $wpdb->get_results( "SELECT ru.user_id, ru.project_id, r.id, r.title, r.description, r.created_at, r.slug FROM {$tb_role_user} ru INNER JOIN {$tb_roles} r ON r.id = ru.role_id WHERE ru.user_id IN (" . implode( ',', $user_ids ) . ') AND ru.project_id IN (' . implode( ',', $project_ids ) . ')' ) as $role ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- tables escaped, absint ids.
            $key = (int) $role->user_id . ':' . (int) $role->project_id;

            if ( isset( $pairs[ $key ] ) && ! isset( $roles[ $key ][ $role->id ] ) ) {
                $roles[ $key ][ $role->id ] = self::role_row( $role );
            }
        }

        foreach ( $pairs as $key => $pair ) {
            self::$roles[ $key ] = isset( $roles[ $key ] ) ? array_values( $roles[ $key ] ) : [];
        }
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
        // The email depends on the viewer, so the viewer is part of the key.
        $key        = $user->ID . ':' . $project_id . ':' . get_current_user_id();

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
     * A user's email as the current viewer may see it: their own, anyone's for
     * PM managers, and their members' for project managers. Others get ''
     * (the key stays for API clients).
     *
     * @param int    $user_id User id.
     * @param string $email   The user's email.
     *
     * @return string
     */
    public static function visible_email( $user_id, $email ) {
        if ( (int) $user_id === get_current_user_id() || wedevs_pm_has_manage_capability() ) {
            return (string) $email;
        }

        return isset( self::managed_members()[ (int) $user_id ] ) ? (string) $email : '';
    }

    /**
     * Whether the current viewer manages a project the user belongs to.
     *
     * @param int $user_id User id.
     *
     * @return bool
     */
    public static function manages_member( $user_id ) {
        return isset( self::managed_members()[ (int) $user_id ] );
    }

    /**
     * Members of the projects the current viewer manages, read once per request.
     *
     * @return array User id => true.
     */
    private static function managed_members() {
        $viewer = get_current_user_id();

        if ( ! isset( self::$managed_members[ $viewer ] ) ) {
            $store    = new User_Role_Store();
            $projects = array_keys( array_filter( $store->role_ids( $viewer ), function ( $role_id ) {
                return 1 === $role_id;
            } ) );

            self::$managed_members[ $viewer ] = $projects ? array_flip( $store->distinct( 'user_id', [ 'project_id' => $projects ] ) ) : [];
        }

        return self::$managed_members[ $viewer ];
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
        $key = $user_id . ':' . $project_id;

        if ( ! isset( self::$roles[ $key ] ) ) {
            $roles               = self::role_rows( [ $user_id ], $project_id );
            self::$roles[ $key ] = isset( $roles[ $user_id ] ) ? $roles[ $user_id ] : [];
        }

        return self::$roles[ $key ];
    }

    /**
     * roles() of many users in one query.
     *
     * @param int[] $user_ids   User ids.
     * @param int   $project_id Project id, or 0.
     *
     * @return array User id => roles; users without roles are left out.
     */
    private static function role_rows( array $user_ids, $project_id ) {
        global $wpdb;

        $tb_role_user = esc_sql( wedevs_pm_tb_prefix() . 'pm_role_user' );
        $tb_roles     = esc_sql( wedevs_pm_tb_prefix() . 'pm_roles' );
        $sql          = "SELECT ru.user_id, r.id, r.title, r.description, r.created_at, r.slug FROM {$tb_role_user} ru INNER JOIN {$tb_roles} r ON r.id = ru.role_id WHERE ru.user_id IN (" . implode( ',', array_map( 'absint', $user_ids ) ) . ')';

        if ( $project_id ) {
            $sql .= $wpdb->prepare( ' AND ru.project_id = %d', $project_id );
        }

        $users = [];

        foreach ( (array) $wpdb->get_results( $sql ) as $role ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- tables escaped, absint ids, project prepared.
            if ( isset( $users[ (int) $role->user_id ][ $role->id ] ) ) {
                continue;
            }

            $users[ (int) $role->user_id ][ $role->id ] = self::role_row( $role );
        }

        return array_map( 'array_values', $users );
    }

    /**
     * @param object $role Role row.
     *
     * @return array
     */
    private static function role_row( $role ) {
        return [
            'id'          => (int) $role->id,
            'title'       => $role->title,
            'description' => $role->description,
            'created_at'  => wedevs_pm_format_date( $role->created_at ),
            'slug'        => $role->slug,
        ];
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
