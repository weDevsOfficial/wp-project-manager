<?php

namespace WeDevs\PM\Task_List\Controllers;

use WP_REST_Request;
use WeDevs\PM\Task_List\Models\Task_List;
use WeDevs\PM\Task_List\DataStore\Task_List_Store;
use WeDevs\PM\Common\Privacy;
use WeDevs\PM\Common\Prefetch;
use WeDevs\PM\Task\DataStore\Task_Store;
use WeDevs\PM\Common\DataStore\Boardable_Store;
use WeDevs\PM\Common\DataStore\Assignee_Store;
use WeDevs\PM\Common\DataStore\Meta_Store;
use WeDevs\PM\Common\Traits\Request_Filter;
use WeDevs\PM\Milestone\Models\Milestone;
use WeDevs\PM\Milestone\DataStore\Milestone_Store;
use WeDevs\PM\Milestone\Controllers\Milestone_Controller;
use WeDevs\PM\Comment\Controllers\Comment_Controller;
use WeDevs\PM\Comment\DataStore\Comment_Store;
use WeDevs\PM\File\Controllers\File_Controller;
use WeDevs\PM\File\DataStore\File_Store;
use WeDevs\PM\Common\DataStore\Board_Store;
use WeDevs\PM\Task\Controllers\Task_Controller as Task_Controller;
use WeDevs\PM\User\Helper\User_Response;
use WeDevs\PM\Core\Router\WP_Router;
use WeDevs\PM\REST\RestController;


class Task_List_Controller extends RestController {

    use Request_Filter;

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

        $project_id             = intval( $request->get_param( 'project_id' ) );
        $per_page               = intval( $request->get_param( 'per_page' ) );
        $status                 = $request->get_param( 'status' );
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

        $title = sanitize_text_field( $request->get_param( 'title' ) );
        $extra = ' AND b.status IN (' . implode( ',', array_map( 'intval', (array) $status ) ?: [ -1 ] ) . ')';

        if ( ! empty( $title ) ) {
            $extra .= $wpdb->prepare( ' AND b.title LIKE %s', '%' . $wpdb->esc_like( $title ) . '%' );
        }

        // Private lists stay out unless the user made them (they were filtered by pm-pro).
        $extra .= Privacy::where_visible( 'task_list', 'b.id', $wpdb->prepare( 'b.created_by = %d', get_current_user_id() ) );

        $store = new Task_List_Store();

        if ( $per_page == '-1' ) {
            $per_page = $store->project_page( $project_id, $extra, 0, 1 )['total'];
            $per_page = $per_page > 0 ? $per_page : 1;
        }

        $task_lists = $store->project_page( $project_id, $extra, (int) $per_page, $page );
        $list_ids   = array_map( function ( Task_List $list ) {
            return $list->get_id();
        }, $task_lists['items'] );

        $milestones        = $this->get_milestone_by_list_ids( $list_ids );
        $lists_tasks_count = $this->get_lists_tasks_count( $list_ids, $project_id );

        $lists = $this->collection_response( Prefetch::run( function () use ( $task_lists, $list_ids, $milestones, $lists_tasks_count ) {
            do_action( 'wedevs_pm_prefetch_lists', $list_ids );

            return array_map( function ( Task_List $list ) use ( $milestones, $lists_tasks_count ) {
                $id = $list->get_id();

                return self::prepare_list_row( $list, [ 'data' => empty( $milestones[ $id ] ) ? [] : $milestones[ $id ] ], empty( $lists_tasks_count[ $id ] ) ? [] : $lists_tasks_count[ $id ] );
            }, $task_lists['items'] );
        } ), $task_lists['total'], $per_page, $page );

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
        $task_list    = ( new Task_List_Store() )->in_project( $task_list_id, $project_id );

        // A private list reads as missing (it was filtered by pm-pro).
        if ( $task_list && in_array( $task_list->get_id(), Privacy::hidden_ids( 'task_list' ), true ) ) {
            $task_list = null;
        }

        if ( $task_list == NULL ) {
            return [
                'message' => __( 'No elements found.', 'wedevs-project-manager' )
            ];
        }

        $list    = self::list_response( $task_list );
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

