<?php

namespace WeDevs\PM\Core\Abstracts;

use WeDevs\PM\Core\Contracts\Data_Store;
use WeDevs\PM\Activity\Activity_Log;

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
     * Column => value every row of this store has, such as the pm_boards type.
     * Reads and queries filter on it, inserts write it.
     *
     * @var array
     */
    protected $scope = [];

    /**
     * @param array $data Column values; only the model's FIELDS are written.
     *
     * @return int New id, or 0 on failure.
     */
    public function create( array $data ) {
        $item = $this->create_item( $data );

        return $item ? $item->get_id() : 0;
    }

    /**
     * Insert a row and return it as written. The table's defaults are not in
     * it, as with the ORM's create(), so responses built from it keep their
     * old shape.
     *
     * @param array $data   Column values; only the model's FIELDS are written.
     * @param bool  $events False writes created_by/updated_by and any given
     *                      created_at/updated_at as they are, and fires no hooks.
     *
     * @return Base_Model|null
     */
    public function create_item( array $data, $events = true ) {
        global $wpdb;

        $model   = $this->model;
        $now     = current_time( 'mysql' );
        $user_id = get_current_user_id();
        $row     = array_merge( $this->only_fields( $data ), $this->scope );

        if ( $events && in_array( 'created_by', $model::FIELDS, true ) ) {
            $row['created_by'] = $user_id;
            $row['updated_by'] = $user_id;
        }

        if ( $model::TIMESTAMPS ) {
            $row['created_at'] = ! $events && ! empty( $data['created_at'] ) ? $data['created_at'] : $now;
            $row['updated_at'] = ! $events && ! empty( $data['updated_at'] ) ? $data['updated_at'] : $now;
        }

        if ( ! $wpdb->insert( $model::table(), $row ) ) {
            return null;
        }

        $item = new $model( array_merge( $row, [ 'id' => (int) $wpdb->insert_id ] ) );

        if ( $events ) {
            do_action( 'wedevs_pm_created', $item );
            Activity_Log::entry( $item, 'created' );
        }

        return $item;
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
        $row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ) . $this->scope_sql( ' AND ' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- table escaped, scope prepared.

        return $row ? new $model( $row ) : null;
    }

    /**
     * A row only when it belongs to the project: ids from a route are bound to
     * the route's project this way (IDOR guard).
     *
     * @param int $id         Row id.
     * @param int $project_id Project id.
     *
     * @return Base_Model|null
     */
    public function in_project( $id, $project_id ) {
        $project_id = is_scalar( $project_id ) ? absint( $project_id ) : 0;
        $item       = $project_id ? $this->read( $id ) : null;

        return $item && (int) $item->project_id === $project_id ? $item : null;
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

        // The author of a row never changes on update.
        unset( $row['created_by'] );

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
     * Write changed values the way the ORM's update() did: only columns whose
     * value changed are written, and only then are updated_by/updated_at
     * stamped and the update hooks fired.
     *
     * @param Base_Model $item Stored row.
     * @param array      $data New column values.
     *
     * @return Base_Model The stored row with the new values over it.
     */
    public function update_item( Base_Model $item, array $data ) {
        global $wpdb;

        $model   = $this->model;
        $old     = $item->to_array();
        $fields  = $this->only_fields( $data );

        // The author of a row never changes on update (an equal value is kept, as the response echoes it).
        if ( array_key_exists( 'created_by', $fields ) && ! self::same_value( $fields['created_by'], isset( $old['created_by'] ) ? $old['created_by'] : null ) ) {
            unset( $fields['created_by'] );
        }

        $changes = array_filter( $fields, function ( $value, $key ) use ( $old ) {
            return ! array_key_exists( $key, $old ) || ! self::same_value( $value, $old[ $key ] );
        }, ARRAY_FILTER_USE_BOTH );

        if ( ! $changes ) {
            return new $model( array_merge( $old, $fields ) );
        }

        if ( in_array( 'updated_by', $model::FIELDS, true ) ) {
            $fields['updated_by'] = $changes['updated_by'] = get_current_user_id();
        }

        if ( $model::TIMESTAMPS ) {
            $fields['updated_at'] = $changes['updated_at'] = current_time( 'mysql' );
        }

        $new = new $model( array_merge( $old, $fields ) );

        if ( false !== $wpdb->update( $model::table(), $changes, [ 'id' => $item->get_id() ] ) ) {
            // The stored row comes second, for listeners that compared against the ORM's original values.
            do_action( 'wedevs_pm_updated', $new, $item );
            Activity_Log::entry( $new, 'updated', $item );
        }

        return $new;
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
        Activity_Log::entry( $item, 'deleting' );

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

        $rows = $wpdb->get_results( "SELECT * FROM {$table}" . $this->where( $args ) . " ORDER BY `{$orderby}` {$order}" . $limit ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- table escaped, where/limit prepared, orderby allow-listed.

        return array_map( function ( $row ) use ( $model ) {
            return new $model( $row );
        }, (array) $rows );
    }

    /**
     * Delete the rows matching $where (as query()'s where) without hooks, as
     * the ORM's query-builder deletes did. An empty $where deletes nothing.
     *
     * @param array $where Column => value.
     *
     * @return void
     */
    public function delete_where( array $where ) {
        global $wpdb;

        $model = $this->model;
        $table = esc_sql( $model::table() );
        $sql   = $this->where( [ 'where' => $where ] );

        if ( ! $where || '' === $sql ) {
            return;
        }

        $wpdb->query( "DELETE FROM {$table}{$sql}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table escaped, where prepared.
    }

    /**
     * The first row matching $where, as the ORM's where()->first() read it.
     *
     * @param array  $where   Column => value, as query()'s where.
     * @param string $orderby Column.
     * @param string $order   ASC or DESC.
     * @param string $extra   Prepared condition from code (" AND ..."), or ''.
     *
     * @return Base_Model|null
     */
    public function find_first( array $where, $orderby = 'id', $order = 'ASC', $extra = '' ) {
        $items = $this->query( [
            'where'    => $where,
            'extra'    => $extra,
            'orderby'  => $orderby,
            'order'    => $order,
            'per_page' => 1,
        ] );

        return $items ? $items[0] : null;
    }

    /**
     * The first row with these values, or a new one written with them, as
     * the ORM's firstOrCreate() did (hooks fire only on create).
     *
     * @param array $attributes Column => value.
     *
     * @return Base_Model|null
     */
    public function find_or_create( array $attributes ) {
        $item = $this->find_first( $attributes );

        return $item ? $item : $this->create_item( $attributes );
    }

    /**
     * Update the rows matching $where without hooks, as the ORM's query
     * builder update() did: updated_at is stamped, updated_by is not.
     *
     * @param array  $where Column => value, as query()'s where; empty updates nothing.
     * @param array  $data  New column values.
     * @param string $extra Prepared condition from code (" AND ..."), or ''.
     *
     * @return void
     */
    public function update_where( array $where, array $data, $extra = '' ) {
        global $wpdb;

        $model = $this->model;
        $table = esc_sql( $model::table() );
        $row   = $this->only_fields( $data );
        $sql   = $this->where( [ 'where' => $where, 'extra' => $extra ] );

        if ( ! $where || ! $row || '' === $sql ) {
            return;
        }

        if ( $model::TIMESTAMPS ) {
            // The builder stamped PHP's clock, which WordPress keeps in UTC.
            $row['updated_at'] = current_time( 'mysql', true );
        }

        $set = [];

        foreach ( $row as $column => $value ) {
            $set[] = null === $value ? "`{$column}` = NULL" : $wpdb->prepare( "`{$column}` = %s", $value ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- column allow-listed.
        }

        $wpdb->query( "UPDATE {$table} SET " . implode( ', ', $set ) . $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- table escaped, values and where prepared.
    }

    /**
     * Insert rows as given, without hooks or timestamps, as the ORM's
     * query-builder insert() did.
     *
     * @param array[] $rows Column => value per row; columns other than the
     *                      model's, the timestamps and the scope are dropped.
     *
     * @return void
     */
    public function insert_rows( array $rows ) {
        global $wpdb;

        $model   = $this->model;
        $columns = array_flip( array_merge( $model::FIELDS, [ 'created_at', 'updated_at' ], array_keys( $this->scope ) ) );

        foreach ( $rows as $row ) {
            $row = array_intersect_key( (array) $row, $columns );

            if ( $row ) {
                $wpdb->insert( $model::table(), $row );
            }
        }
    }

    /**
     * Delete the rows matching $where one by one with their hooks, as the
     * ORM's destroy() and per-model delete() did. An empty $where deletes nothing.
     *
     * @param array $where Column => value, as query()'s where.
     *
     * @return void
     */
    public function delete_each( array $where ) {
        if ( ! $where ) {
            return;
        }

        foreach ( $this->query( [ 'where' => $where ] ) as $item ) {
            $this->delete( $item->get_id() );
        }
    }

    /**
     * A page of rows with the total, counted first as the ORM's paginate() did.
     *
     * @param array  $where    Column => value, as query()'s where.
     * @param int    $per_page Page size, 0 or less for all.
     * @param int    $page     1-based page.
     * @param string $order    ORDER BY clause from code, or '' for none.
     * @param string $extra    Prepared condition from code (" AND ..."), or ''.
     *
     * @return array { items: Base_Model[], total: int }
     */
    public function paginate( array $where, $per_page = 0, $page = 1, $order = '', $extra = '' ) {
        global $wpdb;

        $model = $this->model;
        $table = esc_sql( $model::table() );
        $sql   = $this->where( [ 'where' => $where, 'extra' => $extra ] );
        $total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}{$sql}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table escaped, conditions prepared.

        if ( ! $total ) {
            return [ 'items' => [], 'total' => 0 ];
        }

        $order = '' === $order ? '' : ' ORDER BY ' . $order;
        $limit = $per_page > 0 ? $wpdb->prepare( ' LIMIT %d OFFSET %d', $per_page, ( max( 1, (int) $page ) - 1 ) * $per_page ) : '';
        $rows  = $wpdb->get_results( "SELECT * FROM {$table}{$sql}{$order}{$limit}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table escaped, conditions and limit prepared, order from code.

        return [
            'items' => array_map( function ( $row ) use ( $model ) {
                return new $model( $row );
            }, (array) $rows ),
            'total' => $total,
        ];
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

        return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" . $this->where( $args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- table escaped, where prepared.
    }

    /**
     * Prepared WHERE from $args['where']: column => scalar (=), array (IN)
     * or null (IS NULL). Columns that are not the model's are ignored.
     * $args['extra'] is a prepared condition from code (" AND ...") added to it.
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

        if ( $this->scope ) {
            $parts[] = $this->scope_sql( '' );
        }

        $extra = isset( $args['extra'] ) ? (string) $args['extra'] : '';

        return $parts || '' !== $extra ? ' WHERE ' . ( $parts ? implode( ' AND ', $parts ) : '1 = 1' ) . $extra : '';
    }

    /**
     * Prepared condition on the store's scope columns, or '' without a scope.
     *
     * @param string $glue Text put before the condition.
     *
     * @return string
     */
    protected function scope_sql( $glue ) {
        global $wpdb;

        $parts = [];

        foreach ( $this->scope as $column => $value ) {
            $parts[] = $wpdb->prepare( '`' . sanitize_key( $column ) . '` = %s', $value ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- column from code.
        }

        return $parts ? $glue . implode( ' AND ', $parts ) : '';
    }

    /**
     * pm_meta of one item as meta_key => value, values unserialized as the
     * Meta model read them; a later row wins a repeated key.
     *
     * @param string $entity_type Entity type.
     * @param int    $entity_id   Entity id.
     *
     * @return array
     */
    public function meta_values( $entity_type, $entity_id ) {
        global $wpdb;

        $table  = esc_sql( wedevs_pm_tb_prefix() . 'pm_meta' );
        $values = [];
        $rows   = $wpdb->get_results( $wpdb->prepare( "SELECT meta_key, meta_value FROM {$table} WHERE entity_id = %d AND entity_type = %s ORDER BY id", $entity_id, $entity_type ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table escaped.

        foreach ( (array) $rows as $row ) {
            $values[ $row->meta_key ] = wedevs_pm_safe_unserialize( $row->meta_value );
        }

        return $values;
    }

    /**
     * read() of many ids in one query.
     *
     * @param int[] $ids Ids.
     *
     * @return Base_Model[] Id => row; missing ids are left out.
     */
    public function read_many( array $ids ) {
        $ids  = array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) );
        $rows = [];

        foreach ( $ids ? $this->query( [ 'where' => [ 'id' => $ids ] ] ) : [] as $row ) {
            $rows[ $row->get_id() ] = $row;
        }

        return $rows;
    }

    /**
     * Row counts per value of $column, for many values in one grouped query.
     *
     * @param string $column Column to group by (the model's).
     * @param int[]  $ids    Values of $column.
     * @param array  $where  More conditions, as query()'s where.
     * @param string $extra  Prepared condition from code (" AND ..."), or ''.
     *
     * @return int[] Value => count; values without rows are left out.
     */
    public function count_by( $column, array $ids, array $where = [], $extra = '' ) {
        global $wpdb;

        $model = $this->model;
        $ids   = array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) );

        if ( ! $ids || ! in_array( $column, array_merge( [ 'id' ], $model::FIELDS ), true ) ) {
            return [];
        }

        $table            = esc_sql( $model::table() );
        $where[ $column ] = $ids;
        $rows             = $wpdb->get_results( "SELECT `{$column}` AS k, COUNT(*) AS n FROM {$table}" . $this->where( [ 'where' => $where, 'extra' => $extra ] ) . " GROUP BY `{$column}`" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- table escaped, column allow-listed, where prepared.
        $counts           = [];

        foreach ( (array) $rows as $row ) {
            $counts[ (int) $row->k ] = (int) $row->n;
        }

        return $counts;
    }

    /**
     * The first row (by id) per value of $column, for many values in one query,
     * as find_first() reads one.
     *
     * @param string $column Column (the model's).
     * @param int[]  $ids    Values of $column.
     * @param array  $where  More conditions, as query()'s where.
     *
     * @return Base_Model[] Value => row; values without rows are left out.
     */
    public function first_of( $column, array $ids, array $where = [] ) {
        $ids   = array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) );
        $first = [];

        if ( ! $ids ) {
            return [];
        }

        $where[ $column ] = $ids;

        foreach ( $this->query( [ 'where' => $where ] ) as $row ) {
            if ( ! isset( $first[ (int) $row->get_prop( $column ) ] ) ) {
                $first[ (int) $row->get_prop( $column ) ] = $row;
            }
        }

        return $first;
    }

    /**
     * meta_values() of many items in one query.
     *
     * @param string $entity_type Entity type.
     * @param int[]  $entity_ids  Entity ids.
     *
     * @return array Entity id => [ meta_key => value ]; items without meta are left out.
     */
    public function meta_values_of( $entity_type, array $entity_ids ) {
        global $wpdb;

        $entity_ids = array_values( array_unique( array_filter( array_map( 'absint', $entity_ids ) ) ) );

        if ( ! $entity_ids ) {
            return [];
        }

        $table  = esc_sql( wedevs_pm_tb_prefix() . 'pm_meta' );
        $values = [];
        $rows   = $wpdb->get_results( $wpdb->prepare( "SELECT entity_id, meta_key, meta_value FROM {$table} WHERE entity_type = %s AND entity_id IN (" . implode( ',', $entity_ids ) . ') ORDER BY id', $entity_type ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- table escaped, absint ids.

        foreach ( (array) $rows as $row ) {
            $values[ (int) $row->entity_id ][ $row->meta_key ] = wedevs_pm_safe_unserialize( $row->meta_value );
        }

        return $values;
    }

    /**
     * Same value as stored, by the ORM's rule: identical, or both numeric and
     * equal as strings.
     *
     * @param mixed $value  New value.
     * @param mixed $stored Stored value.
     *
     * @return bool
     */
    protected static function same_value( $value, $stored ) {
        if ( $value === $stored ) {
            return true;
        }

        return null !== $value && is_numeric( $value ) && is_numeric( $stored ) && 0 === strcmp( (string) $value, (string) $stored );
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
