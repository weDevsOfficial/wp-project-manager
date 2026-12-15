<?php

namespace WeDevs\PM\Task\Controllers;

use Reflection;
use WP_REST_Request;
use WeDevs\PM\Task\Models\Task;
use League\Fractal;
use League\Fractal\Resource\Item as Item;
use League\Fractal\Resource\Collection as Collection;
use League\Fractal\Pagination\IlluminatePaginatorAdapter;
use WeDevs\PM\Common\Traits\Transformer_Manager;
use WeDevs\PM\Task\Transformers\Task_Transformer;
use WeDevs\PM\Task\Transformers\New_Task_Transformer;
use WeDevs\PM\Task_List\Models\Task_List;
use WeDevs\PM\Project\Models\Project;
use WeDevs\PM\Common\DataStore\Boardable_Store;
use WeDevs\PM\Common\DataStore\Board_Store;
use WeDevs\PM\Common\DataStore\Assignee_Store;
use WeDevs\PM\Common\DataStore\Meta_Store;
use WeDevs\PM\Core\Abstracts\Base_Store;
use WeDevs\PM\Core\Abstracts\Base_Model;
use WeDevs\PM\Common\Traits\Request_Filter;
use WeDevs\PM\Common\Traits\Last_Activity;
use Carbon\Carbon;
use Illuminate\Pagination\Paginator;
use WeDevs\PM\Comment\DataStore\Comment_Store;
use WeDevs\PM\File\DataStore\File_Store;
use WeDevs\PM\Task_List\Transformers\Task_List_Transformer;
use WeDevs\PM\Task_List\Transformers\New_Task_List_Transformer;
use WeDevs\PM\Task_List\Transformers\List_Task_Transformer;
use WeDevs\PM\Activity\DataStore\Activity_Store;
use WeDevs\PM\Activity\Controllers\Activity_Controller;
use WeDevs\PM\Task_List\Controllers\Task_List_Controller as Task_List_Controller;
use WeDevs\PM\Settings\DataStore\Task_Type_Store;
use WeDevs\PM\Task\Helper\Task as Task_Helper;
use WeDevs\PM\Task\Observers\Task_Observer;
use WeDevs\PM\Core\Router\WP_Router;
use WeDevs\PM\REST\RestController;

class Task_Controller extends RestController {

    use Transformer_Manager, Request_Filter, Last_Activity;

    /**
     * Register this controller's REST routes (pm/v2).
     *
     * @return void
     */
    public function register_routes() {
        $this->route( 'GET', 'projects/{project_id}/tasks', 'index', [ \WeDevs\PM\Core\Permissions\Access_Project::class ] );
        $this->route( 'GET', 'tasks', [ new \WeDevs\PM\Task\Helper\Task(), 'get_tasks' ], [ \WeDevs\PM\Core\Permissions\Authentic::class ] );
        $this->route( 'GET', 'advanced/tasks', [ new \WeDevs\PM\Task\Helper\Task(), 'get_tasks' ], [ \WeDevs\PM\Core\Permissions\Authentic::class ] );
        $this->route( 'GET', 'advanced/taskscsv', [ new \WeDevs\PM\Task\Helper\Task(), 'get_taskscsv' ], [ \WeDevs\PM\Core\Permissions\Authentic::class ] );
        $this->route( 'POST', 'projects/{project_id}/tasks', 'store', [ \WeDevs\PM\Core\Permissions\Create_Task::class ], \WeDevs\PM\Task\Validators\Create_Task::class, \WeDevs\PM\Task\Sanitizers\Task_Sanitizer::class );
        $this->route( 'POST', 'projects/{project_id}/tasks/sorting', 'task_sorting', [ \WeDevs\PM\Core\Permissions\Access_Project::class ] );
        $this->route( 'GET', 'projects/{project_id}/tasks/{task_id}', 'show', [ \WeDevs\PM\Core\Permissions\Access_Project::class ] );
        $this->route( 'POST', 'projects/{project_id}/tasks/{task_id}/update', 'update', [ \WeDevs\PM\Core\Permissions\Edit_Task::class ], \WeDevs\PM\Task\Validators\Create_Task::class, \WeDevs\PM\Task\Sanitizers\Task_Sanitizer::class );
        $this->route( 'POST', 'projects/{project_id}/tasks/{task_id}/change-status', 'change_status', [ \WeDevs\PM\Core\Permissions\Complete_Task::class ] );
        $this->route( 'POST', 'projects/{project_id}/tasks/{task_id}/delete', 'destroy', [ \WeDevs\PM\Core\Permissions\Edit_Task::class ] );
        $this->route( 'PUT', 'projects/{project_id}/tasks/{task_id}/attach-users', 'attach_users', [ \WeDevs\PM\Core\Permissions\Edit_Task::class ] );
        $this->route( 'PUT', 'projects/{project_id}/tasks/{task_id}/detach-users', 'detach_users', [ \WeDevs\PM\Core\Permissions\Edit_Task::class ] );
        $this->route( 'PUT', 'projects/{project_id}/tasks/{task_id}/boards', 'attach_to_board', [ \WeDevs\PM\Core\Permissions\Edit_Task::class ] );
        $this->route( 'DELETE', 'projects/{project_id}/tasks/{task_id}/boards', 'detach_from_board', [ \WeDevs\PM\Core\Permissions\Edit_Task::class ] );
        $this->route( 'PUT', 'projects/{project_id}/tasks/reorder', 'reorder', [ \WeDevs\PM\Core\Permissions\Project_Manage_Capability::class ] );
        $this->route( 'POST', 'projects/{project_id}/tasks/privacy/{task_id}', 'privacy', [ \WeDevs\PM\Core\Permissions\Edit_Task::class ] );
        $this->route( 'POST', 'projects/{project_id}/tasks/filter', 'filter', [ \WeDevs\PM\Core\Permissions\Access_Project::class ] );
        $this->route( 'POST', 'projects/{project_id}/tasks/{task_id}/activity', 'activities', [ \WeDevs\PM\Core\Permissions\Access_Project::class ] );
        $this->route( 'POST', 'tasks/{task_id}/duplicate', 'duplicate', [ \WeDevs\PM\Core\Permissions\Edit_Task::class ] );
        $this->route( 'GET', 'projects/{project_id}/task-lists/{list_id}/more/tasks', 'load_more_tasks', [ \WeDevs\PM\Core\Permissions\Access_Project::class ] );
    }



    private static $_instance;

    public static function getInstance() {
        if ( !self::$_instance ) {
            self::$_instance = new self();
        }

        return self::$_instance;
    }

    public function index( WP_REST_Request $request ) {
        $project_id = intval( $request->get_param( 'project_id' ) );
        $per_page   = intval( $request->get_param( 'per_page' ) );
        $per_page   = $per_page ? $per_page : 5;
        $page       = intval( $request->get_param( 'page' ) );
        $search     = sanitize_text_field( $request->get_param( 's' ) );

        Paginator::currentPageResolver(function () use ($page) {
            return $page;
        });

        if ( $search ) {
            $tasks = Task::where( 'project_id', $project_id )
                ->parent()
                ->where('title', 'LIKE', '%'.$search.'%');
            
            $tasks = apply_filters( 'wedevs_pm_task_index_query', $tasks, $project_id, $request );
            
            $tasks = $tasks->orderBy( 'created_at', 'DESC')
                ->get();

            $resource = new Collection( $tasks, new Task_Transformer );
        } else {
            $tasks = Task::where( 'project_id', $project_id )
                ->parent();
            $tasks = apply_filters( 'wedevs_pm_task_index_query', $tasks, $project_id, $request );

            if ( $per_page == '-1' ) {
                $per_page = $tasks->count();
            }

            $tasks = $tasks->orderBy( 'created_at', 'DESC')
                ->paginate( $per_page );

            $task_collection = $tasks->getCollection();
            $resource = new Collection( $task_collection, new Task_Transformer );
            $resource->setPaginator( new IlluminatePaginatorAdapter( $tasks ) );
        }

        return $this->get_response( $resource );
    }

