<?php

namespace WeDevs\PM\User\DataStore;

use WeDevs\PM\User\Models\User_Role;
use WeDevs\PM\Core\Abstracts\Base_Store;
use WeDevs\PM\Role\DataStore\Role_Store;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Project membership: pm_role_user rows.
 */
class User_Role_Store extends Base_Store {

    /**
     * @var string
     */
    protected $model = User_Role::class;

    /**
     * Per request: user id => [ project id => role id ] (first row per project).
     *
     * @var array
     */
    private static $roles = [];

    /**
     * Forget the per-request membership after a write.
     *
     * @return void
     */
    public static function flush() {
        self::$roles = [];
    }

    /**
     * The user's role id in each project they belong to, read once per request,
     * so capability checks over many projects cost one query. A row whose role
     * does not exist (Pro's client role without Pro) is no membership, as
     * pm_view_project refuses that project too.
     *
     * @param int $user_id User id.
     *
     * @return int[] Project id => role id (the first row by id, as find_first() read it).
     */
    public function role_ids( $user_id ) {
        $user_id = (int) $user_id;

        if ( ! isset( self::$roles[ $user_id ] ) ) {
            $map   = [];
            $roles = new Role_Store();

            foreach ( $this->query( [ 'where' => [ 'user_id' => $user_id ] ] ) as $row ) {
                $project_id = (int) $row->project_id;

                if ( ! isset( $map[ $project_id ] ) && null !== $roles->slug( $row->role_id ) ) {
                    $map[ $project_id ] = (int) $row->role_id;
                }
            }

            self::$roles[ $user_id ] = $map;
        }

        return self::$roles[ $user_id ];
    }

    /**
     * Writes drop the membership cache and the caches built on it (Privacy,
     * User_Response): some of them fire no hook.
     */
    public function create( array $data ) {
        \WeDevs\PM\REST\Manager::flush_caches();

        return parent::create( $data );
    }

    public function update( $id, array $data ) {
        \WeDevs\PM\REST\Manager::flush_caches();

        return parent::update( $id, $data );
    }

    public function delete( $id ) {
        \WeDevs\PM\REST\Manager::flush_caches();

        return parent::delete( $id );
    }

    public function delete_where( array $where ) {
        \WeDevs\PM\REST\Manager::flush_caches();

        parent::delete_where( $where );
    }

    public function update_where( array $where, array $data, $extra = '' ) {
        \WeDevs\PM\REST\Manager::flush_caches();

        parent::update_where( $where, $data, $extra );
    }

    public function insert_rows( array $rows ) {
        \WeDevs\PM\REST\Manager::flush_caches();

        parent::insert_rows( $rows );
    }

    /**
     * Distinct values of one column over the rows matching $where.
     *
     * @param string $column user_id, role_id or project_id.
     * @param array  $where  Column => value, as query()'s where.
     *
     * @return int[]
     */
    public function distinct( $column, array $where = [] ) {
        global $wpdb;

        if ( ! in_array( $column, User_Role::FIELDS, true ) ) {
            return [];
        }

        $table = esc_sql( User_Role::table() );

        return array_map( 'intval', (array) $wpdb->get_col( "SELECT DISTINCT `{$column}` FROM {$table}" . $this->where( [ 'where' => $where ] ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- table escaped, column allow-listed, where prepared.
    }

    /**
     * Values of one column, one per row matching $where (repeats kept).
     *
     * @param string $column user_id, role_id or project_id.
     * @param array  $where  Column => value, as query()'s where.
     *
     * @return int[]
     */
    public function pluck( $column, array $where = [] ) {
        return array_map( function ( $row ) use ( $column ) {
            return (int) $row->get_prop( $column );
        }, $this->query( [ 'where' => $where ] ) );
    }
}
