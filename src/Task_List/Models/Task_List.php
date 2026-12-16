<?php

namespace WeDevs\PM\Task_List\Models;

use WeDevs\PM\Core\Abstracts\Base_Model;
use WeDevs\PM\Common\Traits\Board_Status;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * A task list: a pm_boards row of type task_list. status reads as its name
 * (current, archived, complete), as the ORM model's accessor gave it;
 * get_prop() reads the stored value.
 */
class Task_List extends Base_Model {

    use Board_Status;

    const TABLE = 'pm_boards';

    const FIELDS = [
        'title',
        'description',
        'order',
        'status',
        'is_private',
        'project_id',
        'created_by',
        'updated_by',
    ];

    /**
     * @param string $key Column.
     *
     * @return mixed
     */
    public function __get( $key ) {
        if ( 'status' === $key ) {
            $value = $this->get_prop( 'status' );
            $value = isset( $value ) ? (int) $value : 1;

            return array_key_exists( $value, self::$status ) ? self::$status[ $value ] : self::$status[1];
        }

        return parent::__get( $key );
    }

    /**
     * @param string $key Column.
     *
     * @return bool
     */
    public function __isset( $key ) {
        return null !== $this->__get( $key );
    }
}