    public function show( WP_REST_Request $request ) {
        $project_id = intval( $request->get_param( 'project_id' ) );
        $task_id    = intval( $request->get_param( 'task_id' ) );

        // Bind the task to the gated project (IDOR guard).
        if ( ! Task::where( 'id', $task_id )->where( 'project_id', $project_id )->exists() ) {
            return new \WP_Error( 'pm_task', __( 'Task not found in this project.', 'wedevs-project-manager' ), [ 'status' => 404 ] );
        }

        // The index query filters private tasks and private lists (pm-pro's
        // wedevs_pm_pro_check_task_privacy on wedevs_pm_task_index_query), but a
        // fetch by id applied neither, so ids could be enumerated to read both.
        if ( ! self::can_view_task( $task_id, $project_id ) ) {
            return new \WP_Error( 'pm_task', __( 'Task not found in this project.', 'wedevs-project-manager' ), [ 'status' => 404 ] );
        }

        return $this->get_task( $task_id, $project_id, $request->get_params() );
    }

    /**
     * Whether the current user may read this task: it must not be private, and
     * the list holding it must not be private, unless the matching
     * view_private_* capability is held. Mirrors the index-query filter.
     *
     * @param int $task_id
     * @param int $project_id
     * @return bool
     */
    private static function can_view_task( $task_id, $project_id ) {
        $task = Task::find( $task_id );

        if ( $task && intval( $task->is_private ) === 1
            && ! wedevs_pm_user_can( 'view_private_task', $project_id ) ) {
            return false;
        }

        // A subtask is only as visible as the task it belongs to.
        if ( $task && intval( $task->parent_id ) > 0 ) {
            return self::can_view_task( intval( $task->parent_id ), $project_id );
        }

        return self::can_view_parent_list( $task_id, $project_id );
    }

    /**
     * Whether the current user may see the task list this task belongs to.
     *
     * @param int $task_id
     * @param int $project_id
     * @return bool
     */
    private static function can_view_parent_list( $task_id, $project_id ) {
        $boardable = ( new Boardable_Store() )->find_first( [
            'boardable_id'   => $task_id,
            'boardable_type' => [ 'task', 'sub_task' ],
            'board_type'     => 'task_list',
        ] );

        if ( ! $boardable ) {
            return true;
        }

        // A list is private through its is_private column (set on create/update)
        // or its privacy meta (set by the privacy toggle).
        $board = ( new Board_Store() )->read( $boardable->board_id );
        $meta  = wedevs_pm_get_meta( $boardable->board_id, $project_id, 'task_list', 'privacy' );

        $is_private = ( $board && intval( $board->is_private ) === 1 )
            || ( $meta && intval( $meta->meta_value ) === 1 );

        return ! $is_private || wedevs_pm_user_can( 'view_private_list', $project_id );
    }

    public static function get_task( $task_id, $project_id = false, $request=[] ) {
        return wedevs_pm_get_tasks( [
            'id'   => $task_id,
            'with' => 'project, activities, comments, task_list, time, labels' 
        ] );
    }

    public static function create_task( $data ) {
        $self = self::getInstance();
        $project_id = $data[ 'project_id' ];
        $board_id   = $data[ 'board_id' ];
        $assignees  = $data[ 'assignees' ];
        $is_private = $data[ 'privacy' ];
        $data['is_private']    = ($is_private === 'true' || $is_private === true || $is_private === 1 || $is_private === '1') ? 1 : 0;

        if ( empty( $board_id ) ) {
            $inbox            = wedevs_pm_get_meta($project_id, $project_id, 'task_list', 'list-inbox');
            $board_id         = $inbox->meta_value;
            $data['board_id'] = $inbox->meta_value;
        }

        $project       = Project::find( $project_id );
        $board         = ( new Board_Store() )->read( $board_id );

        if ( $project ) {
            $data = apply_filters( 'wedevs_pm_before_create_task', $data, $board_id, $data );
            $task = Task::create( $data );
        }

        do_action( 'wedevs_cpm_task_new', $board_id, $task->id, $data );
        do_action( 'wedevs_pm_after_update_task', $task, $data );

        if ( $task && $board ) {
            $boardables   = new Boardable_Store();
            $latest_order = $boardables->latest_order( $board->id, $board->type, 'task' );
            $boardable    = $boardables->create_item( [
                'board_id'       => $board->id,
                'board_type'     => $board->type,
                'boardable_id'   => $task->id,
                'boardable_type' => 'task',
                'order'          => $latest_order + 1,
            ] );
        }

        if ( is_array( $assignees ) && $task ) {
            $self->attach_assignees( $task, $assignees );
        }
        do_action( 'wedevs_cpm_after_new_task', $task->id, $board_id, $project_id );
        do_action( 'wedevs_pm_after_create_task', $task, $data );

        $resource = new Item( $task, new Task_Transformer );


        $message = [
            'message' => __( 'A new task has been created successfully.', 'wedevs-project-manager' ),
            'activity' => $self->last_activity( 'task', $task->id ),
        ];

        $response = $self->get_response( $resource, $message );

        do_action( 'wedevs_pm_create_task_aftre_transformer', $response, $data );

        return $response;
    }

    public function store( WP_REST_Request $request ) {
        $data          = $this->extract_non_empty_values( $request );
        $project_id    = intval( $request->get_param( 'project_id' ) );
        $board_id      = intval( $request->get_param( 'board_id' ) );
        $assignees     = is_array($request->get_param('assignees')) ? 
        array_map('intval', $request->get_param('assignees')) : [];

        $is_private    = intval( $request->get_param( 'privacy' ) );
        $type_id       = intval( $request->get_param( 'type_id' ) );
        $data['is_private']    = ($is_private === 'true' || $is_private === true || $is_private === 1 || $is_private === '1') ? 1 : 0;

        if ( empty( $board_id ) ) {
            $inbox            = wedevs_pm_get_meta($project_id, $project_id, 'task_list', 'list-inbox');
            $board_id         = $inbox->meta_value;
            $data['board_id'] = $inbox->meta_value;
        }

        $project       = Project::find( $project_id );
        $board         = ( new Board_Store() )->read( $board_id );

        if ( $project ) {
            $data = apply_filters( 'wedevs_pm_before_create_task', $data, $board_id, $request->get_params() );
            $task = Task::create( $data );
        }

        do_action( 'wedevs_cpm_task_new', $board_id, $task->id, $request->get_params() );

        if ( $task && $board ) {
            $boardables   = new Boardable_Store();
            $latest_order = $boardables->latest_order( $board->id, $board->type, 'task' );
            $boardable    = $boardables->create_item( [
                'board_id'       => $board->id,
                'board_type'     => $board->type,
                'boardable_id'   => $task->id,
                'boardable_type' => 'task',
                'order'          => $latest_order + 1,
            ] );
        }

        if ( is_array( $assignees ) && $task ) {
            $this->attach_assignees( $task, $assignees );
        }

        $this->insert_type( $task->id, $type_id, $project_id, $board_id );

        do_action( 'wedevs_cpm_after_new_task', $task->id, $board_id, $project_id );
        do_action( 'wedevs_pm_after_create_task', $task, $request->get_params() );

        $resource = new Item( $task, new Task_Transformer );


        $message = [
            'message' => __( 'A new task has been created successfully.', 'wedevs-project-manager' ),
            'activity' => $this->last_activity( 'task', $task->id ),
        ];

        $response = $this->get_response( $resource, $message );

        do_action( 'wedevs_pm_create_task_aftre_transformer', $response, $request->get_params() );

        return $response;
    }

    public function insert_type ( $task_id, $type_id, $project_id, $list_id ) {
        if ( empty( (int) $task_id ) ) {
            return;
        }

        if ( empty( (int) $type_id  ) ) {
            return;
        }

        $store = new Task_Type_Store();

        if ( ! $store->for_task( $task_id ) ) {
            $store->link_task( $task_id, $type_id, $project_id, $list_id );
        }
    }

    public function update_type( $task_id, $type_id, $project_id, $list_id ) {
        
        if ( empty( intval( $task_id ) ) ) {
            return;
        }

        $has_task_type_task = ( new Task_Type_Store() )->for_task( $task_id );

        if ( empty( $has_task_type_task ) && empty( intval( $type_id ) ) ) {
            return;
        }

        if ( ! empty( $has_task_type_task ) && empty( intval( $type_id ) ) ) {
            Task_Type_Store::unlink_tasks( $task_id );

            return;
        }

        if ( empty( $has_task_type_task ) && ! empty( intval( $type_id ) ) ) {
            $this->insert_type( $task_id, $type_id, $project_id, $list_id );

            return;
        }

        ( new Task_Type_Store() )->update_task_link( $task_id, [
            'type_id'    => $type_id,
            'list_id'    => $list_id,
            'project_id' => $project_id,
        ] );
    }

