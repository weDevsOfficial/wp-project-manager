<?php

namespace WeDevs\PM\Project\Transformers;

use WeDevs\PM\Project\Models\Project;
use League\Fractal\TransformerAbstract;
use WeDevs\PM\Category\DataStore\Category_Store;
use WeDevs\PM\Category\REST\Categories_Controller;
use WeDevs\PM\User\Transformers\User_Transformer;
use WeDevs\PM\Common\Traits\Resource_Editors;
use WeDevs\PM\Task_List\Controllers\Task_List_Controller;
use WeDevs\PM\Task_List\DataStore\Task_List_Store;
use WeDevs\PM\Task\Controllers\Task_Controller;
use WeDevs\PM\Task\DataStore\Task_Store;
use WeDevs\PM\Common\Privacy;
use Carbon\Carbon;
use WeDevs\PM\Task\Models\Task;
use WeDevs\PM\Comment\DataStore\Comment_Store;
use WeDevs\PM\File\DataStore\File_Store;
use WeDevs\PM\Milestone\Controllers\Milestone_Controller;
use WeDevs\PM\Milestone\DataStore\Milestone_Store;
use WeDevs\PM\Discussion_Board\Controllers\Discussion_Board_Controller;
use WeDevs\PM\Discussion_Board\DataStore\Discussion_Board_Store;

class Project_Transformer extends TransformerAbstract {

    use Resource_Editors;

    protected $defaultIncludes = [
        'creator', 'updater', 'categories', 'assignees', 'meta'
    ];

    protected $availableIncludes = [
        'overview_graph', 'task_lists', 'tasks'
    ];

    public function transform( Project $item ) { 
        $listmeta = wedevs_pm_get_meta($item->id, $item->id, 'task_list', 'list-inbox');
        if($listmeta) {
            $listmeta = $listmeta->meta_value;
        }else {
            $listmeta = 0;
        }
        
        $data = [
            'id'                  => (int) $item->id,
            'title'               => html_entity_decode( (string) $item->title, ENT_QUOTES, 'UTF-8' ),
            'description'         => [ 'html' => wedevs_pm_get_content( $item->description ), 'content' => $item->description ],
            'status'              => $item->status,
            'budget'              => $item->budget,
            'pay_rate'            => $item->pay_rate,
            'est_completion_date' => wedevs_pm_format_date( $item->est_completion_date ),
            'color_code'          => $item->color_code,
            'order'               => $item->order,
            'projectable_type'    => $item->projectable_type,
            'favourite'           => !empty($item->favourite) ? (boolean) $item->favourite->meta_value: false,
            'created_at'          => wedevs_pm_format_date( $item->created_at ),
            'updated_at'          => wedevs_pm_format_date( $item->updated_at ),
            'completed_at'        => wedevs_pm_format_date( $item->completed_at ),
            'list_inbox'          => (int) $listmeta,
        ];
        return apply_filters( "wedevs_pm_project_transformer", $data, $item );
    }

    /**
     * Getter for defaultIncludes.
     *
     * @return array
     */
    public function getDefaultIncludes()
    {
        return apply_filters( "wedevs_pm_project_transformer_default_includes", $this->defaultIncludes );
    }

    public function includeMeta (Project $item) {

        return $this->item($item, function ($item) {
            $tasks                  = new Task_Store();
            // Private lists and tasks the user may not see are not counted.
            $visible                = Privacy::where_visible( 'task', 'id' );
            $task_count             = $tasks->count( [ 'where' => [ 'project_id' => $item->id, 'parent_id' => 0 ], 'extra' => $visible ] );
            $complete_tasks_count   = $tasks->count( [ 'where' => [ 'project_id' => $item->id, 'parent_id' => 0, 'status' => Task::COMPLETE ], 'extra' => $visible ] );
            // The old query added status = 0 to the status = 1 one, so this has always been 0.
            $incomplete_tasks_count = 0;
            $subtask_count          = $tasks->count( [ 'where' => [ 'project_id' => $item->id ], 'extra' => ' AND parent_id != 0' ] );
            // Private discussions, milestones and files the user may not see are not counted.
            $private_files          = ( new File_Store() )->private_ids( $item->id );

            return[
                'total_task_lists'        => ( new Task_List_Store() )->count( [ 'where' => [ 'project_id' => $item->id ], 'extra' => Privacy::where_visible( 'task_list', 'id' ) ] ),
                'total_tasks'             => $task_count,
                'total_complete_tasks'    => $complete_tasks_count,
                'total_incomplete_tasks'  => $incomplete_tasks_count,
                'total_subtasks'          => $subtask_count,
                'total_discussion_boards' => ( new Discussion_Board_Store() )->count( [ 'where' => [ 'project_id' => $item->id ], 'extra' => Discussion_Board_Controller::privacy_sql() ] ),
                'total_milestones'        => ( new Milestone_Store() )->count( [ 'where' => [ 'project_id' => $item->id ], 'extra' => Milestone_Controller::privacy_sql() ] ),
                'total_comments'          => ( new Comment_Store() )->count( [ 'where' => [ 'project_id' => $item->id ], 'extra' => " AND commentable_type != 'task_activity'" ] ),
                'total_files'             => ( new File_Store() )->count( [ 'where' => [ 'project_id' => $item->id ], 'extra' => $private_files ? ' AND id NOT IN (' . implode( ',', array_map( 'intval', $private_files ) ) . ')' : '' ] ),
                'total_activities'        => ( new \WeDevs\PM\Activity\DataStore\Activity_Store() )->count( [ 'where' => [ 'project_id' => $item->id ] ] ),
            ];
        });
    }

