<?php

namespace WeDevs\PM\Settings\DataStore;

use WeDevs\PM\Settings\Models\Task_Types;
use WeDevs\PM\Settings\Models\Task_Type_Task;
use WeDevs\PM\Core\Abstracts\Base_Store;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Task type persistence (pm_task_types and the task <-> type links in
 * pm_task_type_task).
 */
class Task_Type_Store extends Base_Store {

    /**
     * @var string
     */
    protected $model = Task_Types::class;

    /**
     * Delete a type and unlink it from its tasks.
     *
     * @param int $id Type id.
     *
     * @return bool
     */
    public function delete( $id ) {
        global $wpdb;

        if ( ! parent::delete( $id ) ) {
            return false;
        }

        $wpdb->delete( Task_Type_Task::table(), [ 'type_id' => absint( $id ) ], [ '%d' ] );

        return true;
    }

    /**
     * A task's type link.
     *
     * @param int $task_id Task id.
     *
     * @return Task_Type_Task|null
     */
    public function for_task( $task_id ) {
        global $wpdb;

        $table = esc_sql( Task_Type_Task::table() );
        $row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE task_id = %d LIMIT 1", is_scalar( $task_id ) ? absint( $task_id ) : 0 ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table escaped.

        return $row ? new Task_Type_Task( $row ) : null;
    }

    /**
     * Give a task a type.
     *
     * @param int $task_id    Task id.
     * @param int $type_id    Type id.
     * @param int $project_id Project id.
     * @param int $list_id    Task list id.
     *
     * @return void
     */
    public function link_task( $task_id, $type_id, $project_id, $list_id ) {
        global $wpdb;

        $row = [
            'type_id'    => absint( $type_id ),
            'task_id'    => absint( $task_id ),
            'list_id'    => absint( $list_id ),
            'project_id' => absint( $project_id ),
        ];

        if ( $wpdb->insert( Task_Type_Task::table(), $row, [ '%d', '%d', '%d', '%d' ] ) ) {
            do_action( 'wedevs_pm_created', new Task_Type_Task( $row ) );
        }
    }

    /**
     * Change a task's type link.
     *
     * @param int   $task_id Task id.
     * @param array $data    type_id, list_id, project_id.
     *
     * @return void
     */
    public function update_task_link( $task_id, array $data ) {
        global $wpdb;

        $data = array_map( 'absint', array_intersect_key( $data, array_flip( [ 'type_id', 'list_id', 'project_id' ] ) ) );

        if ( $data && false !== $wpdb->update( Task_Type_Task::table(), $data, [ 'task_id' => absint( $task_id ) ], '%d', [ '%d' ] ) ) {
            do_action( 'wedevs_pm_updated', $this->for_task( $task_id ) );
        }
    }

    /**
     * Unlink tasks from their types (task or sub-task deleted).
     *
     * @param int|int[] $task_ids Task ids.
     *
     * @return void
     */
    public static function unlink_tasks( $task_ids ) {
        global $wpdb;

        $ids = array_values( array_filter( array_map( 'absint', array_filter( (array) $task_ids, 'is_scalar' ) ) ) );

        if ( ! $ids ) {
            return;
        }

        $table  = esc_sql( Task_Type_Task::table() );
        $format = implode( ',', array_fill( 0, count( $ids ), '%d' ) );

        $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE task_id IN ($format)", $ids ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- table escaped, ids prepared.
    }
}