    public function attach_assignees( Task $task, $assignees = [] ) {

        do_action( 'wedevs_pm_before_assignees', $task, $assignees );

        $store = new Assignee_Store();

        foreach ( $assignees as $user_id ) {
            if ( ! intval( $user_id ) ) {
                continue ;
            }

            $store->assign( $task->id, $user_id, $task->project_id );
        }

        do_action( 'wedevs_pm_after_assignees', $task, $assignees );
    }

    private function update_task_status( Task $task ){
        $user = wp_get_current_user();
        $data = [
            'task_id'     => $task->id,
            'assigned_to' => $user->ID,
            'project_id'  => $task->project_id,
        ];

        $store    = new Assignee_Store();
        $assignee = $store->find_first( $data );

        if ( !$assignee) {
            return false;
        }

        if(  $task->status == 'complete' && !$assignee->completed_at ){
            // Carbon::now() as before: PHP's clock, which WordPress keeps in UTC.
            $store->update_item( $assignee, [ 'completed_at' => current_time( 'mysql', true ), 'status' => 1 ] );
        }

        if(  $task->status == 'incomplete' && $assignee->completed_at ){
            $store->update_item( $assignee, [ 'completed_at' => null, 'status' => 0 ] );
        }
    }

    public function update( WP_REST_Request $request ) {
        $project_id = intval( $request->get_param( 'project_id' ) );
        $task_id    = intval( $request->get_param( 'task_id' ) );

        // Bind the task to the gated project (IDOR guard).
        if ( ! Task::where( 'id', $task_id )->where( 'project_id', $project_id )->exists() ) {
            return new \WP_Error( 'pm_task', __( 'Task not found in this project.', 'wedevs-project-manager' ), [ 'status' => 404 ] );
        }

        return $this->task_update( $request->get_params() );
    }

   
    public static function task_update( $params ) {
        $task_id    = intval( $params['task_id'] );

        $task      = Task::find( $task_id );
        $assignee  = new Assignee_Store();

        if ( ! isset( $params['assignees'] ) ) {
            $assignees  = $assignee->user_ids( $task->id );
        } else {
            $assignees  = empty( $params['assignees'] ) ? [] : array_map( 'intval', $params['assignees'] );
        }

        $list_id              = $task->task_list;
        $project_id           = $task->project_id;
        $params['project_id'] = $task->project_id;
        $params['list_id']    = $task->task_list;
        $is_private           = isset( $params['privacy'] ) ? $params['privacy'] : $task->is_private;
        $type_id              = empty( $params['type_id'] ) ? false : intval( $params['type_id'] );
        $deleted_users        = array_map( function ( $row ) {
            return $row->to_array();
        }, $assignee->query( [ 'where' => [ 'task_id' => $task->id ], 'extra' => self::not_in( 'assigned_to', $assignees ) ] ) );
        $deleted_users        = apply_filters( 'wedevs_pm_task_deleted_users', $deleted_users, $task );
        $deleted_users        = wp_list_pluck( $deleted_users, 'id' );

        if ( $is_private === 'true' || $is_private === true || $is_private === 1 || $is_private === '1' ) {
            $params['is_private'] = 1;
        } else {
            $params['is_private'] = 0;
        }

        if ( $deleted_users ) {
            $assignee->delete_each( [ 'id' => $deleted_users ] );
        }

        self::getInstance()->attach_assignees( $task, $assignees );
        
        if ( isset( $params['type_id'] ) ) {
            self::getInstance()->update_type( $task->id, $type_id, $project_id, $task->task_list );  
        }
            
        do_action( 'wedevs_cpm_task_update', $list_id, $task_id, $params );

        $params = apply_filters( 'wedevs_pm_before_update_task', $params, $list_id, $task_id, $task );
        $task->update_model( $params );

        do_action( 'wedevs_cpm_after_update_task', $task->id, $list_id, $project_id );
        do_action( 'wedevs_pm_after_update_task', $task, $params );

        $task_response = Task_Helper::get_results([ 
            'id' => $task->id,
            'with' => 'time, labels, task_list' 
        ]);

        $response = [
            'message'  => __( 'A task has been updated successfully.', 'wedevs-project-manager' ),
            'activity' => self::getInstance()->last_activity( 'task', $task->id ),
            'data'     => $task_response['data']
        ];

        do_action( 'wedevs_pm_update_task_aftre_transformer', $response, $params );
        
        return $response;
    }

    public function change_status( WP_REST_Request $request ) {
        $project_id   = intval( $request->get_param( 'project_id' ) );
        $task_id      = $request->get_param( 'task_id' );

        // Bind the task to the gated project (IDOR guard).
        if ( ! Task::where( 'id', $task_id )->where( 'project_id', $project_id )->exists() ) {
            return new \WP_Error( 'pm_task', __( 'Task not found in this project.', 'wedevs-project-manager' ), [ 'status' => 404 ] );
        }

        $task         = Task::find( $task_id );
        $status       = $request->get_param( 'status' );
        $old_value    = $task->status;
        $task->status = $status;

        if ($status) {
            $task->completed_by = get_current_user_id();
            $task->completed_at = Carbon::now();
        } else {
            $task->completed_by = null;
            $task->completed_at = null;
        }

        do_action( 'wedevs_pm_before_change_task_status', $task );

        if ( $task->save() ) {
            $this->update_task_status( $task );
            $this->task_activity_comment($task, $status);
        }

        do_action( 'wedevs_mark_task_complete', $task->project_id, $task->id );
        do_action( 'wedevs_pm_changed_task_status', $task, $old_value, $request->get_params() );

        $task_response = Task_Helper::get_results([ 
            'id' => $task->id,
            'with' => 'time, labels, task_list' 
        ]);

        $response = [
            'message'  => __( 'A task has been updated successfully.', 'wedevs-project-manager' ),
            'activity' => self::getInstance()->last_activity( 'task', $task->id ),
            'data'     => $task_response['data']
        ];

        do_action( 'wedevs_pm_changed_task_status_aftre_transformer', $response, $request->get_params() );

        return $response;
    }

    private function task_activity_comment ($task, $status) {
        $activity = ( (bool) $status) ? __( 'Task marked as done', 'wedevs-project-manager' ) : __( 'Task reopened', 'wedevs-project-manager' );
        $user_id = get_current_user_id();

        ( new Comment_Store() )->create_item( [
            'content'          => $activity,
            'commentable_id'   => $task->id,
            'commentable_type' => 'task_activity',
            'project_id'       => $task->project_id,
            'created_by'       => $user_id,
            'updated_by'       => $user_id,
        ], false );

        // The ORM call this replaced switched model events off for the rest of
        // the request (a static flag); keep that so no extra activity is logged.
        Task::unsetEventDispatcher();
    }

    public static function delete_task( $data ) {
        $self = self::getInstance();
        $project_id = $data['project_id'];
        $task_id    = $data['task_id'];

        // Select the task
        $task = Task::where( 'id', $task_id )
            ->where( 'project_id', $project_id )
            ->first();

        $resource = new Item( $task, new Task_Transformer );
        $resource = $self->get_response( $resource );
        $list_id  = $resource['data']['task_list_id'];

        do_action( "wedevs_pm_before_delete_task", $task, $data );
        do_action( 'wedevs_cpm_delete_task_prev', $task_id, $project_id, $project_id, $task );

        // Delete relations assoicated with the task
        ( new Boardable_Store() )->delete_where( [ 'boardable_id' => $task->id, 'boardable_type' => 'task' ] );
        ( new File_Store() )->delete_where( [ 'fileable_type' => 'task', 'fileable_id' => $task->id ] );
        ( new Comment_Store() )->delete_on( 'task', $task->id );

        //remove task type
        Task_Type_Store::unlink_tasks( $task->id );

        ( new Assignee_Store() )->delete_where( [ 'task_id' => $task->id ] );
        ( new Meta_Store() )->delete_where( [ 'entity_id' => $task->id, 'entity_type' => 'task' ] );

        Task::where('parent_id', $task->id)->delete();
        // Delete the task
        $task->delete();

        $list = ( new Task_List_Controller )->get_list( [
            'project_id'   => $project_id,
            'task_list_id' => $list_id
        ] );

        do_action( 'wedevs_cpm_delete_task_after', $task_id, $project_id );
        do_action( 'wedevs_pm_after_delete_task', $task_id, $project_id );

        $message = [
            'message' => __( 'A task has been deleted successfully.', 'wedevs-project-manager' ),
            'activity' => $self->last_activity( 'task', $task->id ),
            'task'     => $resource,
            'list'     => $list
        ];

        return $self->get_response( $resource, $message ); 
    }

