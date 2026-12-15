<?php

namespace WeDevs\PM\Role\DataStore;

use WeDevs\PM\Role\Models\Role;
use WeDevs\PM\Core\Abstracts\Base_Store;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Role persistence (pm_roles).
 */
class Role_Store extends Base_Store {

    /**
     * @var string
     */
    protected $model = Role::class;

    /**
     * Per request: role id => slug, null until read.
     *
     * @var array|null
     */
    private static $slugs = null;

    /**
     * Forget the per-request slugs after a write.
     *
     * @return void
     */
    public static function flush() {
        self::$slugs = null;
    }

    /**
     * A role's slug; all roles are read once per request.
     *
     * @param int $role_id Role id.
     *
     * @return string|null Null when the role does not exist.
     */
    public function slug( $role_id ) {
        if ( null === self::$slugs ) {
            self::$slugs = [];

            foreach ( $this->query() as $role ) {
                self::$slugs[ $role->get_id() ] = $role->slug;
            }
        }

        return isset( self::$slugs[ (int) $role_id ] ) ? self::$slugs[ (int) $role_id ] : null;
    }

    /**
     * @param string $slug Role slug.
     *
     * @return Role|null
     */
    public function find_by_slug( $slug ) {
        $found = $this->query( [ 'where' => [ 'slug' => (string) $slug ], 'per_page' => 1 ] );

        return $found ? $found[0] : null;
    }

    /**
     * A user's roles, one per pm_role_user row, with that row's project as
     * pivot_project_id.
     *
     * @param int $user_id User id.
     *
     * @return Role[]
     */
    public function for_user( $user_id ) {
        global $wpdb;

        $table = esc_sql( Role::table() );
        $pivot = esc_sql( wedevs_pm_tb_prefix() . 'pm_role_user' );
        $rows  = $wpdb->get_results( $wpdb->prepare( "SELECT r.*, ru.project_id AS pivot_project_id FROM {$table} r INNER JOIN {$pivot} ru ON r.id = ru.role_id WHERE ru.user_id = %d", $user_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- tables escaped.

        return array_map( function ( $row ) {
            return new Role( $row );
        }, (array) $rows );
    }

    /**
     * Set the status of every role with this slug (Pro turns the client role
     * on and off).
     *
     * @param string $slug   Role slug.
     * @param int    $status 1 active, 0 inactive.
     *
     * @return void
     */
    public function set_status_by_slug( $slug, $status ) {
        foreach ( $this->query( [ 'where' => [ 'slug' => (string) $slug ] ] ) as $role ) {
            $this->update( $role->get_id(), [ 'status' => (int) $status ] );
        }
    }

    /**
     * Insert a seed row as given, timestamps included, without hooks.
     *
     * @param array $row Role columns plus created_at and updated_at.
     *
     * @return int New id, or 0 on failure.
     */
    public function insert( array $row ) {
        global $wpdb;

        $row = array_intersect_key( $row, array_flip( array_merge( Role::FIELDS, [ 'created_at', 'updated_at' ] ) ) );

        self::flush();

        return $wpdb->insert( Role::table(), $row ) ? (int) $wpdb->insert_id : 0;
    }
}
