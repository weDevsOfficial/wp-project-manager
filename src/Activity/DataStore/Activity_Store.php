<?php

namespace WeDevs\PM\Activity\DataStore;

use WeDevs\PM\Activity\Models\Activity;
use WeDevs\PM\Core\Abstracts\Base_Store;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * pm_activities persistence. meta is written serialized, and only when it
 * is not empty, as the ORM mutator did.
 */
class Activity_Store extends Base_Store {

    /**
     * @var string
     */
    protected $model = Activity::class;

    /**
     * The newest activity of a resource.
     *
     * @param string $resource_type Resource type.
     * @param int    $resource_id   Resource id.
     *
     * @return Activity|null
     */
    public function latest( $resource_type, $resource_id ) {
        return $this->find_first( [ 'resource_type' => $resource_type, 'resource_id' => $resource_id ], 'created_at', 'DESC' );
    }

    /**
     * A batch of the dashboard feed: these actions since $from, newest first.
     *
     * @param string[]   $actions     Actions.
     * @param string     $from        Earliest created_at.
     * @param int[]|null $project_ids Projects, or null for all.
     * @param int        $offset      Rows to skip.
     * @param int        $limit       Rows to return.
     *
     * @return Activity[]
     */
    public function feed( array $actions, $from, $project_ids, $offset, $limit ) {
        global $wpdb;

        $actions = array_values( array_filter( $actions, 'is_scalar' ) );

        if ( ! $actions ) {
            return [];
        }

        $table = esc_sql( Activity::table() );
        $where = $wpdb->prepare( 'action IN (' . implode( ',', array_fill( 0, count( $actions ), '%s' ) ) . ') AND created_at >= %s', array_merge( $actions, [ $from ] ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders -- placeholders built from the count.

        if ( null !== $project_ids ) {
            $project_ids = array_map( 'absint', (array) $project_ids );
            $where      .= ' AND project_id IN (' . implode( ',', $project_ids ? $project_ids : [ 0 ] ) . ')';
        }

        $rows = $wpdb->get_results( "SELECT * FROM {$table} WHERE {$where} ORDER BY created_at DESC, id DESC" . $wpdb->prepare( ' LIMIT %d OFFSET %d', $limit, $offset ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- table escaped, where prepared, ids absint.

        return array_map( function ( $row ) {
            return new Activity( $row );
        }, (array) $rows );
    }

    /**
     * @param array $data Input.
     *
     * @return array
     */
    protected function only_fields( array $data ) {
        $row = parent::only_fields( $data );

        if ( array_key_exists( 'meta', $row ) ) {
            if ( empty( $row['meta'] ) ) {
                unset( $row['meta'] );
            } else {
                $row['meta'] = serialize( $row['meta'] ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- the stored format, read back with wedevs_pm_safe_unserialize().
            }
        }

        return $row;
    }
}
