<?php

namespace WeDevs\PM\Milestone\Controllers;

use WP_REST_Request;
use WeDevs\PM\Common\Privacy;
use WeDevs\PM\Milestone\Models\Milestone;
use WeDevs\PM\Milestone\DataStore\Milestone_Store;
use WeDevs\PM\Common\Traits\Transformer_Manager;
use WeDevs\PM\Common\Traits\Request_Filter;
use WeDevs\PM\Common\Models\Meta;
use WeDevs\PM\Common\Models\Board;
use WeDevs\PM\Common\Models\Boardable;
use WeDevs\PM\Discussion_Board\Controllers\Discussion_Board_Controller;
use WeDevs\PM\Discussion_Board\DataStore\Discussion_Board_Store;
use WeDevs\PM\Task\Models\Task;
use WeDevs\PM\Task\Transformers\Task_Transformer;
use WeDevs\PM\Task_List\Models\Task_List;
use WeDevs\PM\Task_List\Transformers\Task_List_Transformer;
use WeDevs\PM\Core\Router\WP_Router;
use WeDevs\PM\REST\RestController;
use WeDevs\PM\User\Helper\User_Response;
use League\Fractal\Resource\Collection;
use League\Fractal\Pagination\IlluminatePaginatorAdapter;
use Illuminate\Pagination\Paginator;

class Milestone_Controller extends RestController {

    use Transformer_Manager, Request_Filter;

    /**
     * @var Milestone_Store
     */
    private $store;

    public function __construct() {
        parent::__construct();
        $this->store = new Milestone_Store();
    }

    /**
     * Register this controller's REST routes (pm/v2).
     *
     * @return void
     */
    public function register_routes() {
        $this->route( 'GET', 'projects/{project_id}/milestones', 'index', [ \WeDevs\PM\Core\Permissions\Access_Project::class ] );
        $this->route( 'POST', 'projects/{project_id}/milestones', 'store', [ \WeDevs\PM\Core\Permissions\Create_Milestone::class ], \WeDevs\PM\Milestone\Validators\Create_Milestone::class, \WeDevs\PM\Milestone\Sanitizers\Milestone_Sanitizer::class );
        $this->route( 'GET', 'projects/{project_id}/milestones/{milestone_id}', 'show', [ \WeDevs\PM\Core\Permissions\Access_Project::class ] );
        $this->route( 'POST', 'projects/{project_id}/milestones/{milestone_id}/update', 'update', [ \WeDevs\PM\Core\Permissions\Edit_Milestone::class ], \WeDevs\PM\Milestone\Validators\Create_Milestone::class, \WeDevs\PM\Milestone\Sanitizers\Milestone_Sanitizer::class );
        $this->route( 'POST', 'projects/{project_id}/milestones/{milestone_id}/delete', 'destroy', [ \WeDevs\PM\Core\Permissions\Edit_Milestone::class ] );
        $this->route( 'POST', 'projects/{project_id}/milestones/{milestone_id}/attach-tasks', 'attach_tasks', [ \WeDevs\PM\Core\Permissions\Edit_Milestone::class ] );
        $this->route( 'POST', 'projects/{project_id}/milestones/{milestone_id}/detach-task/{task_id}', 'detach_task', [ \WeDevs\PM\Core\Permissions\Edit_Milestone::class ] );
        $this->route( 'POST', 'projects/{project_id}/milestones/privacy/{milestone_id}', 'privacy', [ \WeDevs\PM\Core\Permissions\Edit_Milestone::class ] );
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

        $project_id = intval( $this->url_param( $request, 'project_id' ) );
        $per_page   = intval( $request->get_param( 'per_page' ) );
        $status     = sanitize_text_field( (string) $request->get_param( 'status' ) );
        $per_page   = $per_page ? $per_page : -1;

        $page       = intval( $request->get_param( 'page' ) );
        $page       = $page ? $page : 1;

        $where = [ 'project_id' => $project_id ];

        if ( ! empty( $status ) ) {
            $where['status'] = $status;
        }

        $extra = self::privacy_sql();

        if ( -1 === $per_page ) {
            $per_page = $this->store->count( [ 'where' => $where, 'extra' => $extra ] );
        }

        // An empty page size fell back to the ORM's default of 15.
        $per_page   = $per_page ? $per_page : 15;
        $milestones = $this->store->paginate( $where, $per_page, $page, '', $extra );

        return $this->collection_response( array_map( [ __CLASS__, 'prepare_milestone' ], $milestones['items'] ), $milestones['total'], $per_page, $page );
    }