    /**
     * A list as the API returns it: its columns (through the
     * wedevs_pm_task_list_transform filter), then creator, updater and
     * milestone, and the includes asked for with ?with= at $scope.
     *
     * @param Task_List $list  List.
     * @param string    $scope Include path of the list, e.g. 'task_list.' inside a task.
     *
     * @return array
     */
    public static function prepare_list( Task_List $list, $scope = '' ) {
        $data = [
            'id'          => (int) $list->id,
            'title'       => html_entity_decode( $list->title, ENT_QUOTES, 'UTF-8' ),
            'description' => wedevs_pm_filter_content_url( $list->description ),
            'order'       => (int) $list->order,
            'status'      => $list->status,
            'created_at'  => wedevs_pm_format_date( $list->created_at ),
            'meta'        => self::list_meta( $list ),
            'extra'       => true,
            'project_id'  => $list->project_id

        ];

        $data     = apply_filters( 'wedevs_pm_task_list_transform', $data, $list );
        $includes = self::includes( 'wedevs_pm_task_list_transformer_default_includes', [ 'creator', 'updater', 'milestone' ], [ 'assignees', 'tasks', 'complete_tasks', 'incomplete_tasks', 'comments', 'files' ], $scope );
        $request  = WP_Router::$request;

        foreach ( $includes as $include ) {
            switch ( $include ) {
                case 'creator':
                    $data['creator'] = User_Response::item( $list->created_by );
                    break;

                case 'updater':
                    $data['updater'] = User_Response::item( $list->updated_by );
                    break;

                case 'milestone':
                    $milestone = self::milestone_of( $list->get_id() );

                    // A private milestone the user may not see is left out, as when there is none.
                    if ( $milestone && ! in_array( $milestone->get_id(), Privacy::hidden_ids( 'milestone' ), true ) ) {
                        $data['milestone'] = [ 'data' => Milestone_Controller::prepare_milestone( $milestone, $scope . 'milestone.' ) ];
                    }
                    break;

                case 'assignees':
                    $data['assignees'] = User_Response::collection( self::list_user_ids( $list->get_id() ) );
                    break;

                case 'tasks':
                    // Private tasks stay out, as in task_page().
                    $tasks = ( new Task_Store() )->on_board( $list->id, 'task_list', [ 'extra' => Privacy::where_visible( 'task', 't.id' ) ] );

                    $data['tasks'] = [ 'data' => Task_Controller::prepare_tasks( $tasks['items'], $scope . 'tasks.', $tasks['orders'] ) ];
                    break;

                case 'complete_tasks':
                case 'incomplete_tasks':
                    $data[ $include ] = self::task_page( $list, 'complete_tasks' === $include, $scope . $include . '.' );
                    break;

                case 'comments':
                    $page = $request ? ( $request->get_param( 'comment_page' ) ?? 1 ) : 1;

                    $data['comments'] = Comment_Controller::thread( 'task_list', $list->id, $scope . 'comments.', (int) wedevs_pm_config( 'app.comment_per_page' ), is_scalar( $page ) ? $page : 1 );
                    break;

                case 'files':
                    $page = $request ? ( $request->get_param( 'file_page' ) ?? 1 ) : 1;

                    $data['files'] = File_Controller::attached_page( 'task_list', $list->id, 10, $page );
                    break;
            }
        }

        return $data;
    }

    /**
     * { data: list } with the top-level keys of $extra first.
     *
     * @param Task_List $list  List.
     * @param array     $extra Top-level keys.
     *
     * @return array
     */
    public static function list_response( Task_List $list, array $extra = [] ) {
        return array_merge( $extra, [ 'data' => self::prepare_list( $list ) ] );
    }