    public function destroy( WP_REST_Request $request ) {
        // Grab user inputs
        $project_id = intval( $request->get_param( 'project_id' ) );
        $task_id    = $request->get_param( 'task_id' );

        // Select the task
        $task = Task::where( 'id', $task_id )
            ->where( 'project_id', $project_id )
            ->first();

        $resource = new Item( $task, new Task_Transformer );
        $resource = $this->get_response( $resource );
        $list_id  = $resource['data']['task_list_id'];
        
        do_action( "wedevs_pm_before_delete_task", $task, $request->get_params() );
        do_action( 'wedevs_cpm_delete_task_prev', $task_id, $project_id, $project_id, $task );

        // Delete relations assoicated with the task
        ( new Boardable_Store() )->delete_where( [ 'boardable_id' => $task->id, 'boardable_type' => 'task' ] );
        ( new File_Store() )->delete_where( [ 'fileable_type' => 'task', 'fileable_id' => $task->id ] );
        ( new Comment_Store() )->delete_on( 'task', $task->id );

        //remove task type
        Task_Type_Store::unlink_tasks( $task->id );

        ( new Assignee_Store() )->delete_where( [ 'task_id' => $task->id ] );
        ( new Meta_Store() )->delete_where( [ 'entity_id' => $task->id, 'entity_type' => 'task' ] );
        Task::where('parent_id', $task->id)->delete();
        // Delete the task
        $task->delete();

        $list = ( new Task_List_Controller )->get_list( [
            'project_id'   => $project_id,
            'task_list_id' => $list_id
        ] );

        do_action( 'wedevs_cpm_delete_task_after', $task_id, $project_id );
        do_action( 'wedevs_pm_after_delete_task', $task_id, $project_id );

        $message = [
            'message'  => __( 'A task has been deleted successfully.', 'wedevs-project-manager' ),
            'activity' => $this->last_activity( 'task', $task->id ),
            'task'     => $resource,
            'list'     => $list
        ];

        return array_merge( $resource, $message );
    }

    public function attach_to_board( WP_REST_Request $request ) {
        $project_id = intval( $request->get_param( 'project_id' ) );
        $task_id  = $request->get_param( 'task_id' );
        $board_id = $request->get_param( 'board_id' );

        // Bind task + board to the gated project (IDOR guard).
        $task  = Task::where( 'id', $task_id )->where( 'project_id', $project_id )->first();
        $board = ( new Board_Store() )->in_project( $board_id, $project_id );

        if ( ! $task || ! $board ) {
            return new \WP_Error( 'pm_task', __( 'Task or board not found in this project.', 'wedevs-project-manager' ), [ 'status' => 404 ] );
        }

        $boardables   = new Boardable_Store();
        $latest_order = $boardables->latest_order( $board->id, $board->type, 'task' );
        $boardable    = $boardables->find_or_create( [
            'board_id'       => $board->id,
            'board_type'     => $board->type,
            'boardable_id'   => $task->id,
            'boardable_type' => 'task',
            'order'          => $latest_order + 1,
        ] );

        $resource = new Item( $task, new Task_Transformer );

        return $this->get_response( $resource );
    }

    public function detach_from_board( WP_REST_Request $request ) {
        $project_id = intval( $request->get_param( 'project_id' ) );
        $task_id  = $request->get_param( 'task_id' );
        $board_id = $request->get_param( 'board_id' );

        // Bind task + board to the gated project (IDOR guard).
        $task  = Task::where( 'id', $task_id )->where( 'project_id', $project_id )->first();
        $board = ( new Board_Store() )->in_project( $board_id, $project_id );

        if ( ! $task || ! $board ) {
            return new \WP_Error( 'pm_task', __( 'Task or board not found in this project.', 'wedevs-project-manager' ), [ 'status' => 404 ] );
        }

        $boardables = new Boardable_Store();
        $boardable  = $boardables->find_first( [
            'board_id'       => $board->id,
            'board_type'     => $board->type,
            'boardable_id'   => $task->id,
            'boardable_type' => 'task',
        ] );

        if ( $boardable ) {
            $boardables->delete( $boardable->get_id() );
        }
    }

    public function attach_users( WP_REST_Request $request ) {
        $project_id = intval( $request->get_param( 'project_id' ) );
        $task_id    = $request->get_param( 'task_id' );
        $user_ids   = $request->get_param( 'users' );

        $project    = Project::find( $project_id );
        $task       = Task::where( 'id', $task_id )->where( 'project_id', $project_id )->first();

        if ( $project && $task && is_array( $user_ids ) ) {
            foreach ( $user_ids as $user_id ) {
                $data = [
                    'task_id'     => $task->id,
                    'assigned_to' => $user_id,
                    'project_id'  => $project->id,
                ];

                // Find or create, matching assign_users(): a plain create wrote a
                // second row every time the same user was attached again, so the
                // assignment count drifted above the number of real assignees.
                ( new Assignee_Store() )->assign( $data['task_id'], $data['assigned_to'], $data['project_id'] );
            }
        }

        $resource = new Item( $task, new Task_Transformer );

        return $this->get_response( $resource );
    }

    public function detach_users( WP_REST_Request $request ) {
        $project_id = intval( $request->get_param( 'project_id' ) );
        $task_id    = $request->get_param( 'task_id' );
        $user_ids   = $request->get_param( 'users' );

        $project    = Project::find( $project_id );
        $task       = Task::where( 'id', $task_id )
            ->where( 'project_id', $project_id )
            ->first();

        if ( $task && is_array( $user_ids ) ) {
            ( new Assignee_Store() )->delete_where( [ 'task_id' => $task->id, 'assigned_to' => array_filter( $user_ids, 'is_scalar' ) ] );
        }

        $resource = new Item( $task, new Task_Transformer );

        return $this->get_response( $resource );
    }

    public function reorder( WP_REST_Request $request ) {
        $board_id = $request->get_param( 'board_id' );
        $board_type = $request->get_param( 'board_type' );
        $task_orders = $request->get_param( 'task_orders' );

        if ( is_array( $task_orders ) ) {
            $boardables = new Boardable_Store();

            foreach ( $task_orders as $task_order ) {
                $boardable = $boardables->find_first( [
                    'board_id'       => $board_id,
                    'board_type'     => $board_type,
                    'boardable_id'   => $task_order['id'],
                    'boardable_type' => 'task',
                ] );

                if ( $boardable ) {
                    $boardables->update_item( $boardable, [ 'order' => (int) $task_order['order'] ] );
                }
            }
        }
    }

    public function privacy( WP_REST_Request $request ) {
        $project_id = intval( $request->get_param( 'project_id' ) );
        $task_id    = intval( $request->get_param( 'task_id' ) );
        // Stored in pm_meta and read back through unserialize(); anything but an
        // int here is a PHP object injection vector.
        $privacy    = (int) filter_var( $request->get_param( 'is_private' ), FILTER_VALIDATE_BOOLEAN );

        // Bind the task to the gated project (IDOR guard).
        $task = Task::where( 'id', $task_id )->where( 'project_id', $project_id )->first();

        if ( ! $task ) {
            return new \WP_Error( 'pm_task', __( 'Task not found in this project.', 'wedevs-project-manager' ), [ 'status' => 404 ] );
        }

        $task->update_model( [
            'is_private' => $privacy
        ] );
        wedevs_pm_update_meta( $task_id, $project_id, 'task', 'privacy', $privacy );
        return $this->get_response( NULL);
    }