    public function show( WP_REST_Request $request ) {
        $milestone = $this->store->in_project( $this->url_param( $request, 'milestone_id' ), $this->url_param( $request, 'project_id' ) );

        if ( ! $milestone || ! self::visible( $milestone ) ) {
            return [
                'message' => __( 'No elements found.', 'wedevs-project-manager' )
            ];
        }

        return $this->item_response( self::prepare_milestone( $milestone ) );
    }

    public static function create_milestone( $data ) {
        $self = self::getInstance();
        $is_private    = isset( $data['privacy'] ) ? $data['privacy'] : null;
        $data['is_private']    = $is_private == 'true' || $is_private === true ? 1 : 0;
        // Milestone achieve date
        $achieve_date = isset( $data['achieve_date'] ) ? $data['achieve_date'] : null;

        // Create a milestone
        $milestone    = $self->store->create_item( $data );

        if ( ! $milestone ) {
            return new \WP_Error( 'pm_milestone', __( 'The milestone could not be saved.', 'wedevs-project-manager' ), [ 'status' => 500 ] );
        }

        self::add_achieve_date( $milestone, $achieve_date );

        do_action( "wedevs_pm_new_milestone_before_response", $milestone, $data );

        $message = [
            'message' => __( 'A new milestone has been created successfully.', 'wedevs-project-manager' )
        ];
        $response = $self->item_response( self::prepare_milestone( $milestone ), $message );

        do_action( 'wedevs_cpm_milestone_new', $milestone->id, isset( $data['project_id'] ) ? $data['project_id'] : 0, $data );
        do_action( "wedevs_pm_after_new_milestone", $response, $data );

        return $response;
    }

    public function store( WP_REST_Request $request ) {
        // Grab non empty user input
        $data = $this->extract_non_empty_values( $request );
        $is_private    = sanitize_text_field( (string) $request->get_param( 'privacy' ) );
        $data['is_private']    = $is_private == 'true' || $is_private === true ? 1 : 0;
        $data['project_id']    = intval( $this->url_param( $request, 'project_id' ) );

        // Milestone achieve date
        $achieve_date = $request->get_param( 'achieve_date' );

        // Create a milestone
        $milestone    = $this->store->create_item( $data );

        if ( ! $milestone ) {
            return new \WP_Error( 'pm_milestone', __( 'The milestone could not be saved.', 'wedevs-project-manager' ), [ 'status' => 500 ] );
        }

        self::add_achieve_date( $milestone, $achieve_date );

        do_action( "wedevs_pm_new_milestone_before_response", $milestone, $request->get_params() );

        $message = [
            'message' => __( 'A new milestone has been created successfully.', 'wedevs-project-manager' )
        ];
        $response = $this->item_response( self::prepare_milestone( $milestone ), $message );

        do_action( 'wedevs_cpm_milestone_new', $milestone->id, $request->get_param( 'project_id' ), $request->get_params() );
        do_action( "wedevs_pm_after_new_milestone", $response, $request->get_params() );

        return $response;
    }

    /**
     * Store a new milestone's achieve_date meta (null when not given).
     *
     * @param Milestone $milestone    Milestone.
     * @param mixed     $achieve_date Date.
     *
     * @return void
     */
    private static function add_achieve_date( Milestone $milestone, $achieve_date ) {
        $time = $achieve_date && is_scalar( $achieve_date ) ? strtotime( (string) $achieve_date ) : false;

        // phpcs:disable WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Custom Eloquent model table (pm_meta), not WordPress core meta tables.
        Meta::create([
            'entity_id'   => $milestone->id,
            'entity_type' => 'milestone',
            'meta_key'    => 'achieve_date',
            'meta_value'  => $achieve_date ? gmdate( 'Y-m-d H:i:s', (int) $time ) : null,
            'project_id'  => $milestone->project_id,
        ]);
        // phpcs:enable WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value
    }