    /**
     * A list in the short shape of the lists screen, with empty task slots
     * and the task counts from get_lists_tasks_count().
     *
     * @param Task_List    $list      List.
     * @param array|null   $milestone { data: milestone row } (lists screen) or null (filter).
     * @param object|array $counts    Row of get_lists_tasks_count(), or [].
     *
     * @return array
     */
    public static function prepare_list_row( Task_List $list, $milestone, $counts ) {
        $count = function ( $key ) use ( $counts ) {
            return ( ! empty( $counts ) && ! empty( $counts->$key ) && is_array( $counts->$key ) ) ? count( $counts->$key ) : 0;
        };

        // The whitelisted user shape: a raw WP_User carried the password hash and capabilities.
        $creator = empty( $list->created_by ) ? [] : User_Response::item( $list->created_by );

        $data = [
            'id'               => (int) $list->id,
            'title'            => html_entity_decode( $list->title, ENT_QUOTES, 'UTF-8' ),
            'description'      => wedevs_pm_filter_content_url( $list->description ),
            'order'            => (int) $list->order,
            'status'           => $list->status,
            'created_at'       => wedevs_pm_format_date( $list->created_at ),
            'meta'             => [
                'total_tasks'            => $count( 'completed_task_ids' ) + $count( 'incompleted_task_ids' ),
                'total_complete_tasks'   => $count( 'completed_task_ids' ),
                'total_incomplete_tasks' => $count( 'incompleted_task_ids' ),
                'total_comments'         => 0,
                'total_assignees'        => 0,
                'totla_files'            => 0,
            ],
            'extra'            => true,
            'milestone'        => $milestone,
            'incomplete_tasks' => ['data' => []],
            'complete_tasks'   => ['data' => []],
            'creator'          => $creator && $creator['data'] ? $creator : [],
            'project_id'       => $list->project_id
        ];

        return apply_filters( 'wedevs_pm_task_list_transform', $data, $list );
    }

    /**
     * The list's meta: its pm_meta values and counts.
     *
     * @param Task_List $list List.
     *
     * @return array
     */
    private static function list_meta( Task_List $list ) {
        $id     = $list->get_id();
        $counts = Prefetch::get( 'list.counts', $id, function ( $ids ) {
            // Private tasks are not counted (they were filtered by pm-pro).
            return ( new Task_Store() )->list_counts_of( $ids, Privacy::where_visible( 'task', 't.id' ) );
        }, [ 'total' => 0, 'complete' => 0, 'incomplete' => 0 ] );

        return array_merge( Prefetch::get( 'list.meta', $id, function ( $ids ) {
            return ( new Meta_Store() )->meta_values_of( 'task_list', $ids );
        }, [] ), [
            'total_tasks'            => $counts['total'],
            'total_complete_tasks'   => $counts['complete'],
            'total_incomplete_tasks' => $counts['incomplete'],
            'total_comments'         => (int) Prefetch::get( 'list.comments', $id, function ( $ids ) {
                return ( new Comment_Store() )->count_on( 'task_list', $ids );
            }, 0 ),
            'totla_files'            => Prefetch::get( 'list.files', $id, function ( $ids ) {
                return ( new File_Store() )->count_by( 'fileable_id', $ids, [ 'fileable_type' => 'task_list' ], Privacy::where_visible( 'file', 'id' ) );
            }, 0 ),
            'total_assignees'        => count( self::list_user_ids( $id ) ),
        ] );
    }

    /**
     * A list's milestone (Milestone_Store::for_item()).
     *
     * @param int $list_id List id.
     *
     * @return Milestone|null
     */
    private static function milestone_of( $list_id ) {
        return Prefetch::get( 'list.milestone', $list_id, function ( $ids ) {
            return ( new Milestone_Store() )->for_items( 'task_list', $ids );
        } );
    }

    /**
     * Users of a list (Task_List_Store::user_ids()).
     *
     * @param int $list_id List id.
     *
     * @return int[]
     */
    private static function list_user_ids( $list_id ) {
        return Prefetch::get( 'list.users', $list_id, function ( $ids ) {
            return ( new Task_List_Store() )->user_ids_of( $ids );
        }, [] );
    }

    /**
     * Lists as prepare_list() answers them, their counts, meta, users and
     * milestones read for all of them at once.
     *
     * @param Task_List[] $lists Lists.
     * @param string      $scope Include path of each list.
     *
     * @return array[]
     */
    public static function prepare_lists( array $lists, $scope = '' ) {
        return Prefetch::run( function () use ( $lists, $scope ) {
            self::want_lists( array_map( function ( Task_List $list ) {
                return $list->get_id();
            }, $lists ) );

            $users      = [];
            $milestones = [];

            foreach ( $lists as $list ) {
                array_push( $users, $list->created_by, $list->updated_by );

                $milestone  = self::milestone_of( $list->get_id() );
                $milestones = $milestone ? array_merge( $milestones, [ $milestone->get_id() ] ) : $milestones;
            }

            Milestone_Controller::want_milestones( $milestones );
            User_Response::prime( $users );

            return array_map( function ( Task_List $list ) use ( $scope ) {
                return self::prepare_list( $list, $scope );
            }, $lists );
        } );
    }

