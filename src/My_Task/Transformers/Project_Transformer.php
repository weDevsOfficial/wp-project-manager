<?php

namespace WeDevs\PM\My_Task\Transformers;

use WeDevs\PM\Project\Transformers\Project_Transformer as PTransformer;
use WeDevs\PM\Project\Models\Project;
use WeDevs\PM\Task\Controllers\Task_Controller;
use WeDevs\PM\Task\DataStore\Task_Store;

class Project_Transformer extends PTransformer
{

     protected $defaultIncludes = [
        'tasks'
    ];

    public function includeTasks( Project $item ) {
        // The tasks MyTask_Controller picked for this project, else all of them.
        $tasks = $item->relationLoaded( 'tasks' ) ? $item->getRelation( 'tasks' ) : ( new Task_Store() )->query( [ 'where' => [ 'project_id' => $item->id ] ] );

        // Only the assignees include by default here; the filter still runs on it.
        $defaults = function () {
            return [ 'assignees' ];
        };

        add_filter( 'wedevs_pm_task_transformer_default_includes', $defaults, PHP_INT_MIN );
        $data = Task_Controller::prepare_tasks( $tasks, $this->getCurrentScope()->getIdentifier( 'tasks' ) . '.' );
        remove_filter( 'wedevs_pm_task_transformer_default_includes', $defaults, PHP_INT_MIN );

        return $this->primitive( [ 'data' => $data ] );
    }
}
