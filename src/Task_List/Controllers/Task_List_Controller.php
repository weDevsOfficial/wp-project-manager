<?php

namespace WeDevs\PM\Task_List\Controllers;

use WP_REST_Request;
use WeDevs\PM\Task_List\Models\Task_List;
use WeDevs\PM\Common\Privacy;
use WeDevs\PM\Task\Models\Task;
use League\Fractal;
use League\Fractal\Manager as Manager;
use League\Fractal\Serializer\DataArraySerializer;
use League\Fractal\Resource\Item as Item;
use League\Fractal\Resource\Collection as Collection;
use League\Fractal\Pagination\IlluminatePaginatorAdapter;
use WeDevs\PM\Common\Traits\Transformer_Manager;
use WeDevs\PM\Task_List\Transformers\Task_List_Transformer;
use WeDevs\PM\Task_List\Transformers\New_Task_List_Transformer;
use WeDevs\PM\Task\Transformers\Task_Transformer;
use WeDevs\PM\Common\DataStore\Boardable_Store;
use WeDevs\PM\Common\DataStore\Assignee_Store;
use WeDevs\PM\Common\DataStore\Meta_Store;
use WeDevs\PM\Common\Traits\Request_Filter;
use WeDevs\PM\Milestone\Models\Milestone;
use WeDevs\PM\Milestone\DataStore\Milestone_Store;
use WeDevs\PM\Comment\DataStore\Comment_Store;
use WeDevs\PM\File\DataStore\File_Store;
use Illuminate\Pagination\Paginator;
use WeDevs\PM\Common\DataStore\Board_Store;
use WeDevs\PM\Task_List\Transformers\List_Task_Transformer;
use WeDevs\PM\Task\Controllers\Task_Controller as Task_Controller;
use WeDevs\PM\Task\Helper\Task as Helper_Task;
use WeDevs\PM\Task_List\Helper\Task_List as Helper_List;
use WeDevs\PM\REST\RestController;


class Task_List_Controller extends RestController {

    use Transformer_Manager, Request_Filter;

    /**
     * Register this controller's REST routes (pm/v2).
     *
     * @return void
     */
    public function register_routes() {
        $this->route( 'GET', 'projects/{project_id}/task-lists', 'index', [ \WeDevs\PM\Core\Permissions\Access_Project::class ] );
        $this->route( 'GET', 'advanced/{project_id}/task-lists', [ new \WeDevs\PM\Task_List\Helper\Task_List(), 'get_task_lists' ], [ \WeDevs\PM\Core\Permissions\Access_Project::class ] );
        $this->route( 'POST', 'projects/{project_id}/task-lists', 'store', [ \WeDevs\PM\Core\Permissions\Create_Task_List::class ], \WeDevs\PM\Task_List\Validators\Create_Task_List::class, \WeDevs\PM\Task_List\Validators\Task_List_Sanitizer::class );
        $this->route( 'GET', 'projects/{project_id}/task-lists/{task_list_id}', 'show', [ \WeDevs\PM\Core\Permissions\Access_Project::class ] );
        $this->route( 'POST', 'projects/{project_id}/task-lists/{task_list_id}/update', 'update', [ \WeDevs\PM\Core\Permissions\Edit_Task_List::class ], \WeDevs\PM\Task_List\Validators\Update_Task_List::class, \WeDevs\PM\Task_List\Validators\Task_List_Sanitizer::class );
        $this->route( 'POST', 'projects/{project_id}/task-lists/{task_list_id}/delete', 'destroy', [ \WeDevs\PM\Core\Permissions\Edit_Task_List::class ] );
        $this->route( 'PUT', 'projects/{project_id}/task-lists/{task_list_id}/attach-users', 'attach_users', [ \WeDevs\PM\Core\Permissions\Edit_Task_List::class ] );
        $this->route( 'PUT', 'projects/{project_id}/task-lists/{task_list_id}/detach-users', 'detach_users', [ \WeDevs\PM\Core\Permissions\Edit_Task_List::class ] );
        $this->route( 'POST', 'projects/{project_id}/task-lists/privacy/{task_list_id}', 'privacy', [ \WeDevs\PM\Core\Permissions\Edit_Task_List::class ] );
        $this->route( 'POST', 'projects/{project_id}/lists/sorting', 'list_sorting', [ \WeDevs\PM\Core\Permissions\Project_Manage_Capability::class ] );
        $this->route( 'GET', 'projects/{project_id}/lists/search', 'list_search', [ \WeDevs\PM\Core\Permissions\Access_Project::class ] );
    }