    public function task_sorting( WP_REST_Request $request ) {

        $project_id = intval( $request->get_param( 'project_id' ) );
        $list_id    = intval( $request->get_param( 'list_id' ) );
        $task_id    = intval($request->get_param( 'task_id' ) );
        $orders     = $request->get_param( 'orders' );
        $receive    = $request->get_param( 'receive' );
        $task       = [];
        $sender_list_id = false;

        // Access_Project proves the caller belongs to $project_id. Bind every id
        // supplied in the body to that same project so a member of one project
        // cannot reorder or relocate another project's tasks (WPScan #42604).
        if ( $list_id && ! ( new Board_Store() )->in_project( $list_id, $project_id ) ) {
            wp_send_json_error( [ 'message' => __( 'The list does not belong to this project.', 'wedevs-project-manager' ) ], 403 );
        }

        if ( $task_id && ! Task::where( 'id', $task_id )->where( 'project_id', $project_id )->exists() ) {
            wp_send_json_error( [ 'message' => __( 'The task does not belong to this project.', 'wedevs-project-manager' ) ], 403 );
        }

        if ( ! empty( $orders ) && is_array( $orders ) ) {
            $order_ids = array_values( array_unique( array_filter( array_map( function ( $order ) {
                return empty( $order['id'] ) ? 0 : intval( $order['id'] );
            }, $orders ) ) ) );

            if ( ! empty( $order_ids ) ) {
                $valid = Task::whereIn( 'id', $order_ids )->where( 'project_id', $project_id )->count();

                if ( intval( $valid ) !== count( $order_ids ) ) {
                    wp_send_json_error( [ 'message' => __( 'One or more tasks do not belong to this project.', 'wedevs-project-manager' ) ], 403 );
                }
            }
        }

        if ( isset( $receive ) && $receive == 1 ) {
            $task = wedevs_pm_get_task( $task_id );
            $sender_list_id = $task ? $task['data']['task_list']['data']['id'] : false;
            $boardables = new Boardable_Store();
            $boardable  = $boardables->find_first( [ 'board_type' => 'task_list', 'boardable_id' => $task_id ] );

            if ( $boardable ) {
                $boardables->update_item( $boardable, [ 'board_id' => $list_id ] );
            }

            $task = wedevs_pm_get_task( $task_id );
        }

        foreach ( $orders as $order ) {
            $index   = empty( $order['index'] ) ? 0 : intval( $order['index'] );
            $task_id = empty( $order['id'] ) ? '' : intval( $order['id'] );

            $boardables = new Boardable_Store();
            $boardable  = $boardables->find_first( [
                'board_id'       => $list_id,
                'board_type'     => 'task_list',
                'boardable_id'   => $task_id,
                'boardable_type' => 'task',
            ] );

            if ( $boardable ) {
                $boardables->update_item( $boardable, [ 'order' => $index ] );
            }
        }

        $list = ( new Task_List_Controller )->get_list( [
            'project_id'   => $project_id,
            'task_list_id' => $list_id
        ] );

        $sender_list = ( new Task_List_Controller )->get_list( [
            'project_id'   => $project_id,
            'task_list_id' => $sender_list_id
        ] );

        wp_send_json_success( [
            'task'           => $task,
            'sender_list_id' => $sender_list_id,
            'list_id'        => $list_id,
            'project_id'     => $project_id,
            'receive_list'           => $list,
            'sender_list'    => $sender_list
        ] );
    }

    function filter_query( $request ) {

        global $wpdb;

        $status       = sanitize_text_field($request->get_param('status'));
        $due_date     = sanitize_text_field($request->get_param('dueDate'));
        $assignees    = array_map('intval', (array) $request->get_param('users'));
        $lists        = array_map('intval', (array) $request->get_param('lists'));
        $project_id   = intval($request->get_param('project_id'));
        $title        = sanitize_text_field($request->get_param('title'));
        // Priority is 0..2 (low/medium/high), so 0 is a real value and cannot be
        // tested with empty(). Keep it null when the param was not sent at all.
        $priority     = $request->get_param('priority');
        $priority     = ( $priority === null || $priority === '' ) ? null : intval( $priority );
        $labels       = array_filter( array_map( 'intval', (array) $request->get_param('labels') ) );
        $types        = array_filter( array_map( 'intval', (array) $request->get_param('types') ) );
        $milestone    = intval( $request->get_param('milestone') );

        $tb_lists     = wedevs_pm_tb_prefix() . 'pm_boards';

        // Priority, labels, task type and milestone narrow both the tasks inside a
        // list and which lists come back at all, so the same conditions have to run
        // in the `with` closure and in the `whereHas` guard below.
        $narrow = function ( $q ) use ( $priority, $labels, $types, $milestone ) {
            $tb_tasks = wedevs_pm_tb_prefix() . 'pm_tasks';

            if ( $priority !== null ) {
                $q->where( $tb_tasks . '.priority', $priority );
            }

            if ( ! empty( $labels ) ) {
                // Labels are a Pro concept: the pivot table only exists when the
                // Label module shipped, so check before joining rather than
                // erroring on a free install that somehow sends the param.
                global $wpdb;
                $tb_label_task = wedevs_pm_tb_prefix() . 'pm_task_label_task';
                $exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $tb_label_task ) );

                if ( $exists === $tb_label_task ) {
                    // Qualify the column: this query joins pm_boardables, so a bare
                    // `id` is ambiguous and MySQL rejects the subquery.
                    $q->whereIn( $tb_tasks . '.id', function ( $sub ) use ( $tb_label_task, $labels ) {
                        $sub->select( 'task_id' )
                            ->from( $tb_label_task )
                            ->whereIn( 'label_id', $labels );
                    } );
                }
            }

            if ( ! empty( $types ) ) {
                $tb_type_task = wedevs_pm_tb_prefix() . 'pm_task_type_task';

                $q->whereIn( $tb_tasks . '.id', function ( $sub ) use ( $tb_type_task, $types ) {
                    $sub->select( 'task_id' )
                        ->from( $tb_type_task )
                        ->whereIn( 'type_id', $types );
                } );
            }