    public function update( WP_REST_Request $request ) {
        // Grab non empty user data
        $data         = $this->extract_non_empty_values( $request );
        $achieve_date = $request->get_param( 'achieve_date' );

        $is_private    = $request->get_param( 'privacy' );
        $data['is_private']    = $is_private == 'true' || $is_private === true ? 1 : 0;

        // Who made a milestone is not editable.
        unset( $data['created_by'], $data['updated_by'] );

        // Set project id from url parameter
        $project_id   = intval( $this->url_param( $request, 'project_id' ) );

        // Set milestone id from url parameter
        $milestone_id = $this->url_param( $request, 'milestone_id' );

        // Find milestone associated with project id and milestone id
        $milestone    = $this->store->in_project( $milestone_id, $project_id );

        if ( ! $milestone ) {
            return new \WP_Error( 'pm_milestone', __( 'Milestone not found in this project.', 'wedevs-project-manager' ), [ 'status' => 404 ] );
        }

        $milestone = $this->store->update_item( $milestone, $data );

        if ( $achieve_date && is_scalar( $achieve_date ) ) {
            // phpcs:disable WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Custom Eloquent model table (pm_meta), not WordPress core meta tables.
            $meta = Meta::firstOrCreate([
                'entity_id'   => $milestone->id,
                'entity_type' => 'milestone',
                'meta_key'    => 'achieve_date',
                'project_id'  => $milestone->project_id,
            ]);
            // phpcs:enable WordPress.DB.SlowDBQuery.slow_db_query_meta_key

            $meta->meta_value = gmdate( 'Y-m-d H:i:s', (int) strtotime( (string) $achieve_date ) );
            $meta->save();
        }

        do_action( 'wedevs_cpm_milestone_update', $milestone_id, $project_id, $request->get_params() );
        do_action( "wedevs_pm_update_milestone_before_response", $milestone, $request->get_params() );

        $message = [
            'message' => __( 'A milestone has been updated successfully.', 'wedevs-project-manager' )
        ];

        $response = $this->item_response( self::prepare_milestone( $milestone ), $message );
        do_action( "wedevs_pm_after_update_milestone", $response, $request->get_params() );

        return $response;
    }

    public function destroy( WP_REST_Request $request ) {
        $milestone_id = $this->url_param( $request, 'milestone_id' );
        $milestone    = $this->store->in_project( $milestone_id, $this->url_param( $request, 'project_id' ) );

        if ( ! $milestone ) {
            return new \WP_Error( 'pm_milestone', __( 'Milestone not found in this project.', 'wedevs-project-manager' ), [ 'status' => 404 ] );
        }

        $this->store->delete( $milestone->get_id() );

        $message = [
            'message' => __( 'A milestone has been deleted successfully.', 'wedevs-project-manager' )
        ];
        do_action( 'wedevs_cpm_milestone_delete', $milestone_id, false );

        return $message;
    }

    public function attach_tasks( WP_REST_Request $request ) {
        $project_id   = intval( $this->url_param( $request, 'project_id' ) );
        $task_ids     = $request->get_param( 'task_ids' );

        if ( empty( $task_ids ) || ! is_array( $task_ids ) ) {
            return [
                'message' => __( 'No tasks provided.', 'wedevs-project-manager' ),
            ];
        }

        $milestone = $this->store->in_project( $this->url_param( $request, 'milestone_id' ), $project_id );

        if ( ! $milestone ) {
            return [
                'message' => __( 'Milestone not found.', 'wedevs-project-manager' ),
            ];
        }

        foreach ( $task_ids as $task_id ) {
            $task_id = intval( $task_id );

            // Only tasks of the milestone's project.
            if ( ! $task_id || ! Task::where( 'id', $task_id )->where( 'project_id', $project_id )->exists() ) {
                continue;
            }

            Boardable::firstOrCreate( [
                'board_id'       => $milestone->id,
                'board_type'     => 'milestone',
                'boardable_id'   => $task_id,
                'boardable_type' => 'task',
            ] );
        }

        return $this->item_response( self::prepare_milestone( $this->store->read( $milestone->get_id() ) ), [
            'message' => __( 'Tasks linked to milestone.', 'wedevs-project-manager' ),
        ] );
    }

    public function detach_task( WP_REST_Request $request ) {
        $project_id   = intval( $this->url_param( $request, 'project_id' ) );
        $milestone_id = intval( $this->url_param( $request, 'milestone_id' ) );
        $task_id      = intval( $this->url_param( $request, 'task_id' ) );

        // Bind the milestone + task to the gated project (IDOR guard).
        if ( ! $this->store->in_project( $milestone_id, $project_id )
            || ! Task::where( 'id', $task_id )->where( 'project_id', $project_id )->exists() ) {
            return new \WP_Error( 'pm_milestone', __( 'Milestone or task not found in this project.', 'wedevs-project-manager' ), [ 'status' => 404 ] );
        }

        Boardable::where( 'board_id', $milestone_id )
            ->where( 'board_type', 'milestone' )
            ->where( 'boardable_id', $task_id )
            ->where( 'boardable_type', 'task' )
            ->delete();

        return [
            'message' => __( 'Task unlinked from milestone.', 'wedevs-project-manager' ),
        ];
    }