    private static $_instance;

    public static function getInstance() {
        if ( !self::$_instance ) {
            self::$_instance = new self();
        }

        return self::$_instance;
    }

    public function index( WP_REST_Request $request ) {
        global $wpdb;
        $task_tb                = $wpdb->prefix . 'pm_tasks';
        $list_tb                = $wpdb->prefix . 'pm_boardables';

        $project_id             = intval( $request->get_param( 'project_id' ) );
        $per_page               = intval( $request->get_param( 'per_page' ) );
        $status                 = $request->get_param( 'status' );
        $list_id                = $request->get_param( 'list_id' ); //must be a array
        $per_page_from_settings = wedevs_pm_get_setting( 'list_per_page' );
        $per_page_from_settings = $per_page_from_settings ? $per_page_from_settings : 15;
        $per_page               = $per_page ? $per_page : $per_page_from_settings;
        $with                   = sanitize_text_field($request->get_param('with'));
        $with                   = explode( ',', $with );

        $page = intval( $request->get_param( 'page' ) );
        $page = $page ? $page : 1;

        if ( ! is_array( $status ) ) {
            if ( $status !== null && strpos( $status, ',' ) !== false ) {
                $status = str_replace( ' ', '', $status );
                $status = explode( ',', $status );
                $status = array_map('intval', $status);
            } elseif ($status !== null) {
                $status = array(intval($status));
            }
        } else {
            $status = array_map('intval', $status);
        }

        if ( ! empty( $status ) ) {
            $status = is_array( $status ) ? $status : [$status];
        }

        if ( !isset($status) ) {
            $status = [1];
        }

        if ( isset( $status ) && $status == 0 ) {
            $status = [0];
        }

        Paginator::currentPageResolver(function () use ($page) {
            return $page;
        });

        $tb_tasks     = wedevs_pm_tb_prefix() . 'pm_tasks';
        $tb_lists     = wedevs_pm_tb_prefix() . 'pm_boards';
        $tb_boardable = wedevs_pm_tb_prefix() . 'pm_boardables';
        $tb_meta      = wedevs_pm_tb_prefix() . 'pm_meta';
        $title       = sanitize_text_field( $request->get_param( 'title' ) );
        $is_archive  = filter_var($request->get_param('is_archive'), FILTER_VALIDATE_BOOLEAN);

        // pm_meta join stays: the Pro privacy filter adds WHERE clauses on it.
        $task_lists = Task_List::select( $tb_lists . '.*' )
            ->leftJoin( $tb_boardable, function( $join ) use($tb_boardable, $tb_lists) {
                $join->on( $tb_lists . '.id', '=', $tb_boardable . '.board_id' );
            })
            ->leftJoin( $tb_meta, function( $join ) use($tb_meta, $tb_lists) {
                $join->on( $tb_lists . '.id', '=', $tb_meta . '.entity_id' )
                    ->where( function($q) use($tb_meta) {
                        $q->where($tb_meta . '.entity_type', 'task_list');
                        $q->orWhereNull($tb_meta . '.entity_type');
                    });
            })
            ->where( wedevs_pm_tb_prefix() .'pm_boards.project_id', $project_id)
            ->groupBy($tb_lists.'.id');

        if ( ! empty( $status ) ) {
            $task_lists->whereIn( wedevs_pm_tb_prefix() .'pm_boards.status', $status );
        } else {
            //for archive task-list
            $task_lists->where( wedevs_pm_tb_prefix() .'pm_boards.status', $status );
        }

        if ( ! empty( $title ) ) {
            $task_lists->where( wedevs_pm_tb_prefix() .'pm_boards.title', 'like', '%'.$title.'%');
        }

        $task_lists = apply_filters( "wedevs_pm_task_list_check_privacy", $task_lists, $project_id, $request );

        if ( $per_page == '-1' ) {
            // The query groups by board id, and count() on a grouped query
            // returns the row count of the first group rather than the number
            // of groups. That produced an arbitrary page size -- as small as 1
            // when the first list had a single task -- which silently clipped
            // the response. getCountForPagination() counts the groups.
            $per_page = $task_lists->toBase()->getCountForPagination();
            $per_page = $per_page > 0 ? $per_page : 1;
        }

        $task_lists = $task_lists->orderBy( $tb_lists. '.order', 'DESC' )
            ->paginate( $per_page );

        $list_ids = [];
        $task_list_collection = $task_lists->getCollection();

        foreach ( $task_list_collection as $key => $collection ) {
            $list_ids[] = $collection->id;
        }

        $milestones        = $this->get_milestone_by_list_ids( $list_ids );
        $lists_tasks_count = $this->get_lists_tasks_count( $list_ids, $project_id );

        foreach ( $task_list_collection as $key => $collection ) {
            $collection->lists_tasks_count = empty( $lists_tasks_count[$collection->id] ) ? [] : $lists_tasks_count[$collection->id];
            $milestone = empty( $milestones[$collection->id] ) ? [] : $milestones[$collection->id];
            $collection->milestone = [
                'data' => $milestone
            ];
        }

        $resource = new Collection( $task_list_collection, new New_Task_List_Transformer );
        $resource->setPaginator( new IlluminatePaginatorAdapter( $task_lists ) );

        $lists = $this->get_response( $resource );

        if ( in_array( 'incomplete_tasks', $with ) ) {
            $incomplete_task_ids = ( new Task_Controller )->get_incomplete_task_ids( $list_ids, $project_id );
            $incomplete_tasks    = ( new Task_Controller )->get_tasks( $incomplete_task_ids, ['project_id' => $project_id] );

            $lists = $this->set_incomplete_task_in_lists( $lists, $incomplete_tasks );
        }

        if ( in_array( 'complete_tasks', $with ) ) {
            $complete_task_ids = ( new Task_Controller )->get_complete_task_ids( $list_ids, $project_id );
            $complete_tasks    = ( new Task_Controller )->get_tasks( $complete_task_ids, ['project_id' => $project_id] );

            $lists = $this->set_complete_task_in_lists( $lists, $complete_tasks );
        }

        return $lists;
    }