    /**
     * Queue lists for the batched reads of prepare_list() (inside a Prefetch::run()).
     *
     * @param int[] $list_ids List ids.
     *
     * @return void
     */
    public static function want_lists( array $list_ids ) {
        foreach ( [ 'list.counts', 'list.meta', 'list.comments', 'list.files', 'list.users', 'list.milestone' ] as $group ) {
            Prefetch::want( $group, $list_ids );
        }

        /**
         * Lets add-ons queue the page's list ids for their own Prefetch
         * groups read in wedevs_pm_task_list_transform.
         *
         * @param int[] $list_ids List ids.
         */
        do_action( 'wedevs_pm_prefetch_lists', $list_ids );
    }

    /**
     * A page of the list's complete or incomplete tasks, by list order.
     *
     * @param Task_List $list     List.
     * @param bool      $complete Complete tasks, else incomplete ones.
     * @param string    $scope    Include path of the tasks.
     *
     * @return array { data: [...], meta: { pagination } }
     */
    private static function task_page( Task_List $list, $complete, $scope ) {
        $prefix         = $complete ? 'complete' : 'incomplete';
        $request        = WP_Router::$request;
        $page           = $request ? ( $request->get_param( $prefix . '_task_page' ) ?? 1 ) : 1;
        $page           = is_scalar( $page ) ? max( 1, (int) $page ) : 1;
        $per_page_count = $request ? ( $request->get_param( $prefix . '_task_per_page' ) ?? 0 ) : 0;
        $per_page       = wedevs_pm_get_setting( $prefix . '_tasks_per_page' );
        $per_page       = $per_page ? $per_page : 5;

        if ( is_scalar( $per_page_count ) && intval( $per_page_count ) ) {
            $per_page = $per_page_count;
        }

        $store = new Task_Store();
        // Private tasks stay out (they were filtered by pm-pro).
        $args  = [ 'status' => $complete ? 1 : 0, 'extra' => Privacy::where_visible( 'task', 't.id' ) ];

        if ( $per_page == '-1' ) {
            $per_page = $store->on_board( $list->id, 'task_list', $args )['total'];
        }

        // A page size of 0 meant the ORM's default of 15.
        $per_page = (int) $per_page ? (int) $per_page : 15;
        $tasks    = $store->on_board( $list->id, 'task_list', $args + [ 'orderby' => 'l.`order` ASC', 'per_page' => $per_page, 'page' => $page ] );
        $items    = Task_Controller::prepare_tasks( $tasks['items'], $scope, $tasks['orders'] );

        return [
            'data' => $items,
            'meta' => [ 'pagination' => self::pagination( $tasks['total'], count( $items ), $per_page, $page ) ],
        ];
    }

    public static function create_tasklist( $data ) {
        $self = self::getInstance();
        $milestone_id       = $data[ 'milestone' ];
        $project_id         = $data[ 'project_id' ];
        $is_private         = $data[ 'privacy' ];
        $data['is_private'] = Privacy::flag( $is_private );

        $store         = new Task_List_Store();
        $milestone     = ( new Milestone_Store() )->in_project( $milestone_id, $project_id );
        $latest_order  = $store->latest_order( $project_id );
        $data['order'] = $latest_order + 1;
        $task_list     = $store->create_item( $data );

        if ( $milestone ) {
            $self->attach_milestone( $task_list, $milestone );
        }

        do_action( 'wedevs_pm_new_task_list_before_response', $task_list, $data );

        $message = [
            'message' => __( 'A new task list has been created successfully.', 'wedevs-project-manager' )
        ];
        $response = self::list_response( $task_list, $message );
        do_action( 'wedevs_cpm_tasklist_new', $task_list->id, $project_id, $data );
        do_action( 'wedevs_pm_after_new_task_list', $response, $data );
        return $response;
    }