    public function privacy( WP_REST_Request $request ) {
        $project_id   = intval( $this->url_param( $request, 'project_id' ) );
        $milestone_id = intval( $this->url_param( $request, 'milestone_id' ) );
        // Stored in pm_meta and read back through unserialize(); anything but an
        // int here is a PHP object injection vector.
        $privacy      = (int) filter_var( $request->get_param( 'is_private' ), FILTER_VALIDATE_BOOLEAN );

        // Bind the milestone to the gated project (IDOR guard).
        $milestone = $this->store->in_project( $milestone_id, $project_id );

        if ( ! $milestone ) {
            return new \WP_Error( 'pm_milestone', __( 'Milestone not found in this project.', 'wedevs-project-manager' ), [ 'status' => 404 ] );
        }

        $this->store->update_item( $milestone, [
            'is_private' => $privacy
        ] );
        wedevs_pm_update_meta( $milestone_id, $project_id, 'milestone', 'privacy', $privacy );
        return [];
    }

    /**
     * Condition on pm_boards that drops the private milestones the current
     * user may not see (their own stay).
     *
     * @return string " AND ..." or ''.
     */
    public static function privacy_sql() {
        global $wpdb;

        $table = esc_sql( Milestone::table() );

        return Privacy::where_visible( 'milestone', "{$table}.id", $wpdb->prepare( "{$table}.created_by = %d", get_current_user_id() ) );
    }

    /**
     * Whether the current user may see a milestone.
     *
     * @param Milestone $milestone Milestone.
     *
     * @return bool
     */
    private static function visible( Milestone $milestone ) {
        return (int) $milestone->created_by === get_current_user_id()
            || ! in_array( $milestone->get_id(), Privacy::hidden_ids( 'milestone' ), true );
    }

    /**
     * A milestone as the screens read it, also nested in lists and discussions.
     *
     * @param Milestone $milestone Milestone.
     * @param string    $scope     Include path of the milestone ('' at the top).
     *
     * @return array
     */
    public static function prepare_milestone( Milestone $milestone, $scope = '' ) {
        $store      = new Milestone_Store();
        $id         = $milestone->get_id();
        $task_count = $store->task_count( $id );
        $achieve    = wedevs_pm_make_carbon_date( $store->achieve_date( $id ) );
        $progress   = $task_count['total'] ? (int) round( ( $task_count['completed'] / $task_count['total'] ) * 100 ) : 0;

        $data = [
            'id'           => $id,
            'title'        => html_entity_decode( (string) $milestone->title, ENT_QUOTES, 'UTF-8' ),
            'description'  => $milestone->description,
            'order'        => (int) $milestone->order,
            'achieve_date' => wedevs_pm_format_date( $achieve ),
            'achieved_at'  => wedevs_pm_format_date( $milestone->updated_at ),
            'status'       => $milestone->status_name(),
            'progress'     => $progress,
            'health'       => self::health( $milestone, $achieve, $progress ),
            'task_count'   => $task_count,
            'created_at'   => wedevs_pm_format_date( $milestone->created_at ),
            'meta'         => array_merge( $store->meta_values( 'milestone', $id ), [
                'total_task_list'        => count( $store->linked_ids( $id, 'task_list' ) ),
                'total_discussion_board' => count( $store->linked_ids( $id, 'discussion_board' ) ),
                'total_direct_tasks'     => count( $store->linked_ids( $id, 'task' ) ),
            ] ),
        ];

        $data     = apply_filters( 'wedevs_pm_milestone_transform', $data, $milestone, null );
        $includes = self::includes( 'wedevs_pm_milestone_transformer_default_includes', [ 'creator', 'updater' ], [ 'discussion_boards', 'task_lists', 'tasks' ], $scope );

        foreach ( $includes as $include ) {
            switch ( $include ) {
                case 'creator':
                case 'updater':
                    $data[ $include ] = User_Response::item( 'creator' === $include ? $milestone->created_by : $milestone->updated_by );
                    break;

                case 'discussion_boards':
                    $data['discussion_boards'] = self::discussion_boards( $milestone, $scope . 'discussion_boards.' );
                    break;

                case 'task_lists':
                    $data['task_lists'] = self::task_lists( $milestone, $scope . 'task_lists.' );
                    break;

                case 'tasks':
                    $data['tasks'] = self::tasks( $milestone );
                    break;
            }
        }

        return $data;
    }