    public function set_incomplete_task_in_lists( $lists, $incomplete_tasks ) {
        $filter_tasks = [];

        foreach ( $incomplete_tasks['data'] as $key => $task ) {
            $filter_tasks[$task['task_list_id']][] = $task;
        }

        foreach ( $lists['data'] as $key => $list ) {
           // $lists['data'][$key]['incomplete_tasks']['meta'] = $incomplete_tasks['meta'];
            $lists['data'][$key]['incomplete_tasks']['data'] = [];
            if ( ! empty( $filter_tasks[$list['id']] ) ) {
                $lists['data'][$key]['incomplete_tasks']['data'] = $filter_tasks[ $list['id'] ];
            }
       
            if(isset($lists['data'][$key]['creator']->data->user_pass)){
                unset($lists['data'][$key]['creator']->data->user_pass);
            }
            if(isset($lists['data'][$key]['creator']->data->user_registered)){
                unset($lists['data'][$key]['creator']->data->user_registered);
            }
            if(isset($lists['data'][$key]['creator']->data->user_activation_key)){
                unset($lists['data'][$key]['creator']->data->user_activation_key);
            }
            if(isset($lists['data'][$key]['creator']->data->user_status)){
                unset($lists['data'][$key]['creator']->data->user_status);
            }
            if(isset($lists['data'][$key]['creator']->allcaps)){
                unset($lists['data'][$key]['creator']->allcaps);
            }
           
        }

        return $lists;
    }

    public function set_complete_task_in_lists( $lists, $complete_tasks ) {
        $filter_tasks = [];

        foreach ( $complete_tasks['data'] as $key => $task ) {
            $filter_tasks[$task['task_list_id']][] = $task;
        }

        foreach ( $lists['data'] as $key => $list ) {
            //$lists['data'][$key]['complete_tasks']['meta'] = $complete_tasks['meta'];
            $lists['data'][$key]['complete_tasks']['data'] = [];
            if ( ! empty( $filter_tasks[$list['id']] ) ) {
                $lists['data'][$key]['complete_tasks']['data'] = $filter_tasks[$list['id']];
            }
        }

        return $lists;
    }

    public function listInbox ( WP_REST_Request $request ) {
        $project_id = intval( $request->get_param( 'project_id' ) );
        $tasks = Task::parent()->doesnthave('boardables')->where('project_id', $project_id)->get();

        $resource = new Collection ( $tasks, new Task_Transformer );

        return $this->get_response( $resource );

    }