    public function store( WP_REST_Request $request ) {
        $data               = $this->extract_non_empty_values( $request );
        $milestone_id       = sanitize_text_field( $request->get_param( 'milestone' ) );
        $project_id         = intval( $request->get_param( 'project_id' ) );
        $is_private         = sanitize_text_field($request->get_param( 'privacy' ) );
        $data['is_private'] = Privacy::flag( $is_private );

        $store         = new Task_List_Store();
        $milestone     = ( new Milestone_Store() )->in_project( $milestone_id, $project_id );
        $latest_order  = $store->latest_order($project_id);
        $data['order'] = $latest_order + 1;
        $task_list     = $store->create_item( $data );

        if ( $milestone ) {
            $this->attach_milestone( $task_list, $milestone );
        }

        do_action( 'wedevs_pm_new_task_list_before_response', $task_list, $request->get_params() );

        $message = [
            'message' => __( 'A new task list has been created successfully.', 'wedevs-project-manager' )
        ];
        $response = self::list_response( $task_list, $message );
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
        $data['is_private']  = Privacy::flag( $is_private );

        $store     = new Task_List_Store();
        $milestone = ( new Milestone_Store() )->in_project( $milestone_id, $project_id );
        $task_list = $store->in_project( $task_list_id, $project_id );

        if ( ! $task_list ) {
            return new \WP_Error( 'pm_task_list', __( 'Task list not found in this project.', 'wedevs-project-manager' ), [ 'status' => 404 ] );
        }

        $task_list = $store->update_item( $task_list, $data );

        if ( $milestone ) {
            $this->attach_milestone( $task_list, $milestone );
        } else {
            $linked = ( new Milestone_Store() )->for_item( 'task_list', $task_list->get_id() );

            // A private milestone the user may not see is not on their form: an empty field does not take it off.
            if ( ! $linked || ! Privacy::hides( 'milestone', $linked ) ) {
                $this->detach_milestone( $task_list );
            }
        }

        do_action( 'wedevs_pm_update_task_list_before_response', $task_list, $request->get_params() );

        $message = [
            'message' => __( 'A task list has been updated successfully.', 'wedevs-project-manager' )
        ];

        $response = self::list_response( $task_list, $message );
        do_action( 'wedevs_cpm_tasklist_update', $task_list_id, $project_id, $request->get_params() );
        do_action( 'wedevs_pm_after_update_task_list', $response, $request->get_params() );
        return $response;
    }

    public static function delete_tasklist( $data ) {
        $self = self::getInstance();

        return $self->remove_list( $data[ 'task_list_id' ], $data[ 'project_id' ] );
    }

    public function destroy( WP_REST_Request $request ) {
        // Grab user inputs
        $project_id   = intval( $request->get_param( 'project_id' ) );
        $task_list_id = intval( $request->get_param( 'task_list_id' ) );

        return $this->remove_list( $task_list_id, $project_id );
    }

    /**
     * Delete a list with its tasks, comments, files, meta and milestone link.
     *
     * @param int $task_list_id List id.
     * @param int $project_id   Project id the list must be in.
     *
     * @return array|\WP_Error { message }
     */
    private function remove_list( $task_list_id, $project_id ) {
        $store     = new Task_List_Store();
        $task_list = $store->in_project( $task_list_id, $project_id );

        if ( ! $task_list ) {
            return new \WP_Error( 'pm_task_list', __( 'Task list not found in this project.', 'wedevs-project-manager' ), [ 'status' => 404 ] );
        }

        do_action( 'wedevs_pm_before_delete_task_list', $task_list_id, $project_id );
        do_action( 'wedevs_cpm_delete_tasklist_prev', $task_list_id );
        // Delete relations
        $this->detach_all_relations( $task_list );

        // Delete the task list
        $store->delete( $task_list->id );

        do_action( 'wedevs_cpm_delete_tasklist_after', $task_list_id );
        do_action( 'wedevs_pm_after_delete_task_list', $task_list );

        $message = [
            'message' => __( 'A task list has been deleted successfully.', 'wedevs-project-manager' )
        ];

        return $message;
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
        $store    = new Task_Store();

        $comments->delete_on( 'task_list', $task_list->id );

        foreach ( $store->on_board( $task_list->id, 'task_list' )['items'] as $task ) {
            $files->delete_where( [ 'fileable_type' => 'task', 'fileable_id' => $task->id ] );
            $comments->delete_on( 'task', $task->id, false );
            ( new Assignee_Store() )->delete_where( [ 'task_id' => $task->id ] );
            ( new Meta_Store() )->delete_where( [ 'entity_id' => $task->id, 'entity_type' => 'task' ] );
            $store->delete_where( [ 'parent_id' => $task->id ] );
            $store->delete( $task->id );
        }
        ( new Meta_Store() )->delete_where( [ 'entity_id' => $task_list->id, 'entity_type' => 'task_list' ] );
        $files->delete_where( [ 'fileable_type' => 'task_list', 'fileable_id' => $task_list->id ] );
        $this->detach_milestone( $task_list );
    }

