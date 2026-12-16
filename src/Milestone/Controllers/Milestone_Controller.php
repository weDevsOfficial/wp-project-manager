<?php

namespace WeDevs\PM\Milestone\Controllers;

use WP_REST_Request;
use WeDevs\PM\Common\Privacy;
use WeDevs\PM\Common\Prefetch;
use WeDevs\PM\Milestone\Models\Milestone;
use WeDevs\PM\Milestone\DataStore\Milestone_Store;
use WeDevs\PM\Common\Traits\Request_Filter;
use WeDevs\PM\Common\DataStore\Meta_Store;
use WeDevs\PM\Common\DataStore\Boardable_Store;
use WeDevs\PM\Discussion_Board\Controllers\Discussion_Board_Controller;
use WeDevs\PM\Discussion_Board\DataStore\Discussion_Board_Store;
use WeDevs\PM\Task\Models\Task;
use WeDevs\PM\Task\DataStore\Task_Store;
use WeDevs\PM\Task\Controllers\Task_Controller;
use WeDevs\PM\Task_List\Models\Task_List;
use WeDevs\PM\Task_List\Controllers\Task_List_Controller;
use WeDevs\PM\Core\Router\WP_Router;
use WeDevs\PM\REST\RestController;
use WeDevs\PM\User\Helper\User_Response;

class Milestone_Controller extends RestController {

    use Request_Filter;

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

        return $this->collection_response( self::prepare_milestones( $milestones['items'] ), $milestones['total'], $per_page, $page );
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
        $data['is_private']    = Privacy::flag( $is_private );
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
        $data['is_private']    = Privacy::flag( $is_private );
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