    public function show( WP_REST_Request $request ) {
        $project_id   = intval( $request->get_param( 'project_id' ) );
        $task_list_id = intval( $request->get_param( 'task_list_id' ) );
        $with         = sanitize_text_field($request->get_param('with'));
        
        return $this->get_list( [
            'project_id'   => $project_id,
            'task_list_id' => $task_list_id,
            'with'         => $request->get_param( 'with' )
        ] );
    }

    public function get_list( $params ) {
        $project_id   = $params['project_id'];
        $task_list_id = $params['task_list_id'];
        $with         = empty( $params['with'] ) ? [] : $params['with'];
        $with         = wedevs_pm_get_prepare_data( $with );

        $task_list = Task_List::select(wedevs_pm_tb_prefix().'pm_boards.*')
            //->with( 'tasks' )
            ->where( wedevs_pm_tb_prefix().'pm_boards.id', $task_list_id )
            ->where( wedevs_pm_tb_prefix().'pm_boards.project_id', $project_id );

            $task_list = apply_filters( "wedevs_pm_task_list_show_query", $task_list, $project_id, $params );

            $task_list = $task_list->first();

        if ( $task_list == NULL ) {
            return $this->get_response( null,  [
                'message' => __( 'No elements found.', 'wedevs-project-manager' )
            ] );
        }

        $resource = new Item( $task_list, new Task_List_Transformer );

        $list =  $this->get_response( $resource );
        $list_id = [$task_list_id];

        if ( in_array( 'incomplete_tasks', $with ) ) {
            $incomplete_task_ids = ( new Task_Controller )->get_incomplete_task_ids( $list_id, $project_id );
            $incomplete_tasks    = ( new Task_Controller )->get_tasks( $incomplete_task_ids );

            $list['data']['incomplete_tasks']['data'] = $incomplete_tasks['data'];
        }

        if ( in_array( 'complete_tasks', $with ) ) {
            $complete_task_ids = ( new Task_Controller )->get_complete_task_ids( $list_id, $project_id );
            $complete_tasks    = ( new Task_Controller )->get_tasks( $complete_task_ids );

            $list['data']['complete_tasks']['data'] = $complete_tasks['data'];
        }

        return $list;
    }

    public static function create_tasklist( $data ) {
        $self = self::getInstance();
        $milestone_id       = $data[ 'milestone' ];
        $project_id         = $data[ 'project_id' ];
        $is_private         = $data[ 'privacy' ];
        $data['is_private'] = $is_private == 'true' || $is_private === true ? 1 : 0;

        $milestone     = ( new Milestone_Store() )->in_project( $milestone_id, $project_id );
        $latest_order  = Task_List::latest_order( $project_id );
        $data['order'] = $latest_order + 1;
        $task_list     = Task_List::create( $data );

        if ( $milestone ) {
            $self->attach_milestone( $task_list, $milestone );
        }

        do_action( 'wedevs_pm_new_task_list_before_response', $task_list, $data );
        $resource = new Item( $task_list, new Task_List_Transformer );

        $message = [
            'message' => __( 'A new task list has been created successfully.', 'wedevs-project-manager' )
        ];
        $response = $self->get_response( $resource, $message );
        do_action( 'wedevs_cpm_tasklist_new', $task_list->id, $project_id, $data );
        do_action( 'wedevs_pm_after_new_task_list', $response, $data );
        return $response;
    }

    public function store( WP_REST_Request $request ) {
        $data               = $this->extract_non_empty_values( $request );
        $milestone_id       = sanitize_text_field( $request->get_param( 'milestone' ) );
        $project_id         = intval( $request->get_param( 'project_id' ) );
        $is_private         = sanitize_text_field($request->get_param( 'privacy' ) );
        $data['is_private'] = $is_private == 'true' || $is_private === true ? 1 : 0;

        $milestone     = ( new Milestone_Store() )->in_project( $milestone_id, $project_id );
        $latest_order  = Task_List::latest_order($project_id);
        $data['order'] = $latest_order + 1;
        $task_list     = Task_List::create( $data );

        if ( $milestone ) {
            $this->attach_milestone( $task_list, $milestone );
        }

        do_action( 'wedevs_pm_new_task_list_before_response', $task_list, $request->get_params() );
        $resource = new Item( $task_list, new Task_List_Transformer );

        $message = [
            'message' => __( 'A new task list has been created successfully.', 'wedevs-project-manager' )
        ];
        $response = $this->get_response( $resource, $message );
        do_action( 'wedevs_cpm_tasklist_new', $task_list->id, $project_id, $request->get_params() );
        do_action( 'wedevs_pm_after_new_task_list', $response, $request->get_params() );
        return $response;
    }