    /**
     * on-track, at-risk, overdue, completed or no-date, from the due date and progress.
     *
     * @param Milestone          $milestone Milestone.
     * @param \Carbon\Carbon|null $achieve   Due date.
     * @param int                $progress  0-100.
     *
     * @return string
     */
    private static function health( Milestone $milestone, $achieve, $progress ) {
        if ( Milestone::COMPLETE == $milestone->status ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- stored as a numeric string.
            return 'completed';
        }

        if ( ! $achieve ) {
            return 'no-date';
        }

        if ( $achieve->isPast() ) {
            return 'overdue';
        }

        $days_remaining = \Carbon\Carbon::now()->diffInDays( $achieve, false );

        if ( $days_remaining <= 3 && $progress < 80 ) {
            return 'at-risk';
        }

        if ( $days_remaining <= 7 && $progress < 50 ) {
            return 'at-risk';
        }

        return 'on-track';
    }

    /**
     * The discussions include: 10 a page (?discussion_page=), newest first.
     *
     * @param Milestone $milestone Milestone.
     * @param string    $scope     Include path of the discussions.
     *
     * @return array
     */
    private static function discussion_boards( Milestone $milestone, $scope ) {
        $page  = WP_Router::$request ? WP_Router::$request->get_param( 'discussion_page' ) : 1;
        $page  = max( 1, is_scalar( $page ) ? (int) $page : 1 );
        $found = ( new Discussion_Board_Store() )->in_milestone( $milestone->get_id(), 10, $page, Discussion_Board_Controller::privacy_sql( 'd' ) );

        return [
            'data' => array_map( function ( $board ) use ( $scope ) {
                return Discussion_Board_Controller::prepare_discussion_board( $board, $scope );
            }, $found['items'] ),
            'meta' => [ 'pagination' => self::pagination( $found['total'], count( $found['items'] ), 10, $page ) ],
        ];
    }

    /**
     * The task lists include: 10 a page (?task_list_page=), newest first,
     * through the wedevs_pm_task_list_query filter (list privacy).
     *
     * @param Milestone $milestone Milestone.
     * @param string    $scope     Include path of the lists.
     *
     * @return array
     */
    private static function task_lists( Milestone $milestone, $scope ) {
        $page = WP_Router::$request ? WP_Router::$request->get_param( 'task_list_page' ) : 1;
        $page = max( 1, is_scalar( $page ) ? (int) $page : 1 );

        Paginator::currentPageResolver( function () use ( $page ) {
            return $page;
        } );

        $task_lists = self::linked( $milestone, Task_List::class, 'task_list' );
        $task_lists = apply_filters( 'wedevs_pm_task_list_query', $task_lists, $milestone->project_id, $milestone );
        $task_lists = $task_lists->orderBy( 'created_at', 'DESC' )->paginate( 10 );

        $resource = new Collection( $task_lists->getCollection(), new Task_List_Transformer );
        $resource->setPaginator( new IlluminatePaginatorAdapter( $task_lists ) );

        return self::fractal( $resource, $scope );
    }

    /**
     * Lists or tasks linked to a milestone, as the ORM relation they were
     * read through (the pivot row comes with each).
     *
     * @param Milestone $milestone Milestone.
     * @param string    $class     Task_List or Task model class.
     * @param string    $type      task_list or task.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsToMany
     */
    private static function linked( Milestone $milestone, $class, $type ) {
        return ( new Board() )->forceFill( [ 'id' => $milestone->get_id() ] )
            ->belongsToMany( $class, wedevs_pm_tb_prefix() . 'pm_boardables', 'board_id', 'boardable_id' )
            ->where( 'boardable_type', $type )
            ->where( 'board_type', 'milestone' );
    }

    /**
     * The tasks linked to a milestone, newest first, decorated by the
     * wedevs_pm_after_transformer_list_tasks filter (labels, Pro fields).
     *
     * @param Milestone $milestone Milestone.
     *
     * @return array
     */
    private static function tasks( Milestone $milestone ) {
        $tasks    = self::linked( $milestone, Task::class, 'task' )->orderBy( 'created_at', 'DESC' )->get();
        $task_ids = $tasks->pluck( 'id' )->toArray();

        if ( empty( $task_ids ) ) {
            return [ 'data' => [] ];
        }

        // Read with the top-level ?with=, as these rows always were.
        $serialized = wedevs_pm_get_response( new Collection( $tasks, new Task_Transformer ) );
        $serialized = apply_filters( 'wedevs_pm_after_transformer_list_tasks', $serialized, $task_ids );

        return [ 'data' => isset( $serialized['data'] ) ? array_values( $serialized['data'] ) : [] ];
    }
}