        // phpcs:disable WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- pm_meta columns, not WordPress core meta tables.
        ( new Meta_Store() )->create_item( [
            'entity_id'   => $milestone->id,
            'entity_type' => 'milestone',
            'meta_key'    => 'achieve_date',
            'meta_value'  => $achieve_date ? gmdate( 'Y-m-d H:i:s', (int) $time ) : null,
            'project_id'  => $milestone->project_id,
        ] );
        // phpcs:enable WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value
    }

    public function update( WP_REST_Request $request ) {
        // Grab non empty user data
        $data         = $this->extract_non_empty_values( $request );
        $achieve_date = $request->get_param( 'achieve_date' );

        $is_private    = $request->get_param( 'privacy' );
        $data['is_private']    = Privacy::flag( $is_private );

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
            $metas = new Meta_Store();
            $meta  = $metas->find_or_create( [
                'entity_id'   => $milestone->id,
                'entity_type' => 'milestone',
                'meta_key'    => 'achieve_date', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- pm_meta column.
                'project_id'  => $milestone->project_id,
            ] );

            if ( $meta ) {
                $metas->update_item( $meta, [ 'meta_value' => gmdate( 'Y-m-d H:i:s', (int) strtotime( (string) $achieve_date ) ) ] ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- pm_meta column.
            }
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
            if ( ! $task_id || ! ( new Task_Store() )->in_project( $task_id, $project_id ) ) {
                continue;
            }

            ( new Boardable_Store() )->find_or_create( [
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
            || ! ( new Task_Store() )->in_project( $task_id, $project_id ) ) {
            return new \WP_Error( 'pm_milestone', __( 'Milestone or task not found in this project.', 'wedevs-project-manager' ), [ 'status' => 404 ] );
        }

        ( new Boardable_Store() )->delete_where( [
            'board_id'       => $milestone_id,
            'board_type'     => 'milestone',
            'boardable_id'   => $task_id,
            'boardable_type' => 'task',
        ] );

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
        $task_count = Prefetch::get( 'milestone.task_count', $id, function ( $ids ) use ( $store ) {
            return $store->task_counts( $ids );
        } );
        $achieve    = wedevs_pm_make_carbon_date( Prefetch::get( 'milestone.achieve', $id, function ( $ids ) use ( $store ) {
            return $store->achieve_dates( $ids );
        } ) );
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
            'meta'         => array_merge( Prefetch::get( 'milestone.meta', $id, function ( $ids ) use ( $store ) {
                return $store->meta_values_of( 'milestone', $ids );
            }, [] ), [
                // Private items the user may not see are not counted, as the includes leave them out.
                'total_task_list'        => count( array_diff( self::linked( $id, 'task_list' ), Privacy::hidden_ids( 'task_list' ) ) ),
                'total_discussion_board' => count( array_diff( self::linked( $id, 'discussion_board' ), Privacy::hidden_ids( 'discussion_board' ) ) ),
                'total_direct_tasks'     => count( array_diff( self::linked( $id, 'task' ), Privacy::hidden_ids( 'task' ) ) ),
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
     * Milestones as prepare_milestone() answers them, their counts, dates and
     * meta read for all of them at once.
     *
     * @param Milestone[] $milestones Milestones.
     * @param string      $scope      Include path of each milestone.
     *
     * @return array[]
     */
    public static function prepare_milestones( array $milestones, $scope = '' ) {
        return Prefetch::run( function () use ( $milestones, $scope ) {
            $users = [];

            foreach ( $milestones as $milestone ) {
                array_push( $users, $milestone->created_by, $milestone->updated_by );
            }

            self::want_milestones( array_map( function ( Milestone $milestone ) {
                return $milestone->get_id();
            }, $milestones ) );
            User_Response::prime( $users );

            return array_map( function ( Milestone $milestone ) use ( $scope ) {
                return self::prepare_milestone( $milestone, $scope );
            }, $milestones );
        } );
    }

    /**
     * Queue milestones for the batched reads of prepare_milestone() (inside a Prefetch::run()).
     *
     * @param int[] $milestone_ids Milestone ids.
     *
     * @return void
     */
    public static function want_milestones( array $milestone_ids ) {
        foreach ( [ 'milestone.task_count', 'milestone.achieve', 'milestone.meta', 'milestone.linked.task_list', 'milestone.linked.discussion_board', 'milestone.linked.task' ] as $group ) {
            Prefetch::want( $group, $milestone_ids );
        }
    }

    /**
     * Ids of a milestone's items of $type (Milestone_Store::linked_ids()).
     *
     * @param int    $milestone_id Milestone id.
     * @param string $type         task, task_list or discussion_board.
     *
     * @return int[]
     */
    private static function linked( $milestone_id, $type ) {
        return Prefetch::get( 'milestone.linked.' . $type, $milestone_id, function ( $ids ) use ( $type ) {
            return ( new Milestone_Store() )->linked_ids_of( $ids, $type );
        }, [] );
    }

    /**
     * on-track, at-risk, overdue, completed or no-date, from the due date and progress.
     *
     * @param Milestone          $milestone Milestone.
     * @param \DateTimeImmutable|null $achieve Due date.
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

        $now = new \DateTimeImmutable();

        if ( $achieve < $now ) {
            return 'overdue';
        }

        $days_remaining = (int) $now->diff( $achieve->setTimezone( $now->getTimezone() ) )->format( '%r%a' );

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
            'data' => Discussion_Board_Controller::prepare_discussion_boards( $found['items'], $scope ),
            'meta' => [ 'pagination' => self::pagination( $found['total'], count( $found['items'] ), 10, $page ) ],
        ];
    }

    /**
     * The task lists include: 10 a page (?task_list_page=), newest first,
     * without the private lists the user may not see.
     *
     * @param Milestone $milestone Milestone.
     * @param string    $scope     Include path of the lists.
     *
     * @return array
     */
    private static function task_lists( Milestone $milestone, $scope ) {
        global $wpdb;

        $page       = WP_Router::$request ? WP_Router::$request->get_param( 'task_list_page' ) : 1;
        $page       = max( 1, is_scalar( $page ) ? (int) $page : 1 );
        $boards     = esc_sql( Task_List::table() );
        $boardables = esc_sql( wedevs_pm_tb_prefix() . 'pm_boardables' );
        $hidden     = Privacy::hidden_ids( 'task_list' );
        $from       = $wpdb->prepare( " FROM {$boards} b INNER JOIN {$boardables} l ON b.id = l.boardable_id WHERE l.board_id = %d AND l.boardable_type = 'task_list' AND l.board_type = 'milestone' AND b.type = 'task_list'", $milestone->get_id() ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- tables escaped.
            . ( $hidden ? ' AND b.id NOT IN (' . implode( ',', array_map( 'absint', $hidden ) ) . ')' : '' );
        $total      = (int) $wpdb->get_var( 'SELECT COUNT(*)' . $from ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared above.
        $rows       = $total ? $wpdb->get_results( 'SELECT b.*' . $from . $wpdb->prepare( ' ORDER BY b.created_at DESC LIMIT %d OFFSET %d', 10, ( $page - 1 ) * 10 ) ) : []; // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared above.
        $items      = Task_List_Controller::prepare_lists( array_map( function ( $row ) {
            return new Task_List( $row );
        }, (array) $rows ), $scope );

        return [
            'data' => $items,
            'meta' => [ 'pagination' => self::pagination( $total, count( $items ), 10, $page ) ],
        ];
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
        // Private tasks the user may not see stay out, as in the task lists.
        $tasks    = ( new Task_Store() )->on_board( $milestone->get_id(), 'milestone', [ 'orderby' => 't.created_at DESC', 'extra' => Task_Store::visible_sql() ] );
        $task_ids = array_map( function ( Task $task ) {
            return $task->get_id();
        }, $tasks['items'] );

        if ( empty( $task_ids ) ) {
            return [ 'data' => [] ];
        }

        // Read with the top-level ?with=, as these rows always were.
        // The milestone relation carried no link order, so every task read order 0.
        $serialized = [ 'data' => Task_Controller::prepare_tasks( $tasks['items'], '', array_fill_keys( $task_ids, 0 ) ) ];
        $serialized = apply_filters( 'wedevs_pm_after_transformer_list_tasks', $serialized, $task_ids );

        return [ 'data' => isset( $serialized['data'] ) ? array_values( $serialized['data'] ) : [] ];
    }
}