    public function update( WP_REST_Request $request ) {
        $data = $this->extract_non_empty_values( $request );
        
        $project_id          = intval( $request->get_param( 'project_id' ) );
        $task_list_id        = intval( $request->get_param( 'task_list_id' ) );
        $milestone_id        = intval($request->get_param('milestone'));
        $data['description'] = wp_kses_post($request->get_param('description'));
        $is_private          = $request->get_param( 'privacy' );
        $data['is_private']  = $is_private == 'true' || $is_private === true ? 1 : 0;
        
        $milestone = ( new Milestone_Store() )->in_project( $milestone_id, $project_id );
        $task_list = Task_List::where( 'id', $task_list_id )
            ->where( 'project_id', $project_id )
            ->first();
        
        $task_list->update_model( $data );

        if ( $milestone ) {
            $this->attach_milestone( $task_list, $milestone );
        } else {
            $this->detach_milestone( $task_list );
        }

        do_action( 'wedevs_pm_update_task_list_before_response', $task_list, $request->get_params() );
        $resource = new Item( $task_list, new Task_List_Transformer );

        $message = [
            'message' => __( 'A task list has been updated successfully.', 'wedevs-project-manager' )
        ];

        $response = $this->get_response( $resource, $message );
        do_action( 'wedevs_cpm_tasklist_update', $task_list_id, $project_id, $request->get_params() );
        do_action( 'wedevs_pm_after_update_task_list', $response, $request->get_params() );
        return $response;
    }

    public static function delete_tasklist( $data ) {
        $self = self::getInstance();
        $project_id   = $data[ 'project_id' ];
        $task_list_id = $data[ 'task_list_id' ];
        $task_list = Task_List::where( 'id', $task_list_id )
            ->where( 'project_id', $project_id )
            ->first();

        do_action( 'wedevs_pm_before_delete_task_list', $task_list_id, $project_id );
        do_action( 'wedevs_cpm_delete_tasklist_prev', $task_list_id );
        // Delete relations
        $self->detach_all_relations( $task_list );

        // Delete the task list
        $task_list->delete();
        
        do_action( 'wedevs_cpm_delete_tasklist_after', $task_list_id );
        do_action( 'wedevs_pm_after_delete_task_list', $task_list );

        $message = [
            'message' => __( 'A task list has been deleted successfully.', 'wedevs-project-manager' )
        ];

        return $message;
    }

    public function destroy( WP_REST_Request $request ) {
        // Grab user inputs
        $project_id   = intval( $request->get_param( 'project_id' ) );
        $task_list_id = intval( $request->get_param( 'task_list_id' ) );

        // Select the task list to be deleted
        $task_list = Task_List::where( 'id', $task_list_id )
            ->where( 'project_id', $project_id )
            ->first();

        do_action( 'wedevs_pm_before_delete_task_list', $task_list_id, $project_id );
        do_action( 'wedevs_cpm_delete_tasklist_prev', $task_list_id );
        // Delete relations
        $this->detach_all_relations( $task_list );

        // Delete the task list
        $task_list->delete();
        
        do_action( 'wedevs_cpm_delete_tasklist_after', $task_list_id );
        do_action( 'wedevs_pm_after_delete_task_list', $task_list );

        $message = [
            'message' => __( 'A task list has been deleted successfully.', 'wedevs-project-manager' )
        ];

        return $this->get_response(false, $message);
    }

    private function attach_milestone( Task_List $task_list, Milestone $milestone ) {
        $boardables = new Boardable_Store();
        $boardable  = $boardables->find_first( [
            'boardable_id'   => $task_list->id,
            'boardable_type' => 'task_list',
            'board_type'     => 'milestone',
        ] );

        if ( !$boardable ) {
            $boardables->find_or_create( [
                'boardable_id'   => $task_list->id,
                'boardable_type' => 'task_list',
                'board_id'       => $milestone->id,
                'board_type'     => 'milestone'
            ] );
        } else {
            $boardables->update_item( $boardable, [
                'board_id' => $milestone->id
            ] );
        }
    }

    /**
     * Take a list out of its milestone.
     */
    private function detach_milestone( Task_List $task_list ) {
        ( new Boardable_Store() )->delete_where( [
            'boardable_id'   => $task_list->id,
            'boardable_type' => 'task_list',
            'board_type'     => 'milestone',
        ] );
    }

