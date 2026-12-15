<?php

namespace WeDevs\PM\User\DataStore;

use WeDevs\PM\User\Models\User_Role;
use WeDevs\PM\Core\Abstracts\Base_Store;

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
