<?php

namespace WeDevs\PM\Core\Abstracts;

use WeDevs\PM\Core\Contracts\Data_Store;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Prepared $wpdb CRUD for one table. Writes stamp created_by/updated_by and
 * the timestamps, and fire wedevs_pm_created/updated/deleting/deleted with
 * the model, as the old ORM base model did.
 */
abstract class Base_Store implements Data_Store {

    /**
     * Model class, a Base_Model.
     *
     * @var string
     */
    protected $model;

    /**
     * @param array $data Column values; only the model's FIELDS are written.
     *
     * @return int New id, or 0 on failure.
     */
    public function create( array $data ) {
        global $wpdb;

        $model   = $this->model;
        $now     = current_time( 'mysql' );
        $user_id = get_current_user_id();
        $row     = $this->only_fields( $data );

        if ( in_array( 'created_by', $model::FIELDS, true ) ) {
            $row['created_by'] = $user_id;
            $row['updated_by'] = $user_id;
        }

        if ( $model::TIMESTAMPS ) {
            $row['created_at'] = $now;
            $row['updated_at'] = $now;
        }

        if ( ! $wpdb->insert( $model::table(), $row ) ) {
            return 0;
        }

        $id = (int) $wpdb->insert_id;

        do_action( 'wedevs_pm_created', $this->read( $id ) );

        return $id;
    }

    /**
     * @param int $id Row id.
     *
     * @return Base_Model|null
     */
    public function read( $id ) {
        global $wpdb;

        $id = is_scalar( $id ) ? absint( $id ) : 0;

        if ( ! $id ) {
            return null;
        }

        $model = $this->model;
        $table = esc_sql( $model::table() );
        $row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table escaped.

        return $row ? new $model( $row ) : null;
    }

    /**
     * @param int   $id   Row id.
     * @param array $data Changed column values.
     *
     * @return bool
     */
    public function update( $id, array $data ) {
        global $wpdb;

        $model = $this->model;
        $row   = $this->only_fields( $data );

        if ( in_array( 'updated_by', $model::FIELDS, true ) ) {
            $row['updated_by'] = get_current_user_id();
        }

        if ( $model::TIMESTAMPS ) {
            $row['updated_at'] = current_time( 'mysql' );
        }

        if ( false === $wpdb->update( $model::table(), $row, [ 'id' => absint( $id ) ] ) ) {
            return false;
        }

        do_action( 'wedevs_pm_updated', $this->read( $id ) );

        return true;
    }

    /**
     * @param int $id Row id.
     *
     * @return bool
     */
    public function delete( $id ) {
        global $wpdb;

        $item = $this->read( $id );

        if ( ! $item ) {
            return false;
        }

        $model = $this->model;

        do_action( 'wedevs_pm_deleting', $item );

        $deleted = (bool) $wpdb->delete( $model::table(), [ 'id' => $item->get_id() ], [ '%d' ] );

        if ( $deleted ) {
            do_action( 'wedevs_pm_deleted', $item );
        }

        return $deleted;
    }

    /**
     * @param array $args where (column => scalar|array|null), orderby, order, per_page (-1 for all), page.
     *
     * @return Base_Model[]
     */
    public function query( array $args = [] ) {
        global $wpdb;

        $model    = $this->model;
        $table    = esc_sql( $model::table() );
        $orderby  = isset( $args['orderby'] ) ? sanitize_key( $args['orderby'] ) : 'id';
        $order    = isset( $args['order'] ) && 'DESC' === strtoupper( $args['order'] ) ? 'DESC' : 'ASC';
        $per_page = isset( $args['per_page'] ) ? (int) $args['per_page'] : -1;
        $page     = max( 1, isset( $args['page'] ) ? (int) $args['page'] : 1 );
        $limit    = $per_page > 0 ? $wpdb->prepare( ' LIMIT %d OFFSET %d', $per_page, ( $page - 1 ) * $per_page ) : '';

        if ( ! in_array( $orderby, array_merge( [ 'id', 'created_at', 'updated_at' ], $model::FIELDS ), true ) ) {
            $orderby = 'id';
        }

        $rows = $wpdb->get_results( "SELECT * FROM {$table}" . $this->where( $args ) . " ORDER BY `{$orderby}` {$order}" . $limit ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table escaped, where/limit prepared, orderby allow-listed.

        return array_map( function ( $row ) use ( $model ) {
            return new $model( $row );
        }, (array) $rows );
    }

    /**
     * @param array $args Same where as query().
     *
     * @return int
     */
    public function count( array $args = [] ) {
        global $wpdb;

        $model = $this->model;
        $table = esc_sql( $model::table() );

        return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" . $this->where( $args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table escaped, where prepared.
    }

    /**
     * Prepared WHERE from $args['where']: column => scalar (=), array (IN)
     * or null (IS NULL). Columns that are not the model's are ignored.
     *
     * @param array $args Query args.
     *
     * @return string
     */
    protected function where( array $args ) {
        global $wpdb;

        $model   = $this->model;
        $columns = array_merge( [ 'id' ], $model::FIELDS );
        $parts   = [];

        foreach ( isset( $args['where'] ) ? (array) $args['where'] : [] as $column => $value ) {
            if ( ! in_array( $column, $columns, true ) ) {
                continue;
            }

            if ( null === $value ) {
                $parts[] = "`{$column}` IS NULL";
            } elseif ( is_array( $value ) ) {
                $value   = $value ? array_values( $value ) : [ 0 ];
                $parts[] = $wpdb->prepare( "`{$column}` IN (" . implode( ',', array_fill( 0, count( $value ), '%s' ) ) . ')', $value ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- column allow-listed.
            } else {
                $parts[] = $wpdb->prepare( "`{$column}` = %s", $value ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- column allow-listed.
            }
        }

        return $parts ? ' WHERE ' . implode( ' AND ', $parts ) : '';
    }

    /**
     * @param array $data Input.
     *
     * @return array Only the model's writable columns.
     */
    protected function only_fields( array $data ) {
        $model = $this->model;

        return array_intersect_key( $data, array_flip( $model::FIELDS ) );
    }
}
