<?php

namespace WeDevs\PM\Common\DataStore;

use WeDevs\PM\Common\Models\Assignee;
use WeDevs\PM\Core\Abstracts\Base_Store;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * pm_assignees persistence: users assigned to tasks.
 */
class Assignee_Store extends Base_Store {

    /**
     * @var string
     */
    protected $model = Assignee::class;

    /**
     * Assign a user to a task once, stamping assigned_at the first time.
     *
     * @param int $task_id    Task id.
     * @param int $user_id    User id.
     * @param int $project_id Project id.
     *
     * @return Assignee|null
     */
    public function assign( $task_id, $user_id, $project_id ) {
        $assignee = $this->find_or_create( [
            'task_id'     => $task_id,
            'assigned_to' => $user_id,
            'project_id'  => $project_id,
        ] );

        if ( $assignee && ! $assignee->assigned_at ) {
            // Carbon::now() as before: PHP's clock, which WordPress keeps in UTC.
            $assignee = $this->update_item( $assignee, [ 'assigned_at' => current_time( 'mysql', true ) ] );
        }

        return $assignee;
    }

    /**
     * Ids of the users assigned to a task, in assignment order, as stored
     * (strings), as the ORM relation's rows gave them.
     *
     * @param int $task_id Task id.
     *
     * @return string[]
     */
    public function user_ids( $task_id ) {
        return array_map( function ( Assignee $assignee ) {
            return $assignee->assigned_to;
        }, $this->query( [ 'where' => [ 'task_id' => $task_id ] ] ) );
    }
}
