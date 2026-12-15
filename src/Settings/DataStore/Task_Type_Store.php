<?php

namespace WeDevs\PM\Settings\DataStore;

use WeDevs\PM\Settings\Models\Task_Types;
use WeDevs\PM\Settings\Models\Task_Type_Task;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Task type persistence (pm_task_types and the task <-> type links).
 */
class Task_Type_Store {

    /**
     * Newest first, one page.
     *
     * @param int $per_page Rows per page.
     *
     * @return \Illuminate\Contracts\Pagination\LengthAwarePaginator
     */
    public function paginate( $per_page ) {
        return Task_Types::orderBy( 'id', 'DESC' )->paginate( $per_page );
    }

    /**
     * @param int $id Type id.
     *
     * @return Task_Types|null
     */
    public function find( $id ) {
        return Task_Types::where( 'id', $id )->first();
    }

    /**
     * @param array $data title, description, status.
     *
     * @return Task_Types
     */
    public function create( array $data ) {
        $user_id = get_current_user_id();

        return Task_Types::create( $data + [ 'created_by' => $user_id, 'updated_by' => $user_id ] );
    }

    /**
     * @param Task_Types $type Type.
     * @param array      $data title, description.
     *
     * @return Task_Types
     */
    public function update( Task_Types $type, array $data ) {
        $type->update_model( $data );

        return $type;
    }

    /**
     * Delete a type and unlink it from its tasks.
     *
     * @param Task_Types $type Type.
     *
     * @return void
     */
    public function delete( Task_Types $type ) {
        $type->delete();
        Task_Type_Task::whereIn( 'type_id', [ $type->id ] )->delete();
    }

    /**
     * Unlink tasks from their types (task or sub-task deleted).
     *
     * @param int|int[] $task_ids Task ids.
     *
     * @return void
     */
    public static function unlink_tasks( $task_ids ) {
        Task_Type_Task::whereIn( 'task_id', (array) $task_ids )->delete();
    }
}