            if ( ! empty( $milestone ) ) {
                $tb_boardables = wedevs_pm_tb_prefix() . 'pm_boardables';

                $q->whereIn( $tb_tasks . '.id', function ( $sub ) use ( $tb_boardables, $milestone ) {
                    $sub->select( 'boardable_id' )
                        ->from( $tb_boardables )
                        ->where( 'boardable_type', 'task' )
                        ->where( 'board_type', 'milestone' )
                        ->where( 'board_id', $milestone );
                } );
            }
        };



        $task_lists = Task_List::select( $tb_lists.'.*' )->with(
            [
                'tasks' => function($q) use( $status, $due_date, $assignees, $project_id, $title, $narrow ) {
                    if ( ! empty( $title ) ) {
                        $q->where('title', 'like', "%{$title}%");
                    }

                    $q->where('project_id', $project_id);

                    if ( ! empty(  $status ) ) {
                        $status = $status == 'complete' ? 1 : 0;
                        $q->where( 'status', $status );
                    }

                    if ( ! empty(  $due_date ) ) {
                        if( $due_date == 'overdue' ) {
                            $today = gmdate( 'Y-m-d', strtotime( current_time('mysql') ) );
                            $q->where( 'due_date', '<', $today );
                        } else if ( $due_date == 'today' ) {
                            $today = gmdate('Y-m-d', strtotime( current_time('mysql') ) );
                            // Whole day: stored due dates can carry a time, so '= today' missed them.
                            $q->where( 'due_date', '>=', $today );
                            $q->where( 'due_date', '<', gmdate( 'Y-m-d', strtotime( $today . ' +1 day' ) ) );
                        } else if ( $due_date == 'week' ) {
                            $today = gmdate('Y-m-d', strtotime( current_time('mysql') ) );
                            $last = gmdate('Y-m-d', strtotime( current_time('mysql') . '-1 week' ) );

                            $q->where( 'due_date', '>=', $last );
                            $q->where( 'due_date', '<', gmdate( 'Y-m-d', strtotime( $today . ' +1 day' ) ) );
                        }
                    }

                    $narrow( $q );

                    if ( ! empty(  $assignees ) && ! empty(  $assignees[0] ) ) {
                        $q->whereAssignee( function( $assign_query ) use( $assignees ) {
                            if( is_array( $assignees ) && $assignees[0] != 0 ) {
                                $assign_query->whereIn('assigned_to', $assignees);
                            } else if ( !is_array( $assignees ) && $assignees != 0) {
                                $assign_query->where('assigned_to', $assignees);
                            }
                        });
                    }

                    $q = apply_filters( 'wedevs_pm_task_filter_query', $q, $project_id );
                }
            ]
        )
        ->whereHas('tasks', function($q) use( $status, $due_date, $assignees, $project_id, $title, $narrow ) {
                if ( ! empty( $title ) ) {
                    $q->where('title', 'like', "%{$title}%");
                }
                $q->where('project_id', $project_id);

                if ( ! empty(  $status ) ) {
                    $status = $status == 'complete' ? 1 : 0;
                    $q->where( wedevs_pm_tb_prefix(). 'pm_tasks.status', $status );
                }

                if ( ! empty(  $due_date ) ) {
                    if( $due_date == 'overdue' ) {
                        $today = gmdate( 'Y-m-d', strtotime( current_time('mysql') ) );
                        $q->where( 'due_date', '<', $today );
                    } else if ( $due_date == 'today' ) {
                        $today = gmdate('Y-m-d', strtotime( current_time('mysql') ) );
                        // Whole day: stored due dates can carry a time, so '= today' missed them.
                        $q->where( 'due_date', '>=', $today );
                        $q->where( 'due_date', '<', gmdate( 'Y-m-d', strtotime( $today . ' +1 day' ) ) );
                    } else if ( $due_date == 'week' ) {
                        $today = gmdate('Y-m-d', strtotime( current_time('mysql') ) );
                        $last = gmdate('Y-m-d', strtotime( current_time('mysql') . '-1 week' ) );

                        $q->where( 'due_date', '>=', $last );
                        $q->where( 'due_date', '<', gmdate( 'Y-m-d', strtotime( $today . ' +1 day' ) ) );
                    }
                }

                $narrow( $q );

                if ( ! empty(  $assignees ) && ! empty(  $assignees[0] ) ) {
                    $q->whereAssignee( function( $assign_query ) use( $assignees ) {
                        if( is_array( $assignees ) && $assignees[0] != 0 ) {
                            $assign_query->whereIn('assigned_to', $assignees);
                        } else if ( !is_array( $assignees ) && $assignees != 0) {
                            $assign_query->where('assigned_to', $assignees);
                        }
                    });
                }

                $q = apply_filters( 'wedevs_pm_task_filter_query', $q, $project_id );

            }
        )
        ->where(function($q) use( $lists ) {
            if( !empty( $lists ) && !empty( $lists[0] ) ) {
                if( is_array( $lists ) && $lists[0] != 0 ) {
                    $q->whereIn( wedevs_pm_tb_prefix() . 'pm_boards.id', $lists );
                } else if ( !is_array( $lists ) &&  $lists != 0 ) {
                    $q->where( wedevs_pm_tb_prefix() . 'pm_boards.id', $lists );
                }
            }
        })
        ->where( wedevs_pm_tb_prefix() . 'pm_boards.status', 1 )
        ->where( wedevs_pm_tb_prefix() . 'pm_boards.project_id', $project_id)
        ->orderBy( wedevs_pm_tb_prefix() . 'pm_boards.order', 'DESC' );

        return apply_filters( 'wedevs_pm_check_task_filter_list_permission', $task_lists, $request );
    }

    public function filter( WP_REST_Request $request ) {
        $per_page     = wedevs_pm_get_setting( 'list_per_page' );
        $per_page     = empty( $per_page ) ? 20 : $per_page;

        $it_per_page   = wedevs_pm_get_setting( 'incomplete_tasks_per_page' );
        $it_per_page   = empty( $per_page ) ? 20 : intval( $per_page );

        $ct_per_page   = wedevs_pm_get_setting( 'complete_tasks_per_page' );
        $ct_per_page   = empty( $per_page ) ? 20 : intval( $per_page );

        $page         = intval($request->get_param('page'));
        $project_id   = intval($request->get_param('project_id'));

        Paginator::currentPageResolver(function () use ($page) {
            return $page;
        });

        $task_lists = $this->filter_query( $request );

        $task_lists = $task_lists->paginate( $per_page );
        $collection = $task_lists->getCollection();

        $list_ids   = [];
        $task_ids   = [];

        //get all list ids and tasks ids in individual array
        foreach ( $collection as $key => $task_list ) {
            $list_ids[] = $task_list->id;

            foreach ( $task_list->tasks as $key => $task_item ) {
                $task_ids[] = $task_item->id;
            }
        }

        // Priority 0 is Low, so the count query has to tell 'not sent' from '0'.
        $count_priority = $request->get_param('priority');
        $count_priority = ( $count_priority === null || $count_priority === '' ) ? null : intval( $count_priority );

        $filter = [
            'status' => sanitize_key( $request->get_param('status') ),
            'due_date' =>  sanitize_text_field( $request->get_param('dueDate') ),
            'users' => is_array( $request->get_param('users') ) ? array_map( 'intval', $request->get_param('users') )  : ( is_numeric( $request->get_param('users') ) ? intval( $request->get_param('users') ) : null ),
            'title' => sanitize_text_field( $request->get_param('title') ),
            'priority' => $count_priority,
            'labels' => array_filter( array_map( 'intval', (array) $request->get_param('labels') ) ),
            'types' => array_filter( array_map( 'intval', (array) $request->get_param('types') ) ),
            'milestone' => intval( $request->get_param('milestone') ),
        ];
       

        //get total complete and incomplete tasks count
        $lists_tasks_count = ( new Task_List_Controller )->get_lists_tasks_count( $list_ids, $project_id, $filter );

        foreach ( $collection as $key => $collection_data ) {
            $collection_data->lists_tasks_count = empty( $lists_tasks_count[$collection_data->id] ) ? [] : $lists_tasks_count[$collection_data->id];
        }

        $resource = new Collection( $collection, new New_Task_List_Transformer );
        $resource->setPaginator( new IlluminatePaginatorAdapter( $task_lists ) );

        $lists = $this->get_response( $resource );
        $tasks = $this->get_tasks( $task_ids );

        $merge = [];

        foreach ( $tasks['data'] as $tk => $task ) {
            $list_id = $task['task_list_id'];

            if ( $task['status'] == 'incomplete' ) {
                $merge[$list_id]['incomplete_tasks'][] = $task;
            }

            if ( $task['status'] == 'complete' ) {
                $merge[$list_id]['complete_tasks'][] = $task;
            }
        }

        foreach ( $lists['data'] as $key => $list ) {
            $id = $list['id'];

            if ( ! empty( $merge[$id] ) ) {
                $lists['data'][$key]['incomplete_tasks']['data'] = ! empty( $merge[$id]['incomplete_tasks'] ) ? $merge[$id]['incomplete_tasks'] : [];
                $lists['data'][$key]['complete_tasks']['data'] = ! empty( $merge[$id]['complete_tasks'] ) ? $merge[$id]['complete_tasks'] : [];
            }
        }

        return $lists;
    }

    public function activities( WP_REST_Request $request ) {

        $current_page = intval( $request->get_param( 'activityPage' ) );
        $task_id = intval( $request->get_param( 'task_id' ) );
        $project_id = intval( $request->get_param( 'project_id' ) );

        // Bind the task to the gated project (IDOR guard).
        if ( ! Task::where( 'id', $task_id )->where( 'project_id', $project_id )->exists() ) {
            return new \WP_Error( 'pm_task', __( 'Task not found in this project.', 'wedevs-project-manager' ), [ 'status' => 404 ] );
        }


        $per_page   = 10;
        $activities = ( new Activity_Store() )->paginate( [ 'resource_id' => $task_id, 'resource_type' => 'task' ], $per_page, $current_page, 'created_at DESC' );

        return $this->collection_response( Activity_Controller::prepare_activities( $activities['items'] ), $activities['total'], $per_page, $current_page );
    }

    public function transform_tasks( $tasks ) {
        $transform_tasks = new Collection( $tasks, new New_Task_Transformer );
        $all_tasks = $this->get_response( $transform_tasks );
        return apply_filters( 'wedevs_pm_after_transformer_list_tasks', $all_tasks );
    }

    public function get_tasks_meta( $tasks_ids = [] ) {
        $tasks_ids = array_filter( array_map( 'intval', (array) $tasks_ids ) );

        if ( empty( $tasks_ids ) ) {
            return [];
        }

        $tasks     = Task::select( 'id' )
            ->whereIn( 'id', $tasks_ids )
            ->get();
        $assignees = self::assignees_of( $tasks_ids );

        $comment_counts = ( new Comment_Store() )->count_on( 'task', $tasks_ids );

        $fields  = [ 'assigned_to', 'assigned_at', 'completed_at', 'started_at', 'status' ];
        $returns = [];

        foreach ( $tasks as $task ) {
            $users = [];

            foreach ( $assignees[ $task->id ] ?? [] as $assignee ) {
                $row = [];

                foreach ( $fields as $field ) {
                    $value         = $assignee->get_prop( $field );
                    $row[ $field ] = null === $value ? '' : (string) $value;
                }

                $users[ wp_json_encode( $row ) ] = (object) $row;
            }

            $returns[ $task->id ] = (object) [
                'id'            => (string) $task->id,
                'assignees'     => array_values( $users ),
                'total_comment' => (string) ( isset( $comment_counts[ $task->id ] ) ? $comment_counts[ $task->id ] : 0 ),
            ];
        }

        return $returns;
    }

    public function get_incomplete_task_ids( $list_ids, $project_id, $not_in_tasks = [] ) {
        global $wpdb;

        if ( empty( $list_ids ) ) {
            $list_ids[] = 0;
        }

        $per_page_count  = WP_Router::$request->get_param( 'incomplete_task_page' ) ?? false;
        $table_ba   = esc_sql( $wpdb->prefix . 'pm_boardables' );
        $table_task = esc_sql( $wpdb->prefix . 'pm_tasks' );

        $per_page   = wedevs_pm_get_setting( 'incomplete_tasks_per_page' );
        $per_page   = empty( $per_page ) ? 20 : \intval( $per_page );

        $start = \intval( $per_page_count ) ? $per_page_count - 1 : 0;

        // Sanitize list IDs and create placeholders for prepare
        $list_ids = array_map( 'absint', $list_ids );
        $list_placeholders = implode( ', ', array_fill( 0, count( $list_ids ), '%d' ) );

        /*
         * Filter hooks for extending SQL query.
         * SECURITY NOTE: Filter implementers MUST return properly sanitized SQL.
         * These filters allow plugins to add JOIN and WHERE clauses for permission checks.
         * The filter callbacks are responsible for using $wpdb->prepare() or esc_sql() on their output.
         */
        $permission_join = apply_filters( 'wedevs_pm_incomplete_task_query_join', '', absint( $project_id ) );
        $permission_join = is_string( $permission_join ) ? $permission_join : '';

        $where = apply_filters( 'wedevs_pm_incomplete_task_query_where', '', absint( $project_id ) );
        $where = is_string( $where ) ? $where : '';

        $not_in_clause = '';
        $not_in_values = array();

        if ( ! empty( $not_in_tasks ) ) {
            $not_in_tasks = array_map( 'absint', $not_in_tasks );
            $not_in_placeholders = implode( ', ', array_fill( 0, count( $not_in_tasks ), '%d' ) );
            $not_in_clause = " AND itasks.id NOT IN ({$not_in_placeholders})";
            $not_in_values = $not_in_tasks;
        }

        // Build prepare values array
        $prepare_values = array_merge( $list_ids, $not_in_values );

        // phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter -- Filter hooks for SQL extensions; implementers must sanitize
        $results = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT ibord_id, GROUP_CONCAT( DISTINCT task.task_id order by task.iorder DESC) as itasks_id
                FROM
                    (
                        SELECT
                            itasks.id as task_id,
                            ibord.board_id as ibord_id,
                            ibord.order as iorder
                        FROM
                            {$table_task} as itasks
                            inner join {$table_ba} as ibord on itasks.id = ibord.boardable_id
                            AND ibord.board_id in ({$list_placeholders})
                            {$permission_join}
                        WHERE
                            itasks.status=0
                            AND ibord.board_type='task_list'
                            AND ibord.boardable_type='task'
                            {$not_in_clause}
                            {$where}
                            order by iorder asc

                    ) as task

                group by ibord_id",
                $prepare_values
            )
        );
        // phpcs:enable PluginCheck.Security.DirectDB.UnescapedDBParameter

        if ( $per_page_count != -1 ) {
            $results = $this->set_pagination( $results, $start, $per_page );
        }

        $task_ids = wp_list_pluck( $results, 'itasks_id' );
        $task_ids = implode( ',', $task_ids );

        return explode(',', $task_ids);
    }

    private function set_pagination( $results, $start, $per_page ) {

        foreach ( $results as $key => $result ) {
            $ids = explode( ',', $result->itasks_id );
            $ids = array_chunk( $ids, $per_page );
            $chunk = '';

            if ( isset( $ids[$start] ) ) {
                $chunk = implode( ',', $ids[$start] );
            }

            $result->itasks_id = empty( $chunk ) ? '' : $chunk;
        }

        return $results;
    }

    public function get_complete_task_ids( $list_ids, $project_id, $not_in_tasks = [] ) {
        global $wpdb;

        if ( empty( $list_ids ) ) {
            $list_ids[] = 0;
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Nonce verified at REST API layer via register_rest_route() in WP_Router.
        $per_page_count    = isset( $_GET['complete_task_page'] ) ? \intval( $_GET['complete_task_page'] ) : false;

        $table_ba         = esc_sql( $wpdb->prefix . 'pm_boardables' );
        $table_task       = esc_sql( $wpdb->prefix . 'pm_tasks' );

        $per_page         = wedevs_pm_get_setting( 'complete_tasks_per_page' );
        $per_page   = empty( $per_page ) ? 20 : \intval( $per_page );

        $start = \intval( $per_page_count ) ? $per_page_count - 1 : 0;

        // Sanitize list IDs and create placeholders for prepare
        $list_ids = array_map( 'absint', $list_ids );
        $list_placeholders = implode( ', ', array_fill( 0, count( $list_ids ), '%d' ) );

        /*
         * Filter hooks for extending SQL query.
         * SECURITY NOTE: Filter implementers MUST return properly sanitized SQL.
         * These filters allow plugins to add JOIN and WHERE clauses for permission checks.
         * The filter callbacks are responsible for using $wpdb->prepare() or esc_sql() on their output.
         */
        $permission_join = apply_filters( 'wedevs_pm_complete_task_query_join', '', absint( $project_id ) );
        $permission_join = is_string( $permission_join ) ? $permission_join : '';

        $where = apply_filters( 'wedevs_pm_complete_task_query_where', '', absint( $project_id ) );
        $where = is_string( $where ) ? $where : '';

        $not_in_clause = '';
        $not_in_values = array();

        if ( ! empty( $not_in_tasks ) ) {
            $not_in_tasks = array_map( 'absint', $not_in_tasks );
            $not_in_placeholders = implode( ', ', array_fill( 0, count( $not_in_tasks ), '%d' ) );
            $not_in_clause = " AND itasks.id NOT IN ({$not_in_placeholders})";
            $not_in_values = $not_in_tasks;
        }

        // Build prepare values array
        $prepare_values = array_merge( $list_ids, $not_in_values );

        // phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter -- Filter hooks for SQL extensions; implementers must sanitize
        $results = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT ibord_id, GROUP_CONCAT( DISTINCT task.task_id order by task.iorder DESC) as itasks_id
                FROM
                    (
                        SELECT
                            itasks.id as task_id,
                            ibord.board_id as ibord_id,
                            ibord.order as iorder
                        FROM
                            {$table_task} as itasks
                            inner join {$table_ba} as ibord on itasks.id = ibord.boardable_id
                            AND ibord.board_id in ({$list_placeholders})
                            {$permission_join}
                        WHERE
                            itasks.status=1
                            AND ibord.board_type='task_list'
                            AND ibord.boardable_type='task'
                            {$not_in_clause}
                            {$where}
                            order by iorder asc

                    ) as task

                group by ibord_id",
                $prepare_values
            )
        );
        // phpcs:enable PluginCheck.Security.DirectDB.UnescapedDBParameter

        if ( $per_page_count != -1 ) {
            $results = $this->set_pagination( $results, $start, $per_page );
        }

        $task_ids = wp_list_pluck( $results, 'itasks_id' );
        $task_ids = implode( ',', $task_ids );

        return explode(',', $task_ids);

    }

    public function get_tasks( $task_ids, $args=[] ) {
        global $wpdb;

        foreach ( (array) $task_ids as $key => $task_id ) {
            if ( empty( intval( $task_id ) ) ) {
                unset( $task_ids[$key] );
            }
        }

        $default = [
            'list_task_transormer_filter' => true
        ];

        $args = wp_parse_args( $args, $default );

        if ( empty( $task_ids ) ) {
            $task_ids[] = 0;
        }

        $task      = wedevs_pm_tb_prefix() . 'pm_tasks';
        $list      = wedevs_pm_tb_prefix() . 'pm_boardables';
        $comment   = wedevs_pm_tb_prefix() . 'pm_comments';
        $assignees = wedevs_pm_tb_prefix() . 'pm_assignees';

        $task_collection = Task::select( $task . '.*')
            // DISTINCT avoids cartesian inflation from sibling LEFT JOINs.
            ->selectRaw( "count(DISTINCT $comment.id) as total_comment" )
            ->whereIn( $task . '.id', $task_ids )

            ->leftJoin( $list, function( $join ) use($task, $list) {
                $join->on( $task . '.id', '=', $list . '.boardable_id' );
            })
            ->leftJoin( $comment, function( $join ) use($task, $comment) {
                $join->on( $task . '.id', '=', $comment . '.commentable_id' )
                    ->where($comment . '.commentable_type', 'task');
            })
            ->leftJoin( $assignees, function( $join ) use($task, $assignees) {
                $join->on( $task . '.id', '=', $assignees . '.task_id' );
            })

            ->groupBy( $task . '.id' )
            ->orderBy( $list . '.order', 'DESC' );

        $task_collection = apply_filters( 'wedevs_list_tasks_filter_query', $task_collection, $args );

        $task_collection = $task_collection->get();
        $assignee_rows   = self::assignees_of( $task_collection->pluck( 'id' )->all() );

        // List_Task_Transformer reads the rows where the eager-loaded relation was.
        foreach ( $task_collection as $item ) {
            $item->setRelation( 'assignees', $assignee_rows[ $item->id ] ?? [] );
        }
        
        $task_transformer = new List_Task_Transformer();
        $task_transformer->list_task_transormer_filter = $args['list_task_transormer_filter'];

        $resource = new collection( $task_collection, $task_transformer );
        $tasks    = $this->get_response( $resource );
        $tasks    = apply_filters( 'wedevs_pm_after_transformer_list_tasks', $tasks, $task_ids );

        return $tasks;
    }

    public function duplicate( WP_REST_Request $request ) {
        $task_id    = $request->get_param( 'task_id' );
        
        $task           = $this->get_task( $task_id );
        $list_id        = $task['data']['task_list_id'];
        $task           = Task::find( $task_id );
        $task->title    = __( 'Copy ', 'wedevs-project-manager' ) . $task->title;
        $project_id     = $task->project_id;
        $duplicate_task = $this->task_duplicate( $task, $list_id, $project_id );
        $new_task       = $this->get_task( $duplicate_task->id );

        do_action( 'wedevs_pm_after_task_duplicate', $new_task, $task  );

        wp_send_json_success( 
            [
                'task'       => $new_task['data'],
                'list_id'    => $list_id,
                'project_id' => $project_id,

            ] 
        );
    }

    public function task_duplicate ( Task $task, $list_id = false, $project_id = false  ) {
        $task_data      = [];
        $boardable_data = [];
        $assignee_data  = [];
        $meta_data      = [];

        if ( $project_id ) {
            $task_data    ['project_id'] = $project_id;
            $assignee_data['project_id'] = $project_id;
            $meta_data    ['project_id'] = $project_id;
        }

        $newTask = $this->replicate( $task, $task_data );

        $meta = [
            'task_title' => $newTask->title,
        ];

        Task_Observer::log_activity( $newTask, 'create_task', 'create', $meta );

        // Include task and task list
        $boardable_data['boardable_id'] = $newTask->id;
        $assignee_data ['task_id']      = $newTask->id;
        $meta_data     ['entity_id']    = $newTask->id;

        if ( $list_id ) {
            $boardable_data['board_id'] = $list_id;
        }

        $boardables = new Boardable_Store();

        foreach ( $boardables->query( [ 'where' => [ 'boardable_id' => $task->id, 'boardable_type' => 'task' ] ] ) as $boardable ) {
            self::replicate_row( $boardables, $boardable, $boardable_data );
        }

        // Duplicate Assignee in this task

        $assignees = new Assignee_Store();

        foreach ( $assignees->query( [ 'where' => [ 'task_id' => $task->id ] ] ) as $assignee ) {
            self::replicate_row( $assignees, $assignee, $assignee_data );
        }

        $metas = new Meta_Store();

        foreach ( $metas->for_entity( 'task', $task->id ) as $meta ) {
            self::replicate_row( $metas, $meta, $meta_data );
        }

        do_action( 'wedevs_cpm_task_duplicate_after', $newTask->id, $list_id, $project_id );
        do_action( 'wedevs_pm_task_duplicate_after', $newTask->id, $list_id, $project_id, $task );

        return $newTask;
    }

    /**
     * Copy a row with new values and fresh timestamps, without hooks, as the
     * ORM's replicate() + save() with events off did.
     *
     * @param Base_Store $store  Store of the row.
     * @param Base_Model $row    Row.
     * @param array      $values New values.
     *
     * @return Base_Model|null
     */
    private static function replicate_row( Base_Store $store, Base_Model $row, array $values ) {
        return $store->create_item( array_merge( array_diff_key( $row->to_array(), array_flip( [ 'id', 'created_at', 'updated_at' ] ) ), $values ), false );
    }

    /**
     * Assignee rows of tasks keyed by task id, in id order, as the eager-loaded
     * assignees relation gave them.
     *
     * @param int[] $task_ids Task ids.
     *
     * @return array Task id => Assignee[].
     */
    private static function assignees_of( array $task_ids ) {
        $rows = [];

        if ( ! $task_ids ) {
            return $rows;
        }

        foreach ( ( new Assignee_Store() )->query( [ 'where' => [ 'task_id' => array_map( 'intval', $task_ids ) ] ] ) as $assignee ) {
            $rows[ (int) $assignee->task_id ][] = $assignee;
        }

        return $rows;
    }

    /**
     * Prepared " AND column NOT IN (...)" as the ORM's whereNotIn() built it
     * (an empty list keeps every row).
     *
     * @param string $column Column from code.
     * @param array  $values Values.
     *
     * @return string
     */
    private static function not_in( $column, array $values ) {
        global $wpdb;

        $values = array_values( array_filter( $values, 'is_scalar' ) );

        if ( ! $values ) {
            return '';
        }

        return $wpdb->prepare( " AND `{$column}` NOT IN (" . implode( ',', array_fill( 0, count( $values ), '%s' ) ) . ')', $values ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- column from code.
    }

    private function replicate( $model, $newValues=null, $fireEvents=false) {
        $newModel = $model->replicate()->setRelations([]);

        if ( $newValues !== null && is_array( $newValues ) ) {
            foreach ($newValues as $key => $value) {
                $newModel->{$key} = $value;
            }
        }

        if ( !$fireEvents ) {
            $newModel->unsetEventDispatcher();
        }

        if ( $newModel->save() ) {
            return $newModel;
        }
    }

    public function load_more_tasks( WP_REST_Request $request ) {
        $list_id    = intval( $request->get_param( 'list_id' ) );
        $task_ids   = array_map( 'intval', (array)$request->get_param( 'task_ids' ));
        $project_id = intval( $request->get_param( 'project_id' ) );
        $status     = intval( $request->get_param( 'status' ) );

        if ( (int) $status ) {
            $task_ids = $this->get_complete_task_ids( [$list_id], $project_id, $task_ids );   
        } else {
            $task_ids = $this->get_incomplete_task_ids( [$list_id], $project_id, $task_ids );   
        }
        
        $tasks = wedevs_pm_get_tasks( [ 'id' => $task_ids, 'source' => 'more_tasks' ] );

        wp_send_json_success(
            [
                'project_id' => $project_id,
                'list_id'    => $list_id,
                'tasks'      => $tasks,
                'status'     => (int) $status
            ]
        );
    }
}
