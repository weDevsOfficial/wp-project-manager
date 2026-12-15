<?php

namespace WeDevs\PM\Common\DataStore;

use WeDevs\PM\Common\Models\Meta;
use WeDevs\PM\Core\Abstracts\Base_Model;
use WeDevs\PM\Core\Abstracts\Base_Store;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * pm_meta persistence. meta_value is written serialized (unless it already
 * is) and read unserialized, as the ORM mutators did.
 */
class Meta_Store extends Base_Store {

    /**
     * @var string
     */
    protected $model = Meta::class;

    /**
     * Rows of one item in id order.
     *
     * @param string $entity_type Entity type.
     * @param int    $entity_id   Entity id.
     *
     * @return Meta[]
     */
    public function for_entity( $entity_type, $entity_id ) {
        return $this->query( [ 'where' => [ 'entity_type' => $entity_type, 'entity_id' => $entity_id ] ] );
    }

    /**
     * For many projects, the first row of a key whose entity is the project
     * itself (entity_id = project_id = the id), as wedevs_pm_get_meta( $id, $id, ... ) reads one.
     *
     * @param string $entity_type Entity type.
     * @param string $key         meta_key.
     * @param int[]  $project_ids Project ids.
     *
     * @return Meta[] Project id => row; projects without the row are left out.
     */
    public function of_projects( $entity_type, $key, array $project_ids ) {
        $project_ids = array_values( array_unique( array_filter( array_map( 'absint', $project_ids ) ) ) );
        $rows        = [];

        if ( ! $project_ids ) {
            return [];
        }

        foreach ( $this->query( [ 'where' => [ 'entity_id' => $project_ids, 'entity_type' => $entity_type, 'meta_key' => $key, 'project_id' => $project_ids ] ] ) as $meta ) { // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- pm_meta column, not a WP meta query.
            if ( (int) $meta->entity_id === (int) $meta->project_id && ! isset( $rows[ (int) $meta->entity_id ] ) ) {
                $rows[ (int) $meta->entity_id ] = $meta;
            }
        }

        return $rows;
    }

    /**
     * Rows of one key in a project (kanban automation, ...), in id order.
     *
     * @param int    $project_id  Project id.
     * @param string $entity_type Entity type.
     * @param string $key         meta_key.
     *
     * @return array[] Rows as arrays, meta_value unserialized.
     */
    public function rows_of_key( $project_id, $entity_type, $key ) {
        return array_map( function ( Meta $meta ) {
            return $meta->to_array();
        }, $this->query( [ 'where' => [ 'project_id' => $project_id, 'entity_type' => $entity_type, 'meta_key' => $key ] ] ) ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- pm_meta column.
    }

    /**
     * Highest meta_value of an item's key, compared as the column stores it
     * (text), as the ORM's max() read it.
     *
     * @param string $entity_type Entity type.
     * @param int    $entity_id   Entity id.
     * @param string $key         meta_key.
     *
     * @return string|null
     */
    public function max_value( $entity_type, $entity_id, $key ) {
        global $wpdb;

        $table = esc_sql( Meta::table() );

        return $wpdb->get_var( $wpdb->prepare( "SELECT MAX(meta_value) FROM {$table} WHERE entity_id = %s AND entity_type = %s AND meta_key = %s", $entity_id, $entity_type, $key ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table escaped.
    }

    /**
     * meta_value changes only when its stored (serialized) form differs, as
     * the ORM's dirty check compared it.
     *
     * @param Base_Model $item Stored row.
     * @param array      $data New column values.
     *
     * @return Base_Model
     */
    public function update_item( Base_Model $item, array $data ) {
        if ( array_key_exists( 'meta_value', $data ) && self::same_value( self::stored_form( $data['meta_value'] ), maybe_serialize( $item->get_prop( 'meta_value' ) ) ) ) {
            unset( $data['meta_value'] );
        }

        return parent::update_item( $item, $data );
    }

    /**
     * @param array $data Input.
     *
     * @return array
     */
    protected function only_fields( array $data ) {
        $row = parent::only_fields( $data );

        if ( array_key_exists( 'meta_value', $row ) ) {
            $row['meta_value'] = self::stored_form( $row['meta_value'] );
        }

        return $row;
    }

    /**
     * @param mixed $value Value.
     *
     * @return mixed The value as written to the column.
     */
    private static function stored_form( $value ) {
        return is_serialized( $value ) ? $value : maybe_serialize( $value );
    }
}
