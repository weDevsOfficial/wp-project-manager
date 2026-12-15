<?php

namespace WeDevs\PM\Project\Models;

use ArrayAccess;
use WeDevs\PM\Core\Abstracts\Base_Model;
use WeDevs\PM\Project\Project_Status;
use WeDevs\PM\Common\DataStore\Meta_Store;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * A project: a pm_projects row. status reads as its name and favourite as the
 * current user's favourite_project meta row, as the ORM model's accessors gave
 * them to hooks and add-ons; get_prop() reads the stored value. ArrayAccess
 * because templates and add-ons read a project as $project['title'] too.
 */
class Project extends Base_Model implements ArrayAccess {

    use Project_Status;

    const TABLE = 'pm_projects';

    const INCOMPLETE = 0;
    const COMPLETE   = 1;
    const PENDING    = 2;
    const ARCHIVED   = 3;

    const FIELDS = [
        'title',
        'description',
        'status',
        'budget',
        'pay_rate',
        'est_completion_date',
        'color_code',
        'order',
        'projectable_type',
        'completed_at',
        'created_by',
        'updated_by',
    ];

    /**
     * @param string $key Column, or favourite.
     *
     * @return mixed
     */
    public function __get( $key ) {
        if ( 'status' === $key ) {
            $value = (int) $this->get_prop( 'status' );

            return array_key_exists( $value, self::$status ) ? self::$status[ $value ] : self::$status[0];
        }

        if ( 'favourite' === $key ) {
            return ( new Meta_Store() )->find_first( [
                'project_id'  => $this->get_id(),
                'meta_key'    => 'favourite_project', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- pm_meta column.
                'entity_type' => 'project',
                'entity_id'   => get_current_user_id(),
            ] );
        }

        return parent::__get( $key );
    }

    /**
     * @param string $key Column, or favourite.
     *
     * @return bool
     */
    public function __isset( $key ) {
        return null !== $this->__get( $key );
    }

    /**
     * The row as the ORM's toArray() gave it (to the wedevs_cpm_project_*
     * hooks): id as an int, status as its name.
     *
     * @return array
     */
    public function toArray() {
        $data = $this->to_array();

        foreach ( [ 'id', 'status' ] as $key ) {
            if ( isset( $data[ $key ] ) ) {
                $data[ $key ] = $this->__get( $key );
            }
        }

        return $data;
    }

    /**
     * @param mixed $offset Column.
     *
     * @return bool
     */
    #[\ReturnTypeWillChange]
    public function offsetExists( $offset ) {
        return $this->__isset( $offset );
    }

    /**
     * @param mixed $offset Column.
     *
     * @return mixed
     */
    #[\ReturnTypeWillChange]
    public function offsetGet( $offset ) {
        return $this->__get( $offset );
    }

    /**
     * @param mixed $offset Column.
     * @param mixed $value  Value.
     *
     * @return void
     */
    #[\ReturnTypeWillChange]
    public function offsetSet( $offset, $value ) {
        $this->set_prop( $offset, $value );
    }

    /**
     * @param mixed $offset Column.
     *
     * @return void
     */
    #[\ReturnTypeWillChange]
    public function offsetUnset( $offset ) {
        unset( $this->data[ $offset ] );
    }
}