    public function includeTaskLists ( Project $item ) {
        global $wpdb;

        $scope = $this->getCurrentScope()->getIdentifier( 'task_lists' ) . '.';
        // Private lists stay out unless the user made them, as in the lists endpoint.
        $extra = Privacy::where_visible( 'task_list', 'id', $wpdb->prepare( 'created_by = %d', get_current_user_id() ) );

        return $this->primitive( [ 'data' => array_map( function ( $list ) use ( $scope ) {
            return Task_List_Controller::prepare_list( $list, $scope );
        }, ( new Task_List_Store() )->query( [ 'where' => [ 'project_id' => $item->id ], 'extra' => $extra ] ) ) ] );
    }

    public function includeTasks ( Project $item ) {
        // Private tasks and tasks of private lists stay out, as in the tasks endpoint.
        $tasks = ( new Task_Store() )->query( [ 'where' => [ 'project_id' => $item->id ], 'extra' => Privacy::where_visible( 'task', 'id' ) ] );

        return $this->primitive( [ 'data' => Task_Controller::prepare_tasks( $tasks, $this->getCurrentScope()->getIdentifier( 'tasks' ) . '.' ) ] );
    }

    public function includeOverviewGraph( Project $item ) {
        $today     = gmdate( 'Y-m-d', strtotime( current_time( 'mysql' ) ) );
        $first_day = gmdate( 'Y-m-d', strtotime('-1 month') );

        $graph_data = [];

        $tasks = array_map( function ( $task ) {
            return $task->to_array();
        }, ( new Task_Store() )->query( [
            'where' => [ 'project_id' => $item->id ],
            'extra' => $GLOBALS['wpdb']->prepare( ' AND created_at >= %s', $first_day ),
        ] ) );

        $task_groups = [];

        foreach ( $tasks as $key => $task ) {
            $created_date = gmdate( 'Y-m-d', strtotime( $task['created_at'] ) );
            $task_groups[$created_date][] = $task;
        }

        $activities = array_map( function ( $activity ) {
            return $activity->to_array();
        }, ( new \WeDevs\PM\Activity\DataStore\Activity_Store() )->query( [
            'where' => [ 'project_id' => $item->id ],
            'extra' => $GLOBALS['wpdb']->prepare( ' AND created_at >= %s', $first_day ),
        ] ) );

        $activity_groups = [];

        foreach ( $activities as $key => $activity ) {
            $created_date = gmdate( 'Y-m-d', strtotime( $activity['created_at'] ) );
            $activity_groups[$created_date][] = $activity;
        }

        for ( $dt = $first_day; $dt<=$today; $dt = gmdate('Y-m-d', strtotime( $dt . '+1 day' ) ) ) {
            $graph_data[] = [
                'date_time'  => wedevs_pm_format_date( $dt ),
                'tasks'      => empty( $task_groups[$dt] ) ? 0 : count( $task_groups[$dt] ),
                'activities' => empty( $activity_groups[$dt] ) ? 0 : count( $activity_groups[$dt] )
            ];
        }

        return $this->collection( $graph_data, new Overview_Graph_Transformer );
    }

    public function includeCategories( Project $item ) {
        $categories = ( new Category_Store() )->for_project( $item->id );

        return $this->collection( $categories, [ Categories_Controller::class, 'prepare_category' ] );
    }

    public function includeAssignees( Project $item ) {
        $assignees = $item->assignees;

        return $this->collection( $assignees, new User_Transformer( $item->id ) );
    }
}
