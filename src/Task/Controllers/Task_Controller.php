<?php

namespace WeDevs\PM\Task\Controllers;

use WP_REST_Request;
use WeDevs\PM\Task\Models\Task;
use WeDevs\PM\Task\DataStore\Task_Store;
use WeDevs\PM\Common\Traits\Transformer_Manager;
use WeDevs\PM\Task_List\Models\Task_List;
use WeDevs\PM\Task_List\DataStore\Task_List_Store;
use WeDevs\PM\Project\DataStore\Project_Store;
use WeDevs\PM\Common\Privacy;
use WeDevs\PM\Common\Prefetch;
use WeDevs\PM\Common\DataStore\Boardable_Store;
use WeDevs\PM\Common\DataStore\Board_Store;
use WeDevs\PM\Common\DataStore\Assignee_Store;
use WeDevs\PM\Common\DataStore\Meta_Store;
use WeDevs\PM\Core\Abstracts\Base_Store;
use WeDevs\PM\Core\Abstracts\Base_Model;
use WeDevs\PM\Core\DB_Connection\Model as ORM_Model;
use WeDevs\PM\Common\Traits\Request_Filter;
use WeDevs\PM\Common\Traits\Last_Activity;
use WeDevs\PM\Comment\Controllers\Comment_Controller;
use WeDevs\PM\Comment\DataStore\Comment_Store;
use WeDevs\PM\File\Controllers\File_Controller;
use WeDevs\PM\File\DataStore\File_Store;
use WeDevs\PM\Activity\DataStore\Activity_Store;
use WeDevs\PM\Activity\Controllers\Activity_Controller;
use WeDevs\PM\Task_List\Controllers\Task_List_Controller as Task_List_Controller;
use WeDevs\PM\Settings\DataStore\Task_Type_Store;
use WeDevs\PM\Task\Helper\Task as Task_Helper;
use WeDevs\PM\Task\Observers\Task_Observer;
use WeDevs\PM\User\Helper\Avatar;
use WeDevs\PM\User\Helper\User_Response;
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
        $store      = new Task_Store();
        $where      = [ 'project_id' => $project_id, 'parent_id' => 0 ];
        // Private tasks and tasks of private lists stay out (they were filtered by pm-pro).
        $extra      = Privacy::where_visible( 'task', 'id' );

        if ( $search ) {
            global $wpdb;

            $extra .= $wpdb->prepare( ' AND title LIKE %s', '%' . $wpdb->esc_like( $search ) . '%' );
            $tasks  = $store->paginate( $where, 0, 1, '`created_at` DESC', $extra );

            return [ 'data' => self::prepare_tasks( $tasks['items'] ) ];
        }

        if ( $per_page == '-1' ) {
            $per_page = $store->count( [ 'where' => $where, 'extra' => $extra ] );
        }

        // A page size of 0 meant the ORM's default of 15.
        $per_page = $per_page ? $per_page : 15;
        $tasks    = $store->paginate( $where, $per_page, max( 1, $page ), '`created_at` DESC', $extra );

        return $this->collection_response( self::prepare_tasks( $tasks['items'] ), $tasks['total'], $per_page, $page );
    }

    public function show( WP_REST_Request $request ) {
        $project_id = intval( $request->get_param( 'project_id' ) );
        $task_id    = intval( $request->get_param( 'task_id' ) );

        // Bind the task to the gated project (IDOR guard).
        if ( ! ( new Task_Store() )->in_project( $task_id, $project_id ) ) {
            return new \WP_Error( 'pm_task', __( 'Task not found in this project.', 'wedevs-project-manager' ), [ 'status' => 404 ] );
        }

        // The index query filters private tasks and private lists, but a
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
        $task = ( new Task_Store() )->read( $task_id );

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

    /**
     * A task as the API returns it: its columns (through the
     * wedevs_pm_task_transform filter), then creator, updater, task_list and
     * assignees, and the includes asked for with ?with= at $scope.
     *
     * @param Task     $task  Task.
     * @param string   $scope Include path of the task, e.g. 'tasks.' inside a list.
     * @param int|null $order Order in the list it was read through; null reads its first link.
     *
     * @return array
     */
    public static function prepare_task( Task $task, $scope = '', $order = null ) {
        if ( null === $order ) {
            $order = Prefetch::get( 'task.order', $task->get_id(), function ( $ids ) {
                return ( new Boardable_Store() )->first_orders( $ids, 'task' );
            }, 0 );
        }

        // Read once: the accessor queries on every read.
        $list_id = self::list_id_of( $task->get_id() );

        $data = apply_filters(
            'wedevs_pm_task_transform',
            [
                'id'           => (int) $task->id,
                'title'        => html_entity_decode( $task->title, ENT_QUOTES, 'UTF-8' ),
                'description'  => [ 'html' => wedevs_pm_get_content( wedevs_pm_kses( $task->description ) ), 'content' => wedevs_pm_kses( $task->description ) ],
                'estimation'   => $task->estimation,
                'start_at'     => wedevs_pm_format_date( $task->start_at ),
                'due_date'     => wedevs_pm_format_date( $task->due_date ),
                'complexity'   => $task->complexity,
                'priority'     => $task->priority,
                'order'        => (int) $order,
                'payable'      => $task->payable,
                'recurrent'    => $task->recurrent,
                'parent_id'    => $task->parent_id,
                'status'       => $task->status,
                'project_id'   => $task->project_id,
                'category_id'  => $task->category_id,
                'created_at'   => wedevs_pm_format_date( $task->created_at ),
                'completed_at' => wedevs_pm_format_date( $task->completed_at ),
                'updated_at'   => wedevs_pm_format_date( $task->updated_at ),
                'task_list_id' => $list_id,
                'meta'         => self::task_meta( $task ),
                'type'         => self::task_type( $task->id ),
            ],
            $task
        );

        $includes = self::includes( 'wedevs_pm_task_transformer_default_includes', [ 'creator', 'updater', 'task_list', 'assignees' ], [ 'boards', 'comments', 'files', 'completer', 'activities' ], $scope );
        $request  = WP_Router::$request;

        foreach ( $includes as $include ) {
            switch ( $include ) {
                case 'creator':
                    $data['creator'] = User_Response::item( $task->created_by );
                    break;

                case 'updater':
                    $data['updater'] = User_Response::item( $task->updated_by );
                    break;

                case 'completer':
                    $data['completer'] = User_Response::item( $task->completed_by );
                    break;

                case 'task_list':
                    $list = $list_id ? Prefetch::get( 'list.row', $list_id, function ( $ids ) {
                        return ( new Task_List_Store() )->read_many( $ids );
                    } ) : null;

                    if ( $list ) {
                        $data['task_list'] = [ 'data' => Task_List_Controller::prepare_list( $list, $scope . 'task_list.' ) ];
                    }
                    break;

                case 'assignees':
                    $data['assignees'] = [ 'data' => self::assigned_users( $task ) ];
                    break;

                case 'boards':
                    $page   = $request ? ( $request->get_param( 'board_page' ) ?? 1 ) : 1;
                    $page   = is_scalar( $page ) ? max( 1, (int) $page ) : 1;
                    $boards = ( new Board_Store() )->of_task( $task->id, 10, $page );

                    $data['boards'] = [
                        'data' => array_map( function ( $board ) {
                            return [
                                'id'          => $board->get_id(),
                                'title'       => html_entity_decode( (string) $board->title, ENT_QUOTES, 'UTF-8' ),
                                'description' => $board->description,
                                'board_type'  => $board->type,
                                'created_at'  => wedevs_pm_format_date( $board->created_at ),
                                'creator'     => User_Response::item( $board->created_by ),
                                'updater'     => User_Response::item( $board->updated_by ),
                            ];
                        }, $boards['items'] ),
                        'meta' => [ 'pagination' => self::pagination( $boards['total'], count( $boards['items'] ), 10, $page ) ],
                    ];
                    break;

                case 'comments':
                    $page = $request ? ( $request->get_param( 'comment_page' ) ?? 1 ) : 1;

                    $data['comments'] = Comment_Controller::thread( 'task', $task->id, $scope . 'comments.', (int) wedevs_pm_config( 'app.comment_per_page' ), is_scalar( $page ) ? $page : 1 );
                    break;

                case 'files':
                    $page = $request ? ( $request->get_param( 'file_page' ) ?? 1 ) : 1;

                    $data['files'] = File_Controller::attached_page( 'task', $task->id, 10, $page );
                    break;

                case 'activities':
                    $page       = $request ? ( $request->get_param( 'activitie_page' ) ?? 1 ) : 1;
                    $activities = ( new Activity_Store() )->paginate( [ 'resource_type' => 'task', 'resource_id' => $task->id ], 10, is_scalar( $page ) ? $page : 1, 'created_at DESC' );

                    $data['activities'] = [ 'data' => Activity_Controller::prepare_activities( $activities['items'], $scope . 'activities.' ) ];
                    break;
            }
        }

        return $data;
    }

    /**
     * @param Task[] $tasks  Tasks.
     * @param string $scope  Include path of each task.
     * @param int[]  $orders Task id => order in the list they were read through.
     *
     * @return array
     */
    public static function prepare_tasks( array $tasks, $scope = '', array $orders = [] ) {
        // Each task's lists, meta, counts, assignees and type are read for the whole page at once.
        return Prefetch::run( function () use ( $tasks, $scope, $orders ) {
            self::want_tasks( $tasks, $orders );

            return array_map( function ( Task $task ) use ( $scope, $orders ) {
                return self::prepare_task( $task, $scope, isset( $orders[ $task->get_id() ] ) ? $orders[ $task->get_id() ] : null );
            }, $tasks );
        } );
    }

    /**
     * Queue tasks for the batched reads of prepare_task() (inside a Prefetch::run()),
     * and load their lists' ids, assignees and users now.
     *
     * @param Task[] $tasks  Tasks.
     * @param int[]  $orders Task id => order; the others read their first link's order.
     *
     * @return void
     */
    public static function want_tasks( array $tasks, array $orders = [] ) {
        $ids   = array_map( function ( Task $task ) {
            return $task->get_id();
        }, $tasks );
        $users = [];

        foreach ( [ 'task.list', 'task.meta', 'task.comments', 'task.files', 'task.boards', 'task.assignees', 'task.users', 'task.type' ] as $group ) {
            Prefetch::want( $group, $ids );
        }

        Prefetch::want( 'task.order', array_diff( $ids, array_keys( $orders ) ) );

        /**
         * Lets add-ons queue the page's task ids for their own Prefetch groups
         * read in wedevs_pm_task_transform.
         *
         * @param int[] $ids Task ids.
         */
        do_action( 'wedevs_pm_prefetch_tasks', $ids );

        $list_ids = array_filter( array_map( [ __CLASS__, 'list_id_of' ], $ids ) );

        Prefetch::want( 'list.row', $list_ids );
        Task_List_Controller::want_lists( $list_ids );

        foreach ( $tasks as $task ) {
            array_push( $users, $task->created_by, $task->updated_by, $task->completed_by );

            foreach ( self::assigned_rows( $task->get_id() ) as $row ) {
                $users[] = $row->ID;
            }
        }

        User_Response::prime( $users );
    }

    /**
     * { data: task } with the top-level keys of $extra first.
     *
     * @param Task  $task  Task.
     * @param array $extra Top-level keys.
     *
     * @return array
     */
    public static function task_response( Task $task, array $extra = [] ) {
        return array_merge( $extra, [ 'data' => self::prepare_task( $task ) ] );
    }

    /**
     * The task's meta: its pm_meta values and counts.
     *
     * @param Task $task Task.
     *
     * @return array
     */
    private static function task_meta( Task $task ) {
        $id        = $task->get_id();
        $assignees = Prefetch::get( 'task.assignees', $id, function ( $ids ) {
            return ( new Assignee_Store() )->user_ids_of( $ids );
        }, [] );

        return array_merge( Prefetch::get( 'task.meta', $id, function ( $ids ) {
            return ( new Meta_Store() )->meta_values_of( 'task', $ids );
        }, [] ), [
            'total_comment'     => (int) Prefetch::get( 'task.comments', $id, function ( $ids ) {
                return ( new Comment_Store() )->count_on( 'task', $ids );
            }, 0 ),
            'total_files'       => Prefetch::get( 'task.files', $id, function ( $ids ) {
                return ( new File_Store() )->count_by( 'fileable_id', $ids, [ 'fileable_type' => 'task' ] );
            }, 0 ),
            'total_board'       => Prefetch::get( 'task.boards', $id, function ( $ids ) {
                return ( new Board_Store() )->task_counts( $ids );
            }, 0 ),
            'total_assignee'    => count( $assignees ),
            'total_sub_task'    => 0,
            'can_complete_task' => wedevs_pm_user_can_complete_task( $task, false, $assignees ),
        ] );
    }

    /**
     * The task's type row, or null.
     *
     * @param int $task_id Task id.
     *
     * @return object|null
     */
    public static function task_type( $task_id ) {
        $result = Prefetch::get( 'task.type', absint( $task_id ), function ( $ids ) {
            return ( new Task_Store() )->types_of( $ids );
        } );

        if ( $result ) {
            $result     = clone $result;
            $result->id = (int) $result->type_id;

            unset( $result->type_id );
        }

        return $result;
    }

    /**
     * The task's assignees as users, each with its assignment dates and status.
     *
     * @param Task $task Task.
     *
     * @return array
     */
    private static function assigned_users( Task $task ) {
        $users = [];

        foreach ( self::assigned_rows( $task->get_id() ) as $row ) {
            $user = User_Response::prepare( $row->ID );

            if ( ! $user ) {
                continue;
            }

            $roles = $user['roles'];
            unset( $user['roles'] );

            if ( $row->assigned_at ) {
                $user['completed_at'] = wedevs_pm_format_date( $row->completed_at );
                $user['started_at']   = wedevs_pm_format_date( $row->started_at );
                $user['assigned_at']  = wedevs_pm_format_date( $row->assigned_at );
                $user['status']       = (int) $row->status;
            }

            $user['roles'] = $roles;
            $users[]       = $user;
        }

        return $users;
    }

    /**
     * The first list of a task (Task_Store::list_id()).
     *
     * @param int $task_id Task id.
     *
     * @return int|null
     */
    private static function list_id_of( $task_id ) {
        return Prefetch::get( 'task.list', $task_id, function ( $ids ) {
            return ( new Task_Store() )->list_ids( $ids );
        } );
    }

    /**
     * Assignee rows of a task joined to their users (Task_Store::assigned_users()).
     *
     * @param int $task_id Task id.
     *
     * @return object[]
     */
    private static function assigned_rows( $task_id ) {
        return Prefetch::get( 'task.users', $task_id, function ( $ids ) {
            return ( new Task_Store() )->assigned_users_of( $ids );
        }, [] );
    }

    public static function create_task( $data ) {
        $self = self::getInstance();
        $project_id = $data[ 'project_id' ];
        $board_id   = $data[ 'board_id' ];
        $assignees  = $data[ 'assignees' ];
        $is_private = $data[ 'privacy' ];
        $data['is_private']    = Privacy::flag( $is_private );

        if ( empty( $board_id ) ) {
            $inbox            = wedevs_pm_get_meta($project_id, $project_id, 'task_list', 'list-inbox');
            $board_id         = $inbox->meta_value;
            $data['board_id'] = $inbox->meta_value;
        }

        $project       = ( new Project_Store() )->read( $project_id );
        $board         = ( new Board_Store() )->read( $board_id );
        $task          = null;

        if ( $project ) {
            $data = apply_filters( 'wedevs_pm_before_create_task', $data, $board_id, $data );
            $task = ( new Task_Store() )->create_item( $data );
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

        $message = [
            'message' => __( 'A new task has been created successfully.', 'wedevs-project-manager' ),
            'activity' => $self->last_activity( 'task', $task->id ),
        ];

        $response = self::task_response( $task, $message );

        do_action( 'wedevs_pm_create_task_aftre_transformer', $response, $data );

        return $response;
    }

    public function store( WP_REST_Request $request ) {
        $data          = $this->extract_non_empty_values( $request );
        $project_id    = intval( $request->get_param( 'project_id' ) );
        $board_id      = intval( $request->get_param( 'board_id' ) );
        $assignees     = is_array($request->get_param('assignees')) ?
        array_map('intval', $request->get_param('assignees')) : [];

        $is_private    = $request->get_param( 'privacy' );
        $type_id       = intval( $request->get_param( 'type_id' ) );
        $data['is_private']    = Privacy::flag( $is_private );

        if ( empty( $board_id ) ) {
            $inbox            = wedevs_pm_get_meta($project_id, $project_id, 'task_list', 'list-inbox');
            $board_id         = $inbox->meta_value;
            $data['board_id'] = $inbox->meta_value;
        }

        $project       = ( new Project_Store() )->read( $project_id );
        // The board must belong to the gated project, like every other id in the request.
        $board         = ( new Board_Store() )->in_project( $board_id, $project_id );
        $task          = null;

        if ( $board_id && ( ! $board || Privacy::hides( (string) $board->type, $board ) ) ) {
            return new \WP_Error( 'pm_task', __( 'The list was not found in this project.', 'wedevs-project-manager' ), [ 'status' => 404 ] );
        }

        // A sub-task's parent is a task of this project that the user may see.
        if ( ! empty( $data['parent_id'] ) ) {
            $parent = ( new Task_Store() )->in_project( $data['parent_id'], $project_id );

            if ( ! $parent || Privacy::hides( 'task', $parent ) ) {
                return new \WP_Error( 'pm_task', __( 'Task not found in this project.', 'wedevs-project-manager' ), [ 'status' => 404 ] );
            }
        }

        if ( $project ) {
            $data = apply_filters( 'wedevs_pm_before_create_task', $data, $board_id, $request->get_params() );
            $task = ( new Task_Store() )->create_item( $data );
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

        $message = [
            'message' => __( 'A new task has been created successfully.', 'wedevs-project-manager' ),
            'activity' => $this->last_activity( 'task', $task->id ),
        ];

        $response = self::task_response( $task, $message );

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
        $assignees = self::assignable( $task->project_id, $assignees );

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

    /**
     * The users among $user_ids that a task of the project can be assigned
     * to: its members, and the current user, who passed the route's check.
     *
     * @param int   $project_id Project id.
     * @param mixed $user_ids   User ids from the request.
     *
     * @return int[]
     */
    private static function assignable( $project_id, $user_ids ) {
        $allowed   = ( new Project_Store() )->user_ids( $project_id );
        $allowed[] = get_current_user_id();

        return array_values( array_intersect( array_map( 'intval', array_filter( (array) $user_ids, 'is_scalar' ) ), $allowed ) );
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
        if ( ! ( new Task_Store() )->in_project( $task_id, $project_id ) ) {
            return new \WP_Error( 'pm_task', __( 'Task not found in this project.', 'wedevs-project-manager' ), [ 'status' => 404 ] );
        }

        return $this->task_update( $request->get_params() );
    }


    public static function task_update( $params ) {
        $task_id    = intval( $params['task_id'] );

        $store     = new Task_Store();
        $task      = $store->read( $task_id );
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

        // Sub-task links are not changed here.
        unset( $params['parent_id'] );
        $is_private           = isset( $params['privacy'] ) ? $params['privacy'] : $task->is_private;
        $type_id              = empty( $params['type_id'] ) ? false : intval( $params['type_id'] );
        $deleted_users        = array_map( function ( $row ) {
            return $row->to_array();
        }, $assignee->query( [ 'where' => [ 'task_id' => $task->id ], 'extra' => self::not_in( 'assigned_to', $assignees ) ] ) );
        $deleted_users        = apply_filters( 'wedevs_pm_task_deleted_users', $deleted_users, $task );
        $deleted_users        = wp_list_pluck( $deleted_users, 'id' );

        $params['is_private'] = Privacy::flag( $is_private );

        if ( $deleted_users ) {
            $assignee->delete_each( [ 'id' => $deleted_users ] );
        }

        self::getInstance()->attach_assignees( $task, $assignees );

        if ( isset( $params['type_id'] ) ) {
            self::getInstance()->update_type( $task->id, $type_id, $project_id, $task->task_list );
        }

        do_action( 'wedevs_cpm_task_update', $list_id, $task_id, $params );

        $params = apply_filters( 'wedevs_pm_before_update_task', $params, $list_id, $task_id, $task );
        $task   = $store->update_item( $task, $params );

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
        $store        = new Task_Store();
        $task         = $store->in_project( $task_id, $project_id );

        // Bind the task to the gated project (IDOR guard).
        if ( ! $task ) {
            return new \WP_Error( 'pm_task', __( 'Task not found in this project.', 'wedevs-project-manager' ), [ 'status' => 404 ] );
        }

        $status    = $request->get_param( 'status' );
        $old_value = $task->status;
        $changes   = [
            'status'       => $status,
            // Carbon::now() as before: PHP's clock, which WordPress keeps in UTC.
            'completed_by' => $status ? get_current_user_id() : null,
            'completed_at' => $status ? current_time( 'mysql', true ) : null,
        ];

        // Hooked before the save with the new values set, as the model was.
        do_action( 'wedevs_pm_before_change_task_status', new Task( array_merge( $task->to_array(), Task_Store::normalize( $changes ) ) ) );

        $task = $store->update_item( $task, $changes );

        $this->update_task_status( $task );
        $this->task_activity_comment($task, $status);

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
        // the request (a static flag); keep that for the models still on it.
        ORM_Model::unsetEventDispatcher();
    }

    public static function delete_task( $data ) {
        $self = self::getInstance();
        $project_id = $data['project_id'];
        $task_id    = $data['task_id'];

        return $self->remove_task( $task_id, $project_id, $data, true );
    }

    public function destroy( WP_REST_Request $request ) {
        // Grab user inputs
        $project_id = intval( $request->get_param( 'project_id' ) );
        $task_id    = $request->get_param( 'task_id' );

        return $this->remove_task( $task_id, $project_id, $request->get_params(), false );
    }

    /**
     * Delete a task, its links, files, comments, assignees, meta and sub-tasks.
     *
     * @param int   $task_id    Task id.
     * @param int   $project_id Project id the task must be in.
     * @param array $params     Passed to wedevs_pm_before_delete_task.
     * @param bool  $nested     True gives { message, ..., task: {...} } with the
     *                          task under data too, as delete_task() returned.
     *
     * @return array|\WP_Error
     */
    private function remove_task( $task_id, $project_id, $params, $nested ) {
        $store = new Task_Store();
        $task  = $store->in_project( $task_id, $project_id );

        if ( ! $task ) {
            return new \WP_Error( 'pm_task', __( 'Task not found in this project.', 'wedevs-project-manager' ), [ 'status' => 404 ] );
        }

        $resource = self::task_response( $task );
        $list_id  = $resource['data']['task_list_id'];

        do_action( "wedevs_pm_before_delete_task", $task, $params );
        do_action( 'wedevs_cpm_delete_task_prev', $task_id, $project_id, $project_id, $task );

        // Delete relations assoicated with the task
        ( new Boardable_Store() )->delete_where( [ 'boardable_id' => $task->id, 'boardable_type' => 'task' ] );
        ( new File_Store() )->delete_where( [ 'fileable_type' => 'task', 'fileable_id' => $task->id ] );
        ( new Comment_Store() )->delete_on( 'task', $task->id );

        //remove task type
        Task_Type_Store::unlink_tasks( $task->id );

        ( new Assignee_Store() )->delete_where( [ 'task_id' => $task->id ] );
        ( new Meta_Store() )->delete_where( [ 'entity_id' => $task->id, 'entity_type' => 'task' ] );

        $store->delete_where( [ 'parent_id' => $task->id ] );
        // Delete the task
        $store->delete( $task->id );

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

        return $nested ? array_merge( $message, $resource ) : array_merge( $resource, $message );
    }

    public function attach_to_board( WP_REST_Request $request ) {
        $project_id = intval( $request->get_param( 'project_id' ) );
        $task_id  = $request->get_param( 'task_id' );
        $board_id = $request->get_param( 'board_id' );

        // Bind task + board to the gated project (IDOR guard).
        $task  = ( new Task_Store() )->in_project( $task_id, $project_id );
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

        return self::task_response( $task );
    }

    public function detach_from_board( WP_REST_Request $request ) {
        $project_id = intval( $request->get_param( 'project_id' ) );
        $task_id  = $request->get_param( 'task_id' );
        $board_id = $request->get_param( 'board_id' );

        // Bind task + board to the gated project (IDOR guard).
        $task  = ( new Task_Store() )->in_project( $task_id, $project_id );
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

        $project    = ( new Project_Store() )->read( $project_id );
        $task       = ( new Task_Store() )->in_project( $task_id, $project_id );

        if ( ! $task ) {
            return new \WP_Error( 'pm_task', __( 'Task not found in this project.', 'wedevs-project-manager' ), [ 'status' => 404 ] );
        }

        if ( $project && is_array( $user_ids ) ) {
            foreach ( self::assignable( $project->id, $user_ids ) as $user_id ) {
                // Find or create, matching assign_users(): a plain create wrote a
                // second row every time the same user was attached again, so the
                // assignment count drifted above the number of real assignees.
                ( new Assignee_Store() )->assign( $task->id, $user_id, $project->id );
            }
        }

        return self::task_response( $task );
    }

    public function detach_users( WP_REST_Request $request ) {
        $project_id = intval( $request->get_param( 'project_id' ) );
        $task_id    = $request->get_param( 'task_id' );
        $user_ids   = $request->get_param( 'users' );
        $task       = ( new Task_Store() )->in_project( $task_id, $project_id );

        if ( ! $task ) {
            return new \WP_Error( 'pm_task', __( 'Task not found in this project.', 'wedevs-project-manager' ), [ 'status' => 404 ] );
        }

        if ( is_array( $user_ids ) ) {
            ( new Assignee_Store() )->delete_where( [ 'task_id' => $task->id, 'assigned_to' => array_filter( $user_ids, 'is_scalar' ) ] );
        }

        return self::task_response( $task );
    }

    public function reorder( WP_REST_Request $request ) {
        $board_id = $request->get_param( 'board_id' );
        $board_type = $request->get_param( 'board_type' );
        $task_orders = $request->get_param( 'task_orders' );

        // Only the boards of the gated project.
        if ( ! ( new Board_Store() )->in_project( is_scalar( $board_id ) ? absint( $board_id ) : 0, $this->url_param( $request, 'project_id' ) ) ) {
            return new \WP_Error( 'pm_task', __( 'The list was not found in this project.', 'wedevs-project-manager' ), [ 'status' => 404 ] );
        }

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
        $store      = new Task_Store();

        // Bind the task to the gated project (IDOR guard).
        $task = $store->in_project( $task_id, $project_id );

        if ( ! $task ) {
            return new \WP_Error( 'pm_task', __( 'Task not found in this project.', 'wedevs-project-manager' ), [ 'status' => 404 ] );
        }

        $store->update_item( $task, [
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
        $store      = new Task_Store();

        // Access_Project proves the caller belongs to $project_id. Bind every id
        // supplied in the body to that same project so a member of one project
        // cannot reorder or relocate another project's tasks (WPScan #42604).
        $list = $list_id ? ( new Board_Store() )->in_project( $list_id, $project_id ) : null;

        if ( $list_id && ( ! $list || Privacy::hides( (string) $list->type, $list ) ) ) {
            wp_send_json_error( [ 'message' => __( 'The list does not belong to this project.', 'wedevs-project-manager' ) ], 403 );
        }

        if ( $task_id && ! $store->in_project( $task_id, $project_id ) ) {
            wp_send_json_error( [ 'message' => __( 'The task does not belong to this project.', 'wedevs-project-manager' ) ], 403 );
        }

        if ( ! empty( $orders ) && is_array( $orders ) ) {
            $order_ids = array_values( array_unique( array_filter( array_map( function ( $order ) {
                return empty( $order['id'] ) ? 0 : intval( $order['id'] );
            }, $orders ) ) ) );

            if ( ! empty( $order_ids ) ) {
                $valid = $store->count( [ 'where' => [ 'id' => $order_ids, 'project_id' => $project_id ] ] );

                if ( intval( $valid ) !== count( $order_ids ) ) {
                    wp_send_json_error( [ 'message' => __( 'One or more tasks do not belong to this project.', 'wedevs-project-manager' ) ], 403 );
                }
            }
        }

        if ( isset( $receive ) && $receive == 1 ) {
            // Moving a task to another list changes the task: its editor or a project manager only, as the kanban move.
            if ( ! current_user_can( 'pm_edit_task', $task_id, $project_id ) ) {
                wp_send_json_error( [ 'message' => __( 'You have no permission.', 'wedevs-project-manager' ) ], 403 );
            }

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

    /**
     * The project's current lists that hold a task matching the filter, and
     * the matching tasks of those lists.
     *
     * @param WP_REST_Request $request  Filter params (status, dueDate, users, lists, title, priority, labels, types, milestone).
     * @param int             $per_page Lists per page, 0 for all.
     * @param int             $page     1-based page.
     *
     * @return array { items: Task_List[], total: int, task_ids: int[] }
     */
    function filter_query( $request, $per_page = 0, $page = 1 ) {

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

        $tb_tasks      = esc_sql( wedevs_pm_tb_prefix() . 'pm_tasks' );
        $tb_lists      = esc_sql( wedevs_pm_tb_prefix() . 'pm_boards' );
        $tb_boardables = esc_sql( wedevs_pm_tb_prefix() . 'pm_boardables' );
        $tb_assignees  = esc_sql( wedevs_pm_tb_prefix() . 'pm_assignees' );

        // Conditions on the tasks (t): they pick the tasks inside a list and
        // which lists come back at all.
        $task_sql = $wpdb->prepare( ' AND t.project_id = %d', $project_id );

        if ( ! empty( $title ) ) {
            $task_sql .= $wpdb->prepare( ' AND t.title LIKE %s', '%' . $wpdb->esc_like( $title ) . '%' );
        }

        if ( ! empty(  $status ) ) {
            $task_sql .= $wpdb->prepare( ' AND t.status = %d', $status == 'complete' ? 1 : 0 );
        }

        if ( ! empty(  $due_date ) ) {
            $today = gmdate( 'Y-m-d', strtotime( current_time('mysql') ) );

            if( $due_date == 'overdue' ) {
                $task_sql .= $wpdb->prepare( ' AND t.due_date < %s', $today );
            } else if ( $due_date == 'today' ) {
                // Whole day: stored due dates can carry a time, so '= today' missed them.
                $task_sql .= $wpdb->prepare( ' AND t.due_date >= %s AND t.due_date < %s', $today, gmdate( 'Y-m-d', strtotime( $today . ' +1 day' ) ) );
            } else if ( $due_date == 'week' ) {
                $last      = gmdate('Y-m-d', strtotime( current_time('mysql') . '-1 week' ) );
                $task_sql .= $wpdb->prepare( ' AND t.due_date >= %s AND t.due_date < %s', $last, gmdate( 'Y-m-d', strtotime( $today . ' +1 day' ) ) );
            }
        }

        if ( $priority !== null ) {
            $task_sql .= $wpdb->prepare( ' AND t.priority = %d', $priority );
        }

        if ( ! empty( $labels ) ) {
            // Labels are a Pro concept: the pivot table only exists when the
            // Label module shipped, so check before joining rather than
            // erroring on a free install that somehow sends the param.
            $tb_label_task = wedevs_pm_tb_prefix() . 'pm_task_label_task';
            $exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $tb_label_task ) );

            if ( $exists === $tb_label_task ) {
                $task_sql .= ' AND t.id IN ( SELECT task_id FROM ' . esc_sql( $tb_label_task ) . ' WHERE label_id IN (' . implode( ',', $labels ) . ') )';
            }
        }

        if ( ! empty( $types ) ) {
            $task_sql .= ' AND t.id IN ( SELECT task_id FROM ' . esc_sql( wedevs_pm_tb_prefix() . 'pm_task_type_task' ) . ' WHERE type_id IN (' . implode( ',', $types ) . ') )';
        }

        if ( ! empty( $milestone ) ) {
            $task_sql .= $wpdb->prepare( " AND t.id IN ( SELECT boardable_id FROM {$tb_boardables} WHERE boardable_type = 'task' AND board_type = 'milestone' AND board_id = %d )", $milestone ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table escaped.
        }

        if ( ! empty( $assignees ) && ! empty( $assignees[0] ) ) {
            $task_sql .= " AND EXISTS ( SELECT 1 FROM {$tb_assignees} WHERE t.id = {$tb_assignees}.task_id AND {$tb_assignees}.assigned_to IN (" . implode( ',', $assignees ) . ') )';
        }

        // Private tasks stay out (they were filtered by pm-pro).
        $task_sql .= Privacy::where_visible( 'task', 't.id' );

        $tasks_in = " FROM {$tb_tasks} t INNER JOIN {$tb_boardables} l ON t.id = l.boardable_id WHERE l.boardable_type = 'task' AND l.board_type = 'task_list'{$task_sql}";
        $list_sql = $wpdb->prepare( ' AND b.status = 1 AND b.project_id = %d', $project_id ) . " AND EXISTS ( SELECT 1{$tasks_in} AND b.id = l.board_id )";

        if( !empty( $lists ) && !empty( $lists[0] ) ) {
            $list_sql .= ' AND b.id IN (' . implode( ',', $lists ) . ')';
        }

        // Private lists stay out unless the user made them (they were filtered by pm-pro).
        $list_sql .= Privacy::where_visible( 'task_list', 'b.id', $wpdb->prepare( 'b.created_by = %d', get_current_user_id() ) );

        $from  = " FROM {$tb_lists} b WHERE b.type = 'task_list'{$list_sql}";
        $total = (int) $wpdb->get_var( 'SELECT COUNT(*)' . $from ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- tables escaped, values prepared or ints.
        $limit = $per_page > 0 ? $wpdb->prepare( ' LIMIT %d OFFSET %d', $per_page, ( max( 1, (int) $page ) - 1 ) * $per_page ) : '';
        $rows  = $total ? $wpdb->get_results( 'SELECT b.*' . $from . ' ORDER BY b.`order` DESC' . $limit ) : []; // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- as above.
        $items = array_map( function ( $row ) {
            return new Task_List( $row );
        }, (array) $rows );

        $task_ids = [];

        if ( $items ) {
            $list_ids = array_map( function ( Task_List $list ) {
                return $list->get_id();
            }, $items );
            $task_ids = array_map( 'intval', (array) $wpdb->get_col( 'SELECT t.id' . $tasks_in . ' AND l.board_id IN (' . implode( ',', $list_ids ) . ')' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- as above.
        }

        return [ 'items' => $items, 'total' => $total, 'task_ids' => $task_ids ];
    }

    public function filter( WP_REST_Request $request ) {
        $per_page     = wedevs_pm_get_setting( 'list_per_page' );
        $per_page     = empty( $per_page ) ? 20 : $per_page;

        $page         = intval($request->get_param('page'));
        $project_id   = intval($request->get_param('project_id'));

        $result     = $this->filter_query( $request, (int) $per_page, max( 1, $page ) );
        $collection = $result['items'];
        $task_ids   = $result['task_ids'];
        $list_ids   = array_map( function ( Task_List $list ) {
            return $list->get_id();
        }, $collection );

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

        $lists = $this->collection_response( array_map( function ( Task_List $list ) use ( $lists_tasks_count ) {
            return Task_List_Controller::prepare_list_row( $list, null, empty( $lists_tasks_count[ $list->get_id() ] ) ? [] : $lists_tasks_count[ $list->get_id() ] );
        }, $collection ), $result['total'], $per_page, $page );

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

        // Bind the task to the gated project (IDOR guard); a private task reads as missing, as in show().
        if ( ! ( new Task_Store() )->in_project( $task_id, $project_id ) || ! self::can_view_task( $task_id, $project_id ) ) {
            return new \WP_Error( 'pm_task', __( 'Task not found in this project.', 'wedevs-project-manager' ), [ 'status' => 404 ] );
        }


        $per_page   = 10;
        $activities = ( new Activity_Store() )->paginate( [ 'resource_id' => $task_id, 'resource_type' => 'task' ], $per_page, $current_page, 'created_at DESC' );

        return $this->collection_response( Activity_Controller::prepare_activities( $activities['items'] ), $activities['total'], $per_page, $current_page );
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

        $task_collection = ( new Task_Store() )->with_comment_count( (array) $task_ids );
        $ids             = array_map( function ( Task $task ) {
            return $task->get_id();
        }, $task_collection );
        $assignee_rows   = self::assignees_of( $ids );

        // Lists, types and add-on data of the tasks are read for all of them at once.
        $tasks = [ 'data' => Prefetch::run( function () use ( $task_collection, $ids, $assignee_rows, $args ) {
            $users = [];

            Prefetch::want( 'task.list', $ids );
            Prefetch::want( 'task.type', $ids );
            do_action( 'wedevs_pm_prefetch_tasks', $ids );

            foreach ( $task_collection as $task ) {
                $users[] = (int) $task->created_by;

                foreach ( $assignee_rows[ $task->get_id() ] ?? [] as $assign ) {
                    $users[] = (int) $assign->assigned_to;
                }
            }

            cache_users( array_values( array_unique( array_filter( $users ) ) ) );

            return array_map( function ( Task $task ) use ( $assignee_rows, $args ) {
                return self::prepare_list_task( $task, $assignee_rows[ $task->get_id() ] ?? [], $args['list_task_transormer_filter'] );
            }, $task_collection );
        } ) ];

        $tasks = apply_filters( 'wedevs_pm_after_transformer_list_tasks', $tasks, $task_ids );

        return $tasks;
    }

    /**
     * A task in the short shape of the list screens, through the
     * wedevs_pm_list_task_transormer filter unless $filter is false.
     *
     * @param Task  $task      Task, with total_comment.
     * @param array $assignees Its Assignee rows.
     * @param bool  $filter    Run the filter.
     *
     * @return array
     */
    public static function prepare_list_task( Task $task, array $assignees, $filter = true ) {
        $rows = [];

        foreach ( $assignees as $assign ) {
            $row = (object) array_intersect_key(
                $assign->to_array(),
                array_flip( [ 'assigned_to', 'assigned_at', 'completed_at', 'started_at', 'status' ] )
            );

            $rows[ wp_json_encode( $row ) ] = $row;
        }

        $rows    = array_values( $rows );
        $user_id = get_current_user_id();

        $data = [
            'id'           => (int) $task->id,
            'title'        => html_entity_decode( $task->title, ENT_QUOTES, 'UTF-8' ),
            'description'  => [ 'html' => wedevs_pm_get_content( $task->description ), 'content' => $task->description ],
            'estimation'   => $task->estimation,
            'start_at'     => wedevs_pm_format_date( $task->start_at ),
            'due_date'     => wedevs_pm_format_date( $task->due_date ),
            'complexity'   => $task->complexity,
            'priority'     => $task->priority,
            'payable'      => $task->payable,
            'recurrent'    => $task->recurrent,
            'parent_id'    => $task->parent_id,
            'status'       => $task->status,
            'project_id'   => $task->project_id,
            'category_id'  => $task->category_id,
            'created_at'   => wedevs_pm_format_date( $task->created_at ),
            'completed_at' => wedevs_pm_format_date( $task->completed_at ),
            'updated_at'   => wedevs_pm_format_date( $task->updated_at ),
            'task_list_id' => self::list_id_of( $task->get_id() ),
            'meta'         => [
                'can_complete_task' => wedevs_pm_has_manage_capability( $user_id )
                    || wedevs_pm_is_manager( $task->project_id, $user_id )
                    || $task->created_by == $user_id
                    || in_array( $user_id, wp_list_pluck( array_filter( $rows, function ( $row ) {
                        return ! empty( $row->assigned_to );
                    } ), 'assigned_to' ) ),
                'total_comment'     => (int) $task->total_comment,
                'total_sub_task'    => 0,
                'privacy'           => (int) $task->is_private,
            ],
            'assignees'    => [ 'data' => self::list_task_assignees( $rows ) ],
            'creator'      => self::list_task_creator( $task ),
            'type'         => self::task_type( $task->id ),
        ];

        return $filter ? apply_filters( 'wedevs_pm_list_task_transormer', $data, $task ) : $data;
    }

    /**
     * Short user rows of a list task's assignees, with assignment dates.
     *
     * @param object[] $rows Assignee rows (assigned_to, dates, status).
     *
     * @return array
     */
    private static function list_task_assignees( array $rows ) {
        $users = [];

        foreach ( $rows as $assign ) {
            if ( empty( $assign->assigned_to ) ) continue;
            $user = get_user_by( 'id', $assign->assigned_to );
            if ( empty( $user ) ) continue;

            $users[] = self::short_user( $user ) + [
                'completed_at' => empty( $assign->completed_at ) ? [] : wedevs_pm_format_date( $assign->completed_at ),
                'started_at'   => empty( $assign->started_at ) ? [] : wedevs_pm_format_date( $assign->started_at ),
                'assigned_at'  => empty( $assign->assigned_at ) ? [] : wedevs_pm_format_date( $assign->assigned_at ),
                'status'       => empty( $assign->status ) ? 0 : (int) $assign->status,
            ];
        }

        return $users;
    }

    /**
     * { data: short user } of a list task's creator; a task without one takes
     * its project's creator, or the current user.
     *
     * @param Task $task Task.
     *
     * @return array
     */
    private static function list_task_creator( Task $task ) {
        if ( empty( $task->created_by ) ) {
            $project = wedevs_pm_get_projects( [ 'id' => $task->project_id ] );

            $task->set_prop( 'created_by', empty( $project['data']['created_by'] ) ? get_current_user_id() : $project['data']['created_by'] );
        }

        $user = get_user_by( 'id', $task->created_by );

        return $user ? [ 'data' => self::short_user( $user ) ] : [];
    }

    /**
     * @param \WP_User $user User.
     *
     * @return array
     */
    private static function short_user( $user ) {
        return [
            'id'                => (int) $user->ID,
            'username'          => $user->user_login,
            'nicename'          => $user->user_nicename,
            'email'             => User_Response::visible_email( $user->ID, $user->user_email ),
            'profile_url'       => $user->user_url,
            'display_name'      => $user->display_name,
            'manage_capability' => (int) wedevs_pm_has_manage_capability($user->ID),
            'create_capability' => (int) wedevs_pm_has_project_create_capability($user->ID),
            'avatar_url'        => Avatar::get_url( $user->ID ),
        ];
    }

    public function duplicate( WP_REST_Request $request ) {
        $task_id    = $request->get_param( 'task_id' );

        $task           = $this->get_task( $task_id );
        $list_id        = $task['data']['task_list_id'];
        $task           = ( new Task_Store() )->read( $task_id );
        $task->set_prop( 'title', __( 'Copy ', 'wedevs-project-manager' ) . $task->title );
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

        $newTask = self::replicate_row( new Task_Store(), $task, $task_data );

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

        // The ORM copy switched model events off for the rest of the request; keep
        // that for the models still on it.
        ORM_Model::unsetEventDispatcher();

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
    public static function replicate_row( Base_Store $store, Base_Model $row, array $values ) {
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
