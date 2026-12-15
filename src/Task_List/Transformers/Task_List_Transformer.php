<?php

namespace WeDevs\PM\Task_List\Transformers;

use WeDevs\PM\Task_List\Models\Task_List;
use League\Fractal\TransformerAbstract;
use WeDevs\PM\User\Transformers\User_Transformer;
use WeDevs\PM\Task\Transformers\Task_Transformer;
use WeDevs\PM\Comment\Controllers\Comment_Controller;
use WeDevs\PM\Comment\DataStore\Comment_Store;
use WeDevs\PM\File\Controllers\File_Controller;
use WeDevs\PM\File\DataStore\File_Store;
use WeDevs\PM\Milestone\Controllers\Milestone_Controller;
use WeDevs\PM\Milestone\DataStore\Milestone_Store;
use League\Fractal\Pagination\IlluminatePaginatorAdapter;
use WeDevs\PM\Common\Traits\Resource_Editors;
use WeDevs\PM\Task\Models\Task;
use Illuminate\Database\Capsule\Manager as DB;
use Illuminate\Pagination\Paginator;
use League\Fractal\Resource\Collection as Collection;
use WeDevs\PM\Core\Router\WP_Router;


class Task_List_Transformer extends TransformerAbstract {

    use Resource_Editors;

    protected $defaultIncludes = [
        'creator', 'updater', 'milestone'
    ];

    protected $availableIncludes = [
        'assignees',
        'tasks',
        'complete_tasks',
        'incomplete_tasks',
        'comments',
        'files',
    ];

    public function transform( Task_List $item ) { 
        $data = [
            'id'          => (int) $item->id,
            'title'       => html_entity_decode( $item->title, ENT_QUOTES, 'UTF-8' ),
            'description' => wedevs_pm_filter_content_url( $item->description ),
            'order'       => (int) $item->order,
            'status'      => $item->status,
            'created_at'  => wedevs_pm_format_date( $item->created_at ),
            'meta'        => $this->meta( $item ),
            'extra'       => true,
            'project_id'  => $item->project_id

        ];

        return apply_filters( 'wedevs_pm_task_list_transform', $data, $item );
    }

        /**
     * Getter for defaultIncludes.
     *
     * @return array
     */
    public function getDefaultIncludes()
    {
        return apply_filters( "wedevs_pm_task_list_transformer_default_includes", $this->defaultIncludes );
    }

    public function meta( Task_List $item ) {
        $meta = $item->metas()->get()->toArray();
        $meta = wp_list_pluck( $meta, 'meta_value', 'meta_key' );

        return array_merge( $meta, [
            'total_tasks'            => $item->tasks( $item->project_id )->count(),
            'total_complete_tasks'   => $item->tasks( $item->project_id )->where( 'status', Task::COMPLETE )->count(),
            'total_incomplete_tasks' => $item->tasks( $item->project_id )->where( 'status', Task::INCOMPLETE )->count(),
            'total_comments'         => ( new Comment_Store() )->count( [ 'where' => [ 'commentable_type' => 'task_list', 'commentable_id' => $item->id ] ] ),
            'totla_files'            => ( new File_Store() )->count( [ 'where' => [ 'fileable_type' => 'task_list', 'fileable_id' => $item->id ] ] ),
            'total_assignees'        => $item->assignees()->count(),
        ] );
    }

    public function includeAssignees( Task_List $item ) {
        $assignees = $item->assignees;

        return $this->collection( $assignees, new User_Transformer );
    }

    public function includeComments( Task_List $item ) {
        $request = WP_Router::$request;
        $page    = $request ? ( $request->get_param( 'comment_page' ) ?? 1 ) : 1;
        $scope   = $this->getCurrentScope()->getIdentifier( 'comments' ) . '.';

        return $this->primitive( Comment_Controller::thread( 'task_list', $item->id, $scope, (int) wedevs_pm_config( 'app.comment_per_page' ), is_scalar( $page ) ? $page : 1 ) );
    }

    public function includeFiles( Task_List $item ) {
        $request = WP_Router::$request;
        $page    = $request ? ( $request->get_param( 'file_page' ) ?? 1 ) : 1;

        return $this->primitive( File_Controller::attached_page( 'task_list', $item->id, 10, $page ) );
    }

    public function includeMilestone( Task_List $item ) {
        $milestone = ( new Milestone_Store() )->for_item( 'task_list', $item->id );

        if ( $milestone ) {
            return $this->primitive( [ 'data' => Milestone_Controller::prepare_milestone( $milestone, $this->getCurrentScope()->getIdentifier( 'milestone' ) . '.' ) ] );
        }

        return null;
    }

    public function includeTasks( Task_List $item ) {
        $tasks = $item->tasks;
        return $this->collection( $tasks, new Task_Transformer );
    }


    public function includeCompleteTasks( Task_List $item ) {
        $request        = WP_Router::$request;
        $page           = $request ? ( $request->get_param( 'complete_task_page' ) ?? 1 ) : 1;
        $per_page_count = $request ? ( $request->get_param( 'complete_task_per_page' ) ?? 0 ) : 0;

        $per_page = wedevs_pm_get_setting( 'complete_tasks_per_page' );
        $per_page = $per_page ? $per_page : 5;

        if ( intval( $per_page_count ) ) {
            $per_page = $per_page_count;
        } 

        Paginator::currentPageResolver(function () use ($page) {
            return $page;
        }); 

        $tasks = $item->tasks()
                ->where( 'status', 1 );

        $tasks = apply_filters( 'wedevs_pm_complete_task_query', $tasks,  $item->project_id, $item );
        if ( $per_page == '-1' ) {
            $per_page = $tasks->count();
        }
        $tasks =  $tasks->orderBy( wedevs_pm_tb_prefix() . 'pm_boardables.order', 'ASC' )
            ->paginate( $per_page );

        return $this->make_paginated_tasks( $tasks );
    }

    public function includeIncompleteTasks( Task_List $item ) {
        $request        = WP_Router::$request;
        $page           = $request ? ( $request->get_param( 'incomplete_task_page' ) ?? 1 ) : 1;
        $per_page_count = $request ? ( $request->get_param( 'incomplete_task_per_page' ) ?? 0 ) : 0;

        Paginator::currentPageResolver(function () use ($page) {
            return $page;
        }); 

        $per_page = wedevs_pm_get_setting( 'incomplete_tasks_per_page' );
        $per_page = $per_page ? $per_page : 5;
        
        if ( intval( $per_page_count ) ) {
            $per_page = $per_page_count;
        } 
        
        $tasks = $item->tasks()
            ->where( 'status', 0 );
        $tasks = apply_filters( 'wedevs_pm_incomplete_task_query', $tasks,  $item->project_id, $item );
        
        if ( $per_page == '-1' ) {
            $per_page = $tasks->count();
        }
        
        $tasks = $tasks->orderBy( wedevs_pm_tb_prefix() . 'pm_boardables.order', 'ASC' )
            ->paginate( $per_page );
        return $this->make_paginated_tasks( $tasks );
    }

    private function make_paginated_tasks( $tasks ) {
        $task_collection = $tasks->getCollection();
        $resource = $this->collection( $task_collection, new Task_Transformer );

        $resource->setPaginator( new IlluminatePaginatorAdapter( $tasks ) );

        return $resource;
    }
}