    private function detach_all_relations( Task_List $task_list ) {
        $comments = new Comment_Store();
        $files    = new File_Store();

        $comments->delete_on( 'task_list', $task_list->id );

        $tasks = $task_list->tasks;
        foreach ( $tasks as $task ) {
            $files->delete_where( [ 'fileable_type' => 'task', 'fileable_id' => $task->id ] );
            $comments->delete_on( 'task', $task->id, false );
            ( new Assignee_Store() )->delete_where( [ 'task_id' => $task->id ] );
            ( new Meta_Store() )->delete_where( [ 'entity_id' => $task->id, 'entity_type' => 'task' ] );
            Task::where('parent_id', $task->id)->delete();
            $task->delete();
        }
        ( new Meta_Store() )->delete_where( [ 'entity_id' => $task_list->id, 'entity_type' => 'task_list' ] );
        $files->delete_where( [ 'fileable_type' => 'task_list', 'fileable_id' => $task_list->id ] );
        $this->detach_milestone( $task_list );
    }

    public function attach_users( WP_REST_Request $request ) {
        $project_id = intval( $request->get_param( 'project_id' ) );
        $task_list_id = intval( $request->get_param( 'task_list_id' ) );

        $task_list = Task_List::where( 'id', $task_list_id )
            ->where( 'project_id', $project_id )
            ->first();

        $user_ids = explode( ',', $request->get_param( 'users' ) );

        if ( !empty( $user_ids ) ) {
            foreach ( $user_ids as $user_id ) {
                $data = [
                    'board_id' => $task_list->id,
                    'board_type' => 'task_list',
                    'boardable_id' => $user_id,
                    'boardable_type' => 'user'
                ];
                ( new Boardable_Store() )->find_or_create( $data );
            }
        }

        $resource = new Item( $task_list, new Task_List_Transformer );

        return $this->get_response( $resource );
    }

    public function detach_users( WP_REST_Request $request ) {
        $project_id = intval( $request->get_param( 'project_id' ) );
        $task_list_id = intval( $request->get_param( 'task_list_id' ) );

        $task_list = Task_List::where( 'id', $task_list_id )
            ->where( 'project_id', $project_id )
            ->first();

        $user_ids = array_map( 'intval', explode( ',', $request->get_param( 'users' ) ) );

        $task_list->users()->whereIn( 'boardable_id', $user_ids )->delete();

        $resource = new Item( $task_list, new Task_List_Transformer );

        return $this->get_response( $resource );
    }

    public function privacy( WP_REST_Request $request ) {
        $project_id = intval( $request->get_param( 'project_id' ) );
        $task_list_id = intval( $request->get_param( 'task_list_id' ) );
        $privacy = (int) filter_var( $request->get_param( 'is_private' ), FILTER_VALIDATE_BOOLEAN );

        // Bind the list to the gated project (IDOR guard).
        $task_list = Task_List::where( 'id', $task_list_id )->where( 'project_id', $project_id )->first();

        if ( ! $task_list ) {
            return new \WP_Error( 'pm_task_list', __( 'Task list not found in this project.', 'wedevs-project-manager' ), [ 'status' => 404 ] );
        }

        // The column is what list and task queries filter on; the meta stays for older readers.
        $task_list->update_model( [ 'is_private' => $privacy ] );
        wedevs_pm_update_meta( $task_list_id, $project_id, 'task_list', 'privacy', $privacy );
        return $this->get_response( NULL);
    }

    public function list_sorting( WP_REST_Request $request ) {

        $orders  = $request->get_param( 'orders' );

        if (! is_array($orders)) {
            wp_send_json_error(array('message' => 'Invalid orders parameter'));
            return;
        }

        $orders  = array_reverse( $orders );

        foreach ( $orders as $index => $order ) {
            //$index   = empty( $order['index'] ) ? 0 : intval( $order['index'] );
            $list_id = empty( $order['id'] ) ? '' : intval( $order['id'] );

            $boards = new Board_Store();
            $board  = $boards->find_first( [ 'id' => $list_id, 'type' => 'task_list' ] );

            if ( $board ) {
                $boards->update_item( $board, [ 'order' => $index ] );
            }
        }

        wp_send_json_success();
    }