    public function attach_users( WP_REST_Request $request ) {
        $project_id = intval( $request->get_param( 'project_id' ) );
        $task_list_id = intval( $request->get_param( 'task_list_id' ) );
        $task_list    = ( new Task_List_Store() )->in_project( $task_list_id, $project_id );

        if ( ! $task_list ) {
            return new \WP_Error( 'pm_task_list', __( 'Task list not found in this project.', 'wedevs-project-manager' ), [ 'status' => 404 ] );
        }

        // Only project members, so an id cannot name (and read back) any site user.
        $user_ids = array_intersect( wp_parse_id_list( wedevs_pm_id_list( $request->get_param( 'users' ) ) ), ( new \WeDevs\PM\Project\DataStore\Project_Store() )->user_ids( $project_id ) );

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

        return self::list_response( $task_list );
    }

    public function detach_users( WP_REST_Request $request ) {
        $project_id = intval( $request->get_param( 'project_id' ) );
        $task_list_id = intval( $request->get_param( 'task_list_id' ) );
        $task_list    = ( new Task_List_Store() )->in_project( $task_list_id, $project_id );

        if ( ! $task_list ) {
            return new \WP_Error( 'pm_task_list', __( 'Task list not found in this project.', 'wedevs-project-manager' ), [ 'status' => 404 ] );
        }

        $user_ids = wp_parse_id_list( wedevs_pm_id_list( $request->get_param( 'users' ) ) );

        ( new Boardable_Store() )->delete_where( [
            'board_id'       => $task_list->id,
            'board_type'     => 'task_list',
            'boardable_type' => 'user',
            'boardable_id'   => $user_ids,
        ] );

        return self::list_response( $task_list );
    }

    public function privacy( WP_REST_Request $request ) {
        $project_id = intval( $request->get_param( 'project_id' ) );
        $task_list_id = intval( $request->get_param( 'task_list_id' ) );
        $privacy = (int) filter_var( $request->get_param( 'is_private' ), FILTER_VALIDATE_BOOLEAN );
        $store   = new Task_List_Store();

        // Bind the list to the gated project (IDOR guard).
        $task_list = $store->in_project( $task_list_id, $project_id );

        if ( ! $task_list ) {
            return new \WP_Error( 'pm_task_list', __( 'Task list not found in this project.', 'wedevs-project-manager' ), [ 'status' => 404 ] );
        }

        // The column is what list and task queries filter on; the meta stays for older readers.
        $store->update_item( $task_list, [ 'is_private' => $privacy ] );
        wedevs_pm_update_meta( $task_list_id, $project_id, 'task_list', 'privacy', $privacy );
        return [];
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
            $board  = $boards->find_first( [ 'id' => $list_id, 'type' => 'task_list', 'project_id' => intval( $this->url_param( $request, 'project_id' ) ) ] );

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
        $table = esc_sql( Task_List::table() );
        $where = [ 'project_id' => $project_id ];
        $extra = Privacy::where_visible(
            'task_list',
            "{$table}.id",
            $wpdb->prepare( "{$table}.created_by = %d", get_current_user_id() )
        );

        if ( ! empty( $title ) ) {
            $extra .= $wpdb->prepare( ' AND title LIKE %s', '%' . $wpdb->esc_like( $title ) . '%' );

            if ( ! empty( $is_archive ) ) {
                $where['status'] = $is_archive == 'yes' ? 0 : 1;
            }
        }

        $task_lists = ( new Task_List_Store() )->paginate( $where, 0, 1, '', $extra );

        return [ 'data' => self::prepare_lists( $task_lists['items'] ) ];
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
        // Private tasks follow the one privacy rule on Free alone too; Pro's filter adds the same condition.
        $filter .= \WeDevs\PM\Common\Privacy::where_visible( 'task', 'itasks.id' );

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
