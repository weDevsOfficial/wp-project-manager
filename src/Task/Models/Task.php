<?php

namespace WeDevs\PM\Task\Models;

use WeDevs\PM\Core\Abstracts\Base_Model;
use WeDevs\PM\Task\Task_Model_Trait;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * A task: a pm_tasks row. status, priority, recurrent, payable and complexity
 * read as their names and task_list as the id of the task's first list, as
 * the ORM model's accessors gave them to hooks and add-ons; get_prop() reads
 * the stored value.
 */
class Task extends Base_Model {

    use Task_Model_Trait;

    const TABLE = 'pm_tasks';

    const INCOMPLETE = 0;
    const COMPLETE   = 1;
    const PENDING    = 2;

    const FIELDS = [
        'title',
        'description',
        'estimation',
        'start_at',
        'due_date',
        'complexity',
        'priority',
        'payable',
        'recurrent',
        'status',
        'is_private',
        'project_id',
        'completed_by',
        'completed_at',
        'parent_id',
        'created_by',
        'updated_by',
    ];

    /**
     * @param string $key Column, or task_list.
     *
     * @return mixed
     */
    public function __get( $key ) {
        $maps = [
            'status'     => self::$status,
            'priority'   => self::$priorities,
            'recurrent'  => self::$recurrency,
            'payable'    => self::$payability,
            'complexity' => self::$complexity,
        ];

        if ( isset( $maps[ $key ] ) ) {
            $value = (int) $this->get_prop( $key );

            return array_key_exists( $value, $maps[ $key ] ) ? $maps[ $key ][ $value ] : $maps[ $key ][0];
        }

        // Read on every access, as the accessor did: the task may be linked after it was loaded.
        if ( 'task_list' === $key ) {
            return ( new \WeDevs\PM\Task\DataStore\Task_Store() )->list_id( $this->get_id() );
        }

        return parent::__get( $key );
    }

    /**
     * @param string $key Column, or task_list.
     *
     * @return bool
     */
    public function __isset( $key ) {
        return null !== $this->__get( $key );
    }
}