    public function list_search( WP_REST_Request $request ) {

        $project_id  = intval( $request->get_param( 'project_id' ) );
        $title       = sanitize_text_field( $request->get_param( 'title' ) ); 
        $is_archive  = $request->get_param( 'is_archive' );

        // Always scoped to the route's project: without a title the old closure
        // added no condition and the query failed (or listed every project's lists).
        global $wpdb;
        $query = Task_List::where( 'project_id', $project_id );
        $table = esc_sql( wedevs_pm_tb_prefix() . 'pm_boards' );
        $query->whereRaw( '1 = 1' . Privacy::where_visible(
            'task_list',
            "{$table}.id",
            $wpdb->prepare( "{$table}.created_by = %d", get_current_user_id() )
        ) );

        if ( ! empty( $title ) ) {
            $query->where( 'title', 'like', '%' . $title . '%' );

            if ( ! empty( $is_archive ) ) {
                $query->where( 'status', $is_archive == 'yes' ? 0 : 1 );
            }
        }

        $task_lists = $query->get();

        $resource = new Collection( $task_lists, new Task_List_Transformer );

        return $this->get_response( $resource );
    }

    public function get_lists_tasks_count( $list_ids, $project_id, $filter_params = [] ) {
        global $wpdb;

        if ( empty( $list_ids ) ) {
            $list_ids[] = 0;
        }

        if ( ! \is_array( $list_ids ) ) {
            $list_ids = [];
        }

        $list_ids_sanitized = array_map( 'intval', $list_ids );
        $list_ids_placeholders = implode( ',', array_fill( 0, \count( $list_ids_sanitized ), '%d' ) );
        $filter       = '';
        $filter_values = [];
        $join         = '';

        // The caller always sets the key, so an unset filter arrives as ''. Casting
        // that to int made every count query say 'status = 0', which both hid
        // completed tasks from an unfiltered count and made a 'complete' filter
        // count the incomplete ones instead.
        $status       = ( ! isset( $filter_params['status'] ) || $filter_params['status'] === '' || $filter_params['status'] === null ) ? false : $filter_params['status'];
        $due_date     = empty( $filter_params['due_date'] ) ? false : gmdate( 'Y-m-d', strtotime( $filter_params['due_date'] ) );
        $assignees    = empty( $filter_params['users'] ) ? [] : $filter_params['users'];
        $title        = empty( $filter_params['title'] ) ? '' : $filter_params['title'];
        // Priority 0 is Low, a real choice, so empty() would silently drop it.
        $priority     = ( ! isset( $filter_params['priority'] ) || $filter_params['priority'] === null || $filter_params['priority'] === '' ) ? null : \intval( $filter_params['priority'] );
        $labels       = empty( $filter_params['labels'] ) ? [] : array_map( 'intval', (array) $filter_params['labels'] );
        $types        = empty( $filter_params['types'] ) ? [] : array_map( 'intval', (array) $filter_params['types'] );
        $milestone    = empty( $filter_params['milestone'] ) ? 0 : \intval( $filter_params['milestone'] );

        if ( $status !== false ) {
            if ( ! is_numeric( $status ) ) {
                $status = $status == 'complete' ? 1 : 0;
            }

            $filter .= ' AND itasks.status = %d';
            $filter_values[] = \intval( $status );
        }

        if ( ! empty( $due_date ) ) {
            switch ( $due_date ) {
                case 'overdue':
                    $today = gmdate( 'Y-m-d', strtotime( current_time('mysql') ) );
                    $filter .= ' AND itasks.due_date < %s';
                    $filter_values[] = $today;
                    break;

                case 'today':
                    $today = gmdate('Y-m-d', strtotime( current_time('mysql') ) );
                    // Whole day: stored due dates can carry a time, so '= today' missed them.
                    $filter .= ' AND itasks.due_date >= %s AND itasks.due_date < %s';
                    $filter_values[] = $today;
                    $filter_values[] = gmdate( 'Y-m-d', strtotime( $today . ' +1 day' ) );
                    break;

                case 'week':
                    $today = gmdate('Y-m-d', strtotime( current_time('mysql') ) );
                    $last = gmdate('Y-m-d', strtotime( current_time('mysql') . '-1 week' ) );

                    $filter .= ' AND itasks.due_date >= %s';
                    $filter .= ' AND itasks.due_date < %s';
                    $filter_values[] = $last;
                    $filter_values[] = gmdate( 'Y-m-d', strtotime( $today . ' +1 day' ) );
                    break;
            }
        }

        if ( ! empty( $title ) ) {
            $filter .= " AND itasks.title LIKE %s";
            $filter_values[] = '%' . $wpdb->esc_like( $title ) . '%';
        }

        if ( $priority !== null ) {
            $filter .= ' AND itasks.priority = %d';
            $filter_values[] = $priority;
        }

        if ( ! empty( $labels ) ) {
            // The label pivot only exists where the Pro Label module shipped.
            $tb_label_task = $wpdb->prefix . 'pm_task_label_task';
            $label_table_exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $tb_label_task ) );

            if ( $label_table_exists === $tb_label_task ) {
                $label_placeholders = implode( ',', array_fill( 0, \count( $labels ), '%d' ) );
                $filter .= " AND itasks.id IN ( SELECT task_id FROM {$tb_label_task} WHERE label_id IN ({$label_placeholders}) )";
                $filter_values = [...$filter_values, ...$labels];
            }
        }

        if ( ! empty( $types ) ) {
            $type_placeholders = implode( ',', array_fill( 0, \count( $types ), '%d' ) );
            $filter .= " AND itasks.id IN ( SELECT task_id FROM {$wpdb->prefix}pm_task_type_task WHERE type_id IN ({$type_placeholders}) )";
            $filter_values = [...$filter_values, ...$types];
        }

        if ( ! empty( $milestone ) ) {
            $filter .= " AND itasks.id IN ( SELECT boardable_id FROM {$wpdb->prefix}pm_boardables WHERE boardable_type = 'task' AND board_type = 'milestone' AND board_id = %d )";
            $filter_values[] = $milestone;
        }

        if ( ! empty( $assignees ) ) {
            $join .= $wpdb->prepare( " LEFT JOIN {$wpdb->prefix}pm_assignees as asign ON asign.task_id=itasks.id" );

            if ( \is_array( $assignees ) && $assignees[0] != 0 ) {
                $assignees_sanitized = array_map( 'intval', $assignees );
                $assignees_placeholders = implode( ',', array_fill( 0, \count( $assignees_sanitized ), '%d' ) );
                $filter .= " AND asign.assigned_to IN({$assignees_placeholders})";
                $filter_values = [...$filter_values, ...$assignees_sanitized];

            } else if ( !\is_array( $assignees ) && $assignees != 0) {
                $filter .= ' AND asign.assigned_to = %d';
                $filter_values[] = \intval( $assignees );
            }
        }

        $join .= apply_filters( 'wedevs_pm_incomplete_task_query_join', '', $project_id );
        $filter .= apply_filters( 'wedevs_pm_incomplete_task_query_where', '', $project_id );

        // Ensure $join and $filter are strings to avoid null/undefined issues
        $join = is_string($join) ? $join : '';
        $filter = is_string($filter) ? $filter : '';

        // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- $join is built safely via apply_filters() which allows extensibility for custom JOIN clauses
        $rows = $wpdb->get_results(  $wpdb->prepare(
            "SELECT DISTINCT bo.board_id, itasks.id, itasks.status
            FROM {$wpdb->prefix}pm_tasks as itasks
            LEFT JOIN {$wpdb->prefix}pm_boardables as bo ON bo.boardable_id=itasks.id
            {$join}
            WHERE
            bo.board_id IN ({$list_ids_placeholders})
            AND
            bo.boardable_type = 'task'
            AND
            itasks.project_id=%d
            {$filter}",
            [...$list_ids_sanitized, $project_id, ...$filter_values]
        ) );
        $returns = [];

        // Grouped in PHP: MySQL's GROUP_CONCAT ... SEPARATOR does not run on SQLite.
        foreach ( (array) $rows as $row ) {
            if ( ! isset( $returns[ $row->board_id ] ) ) {
                $returns[ $row->board_id ] = (object) [
                    'board_id'             => $row->board_id,
                    'incompleted_task_ids' => [],
                    'completed_task_ids'   => [],
                ];
            }

            if ( (int) $row->status === 0 ) {
                $returns[ $row->board_id ]->incompleted_task_ids[] = $row->id;
            } elseif ( (int) $row->status === 1 ) {
                $returns[ $row->board_id ]->completed_task_ids[] = $row->id;
            }
        }

        return $returns;
    }

    public function get_milestone_by_list_ids( $list_ids ) {
        return ( new Milestone_Store() )->for_lists( (array) $list_ids );
    }

}
