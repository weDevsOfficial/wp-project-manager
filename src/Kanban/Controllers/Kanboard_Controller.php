<?php
namespace WeDevs\PM\Kanban\Controllers;

use Reflection;
use WP_REST_Request;
use WeDevs\PM\Common\DataStore\Boardable_Store;
use WeDevs\PM\Common\DataStore\Assignee_Store;
use WeDevs\PM\Common\DataStore\Meta_Store;
use WeDevs\PM\Common\Traits\Request_Filter;
use WeDevs\PM\Task\Models\Task;
use WeDevs\PM\Kanban\Models\Kanboard;
use WeDevs\PM\Kanban\DataStore\Kanboard_Store;
use WeDevs\PM\Task\DataStore\Task_Store;
use WeDevs\PM\Common\Privacy;
use WeDevs\PM\Task\Controllers\Task_Controller;
use WeDevs\PM\Task\Helper\Task as Task_Helper;
use WeDevs\PM\REST\RestController;


class Kanboard_Controller extends RestController {

    use Request_Filter;

    /**
     * Register this controller's REST routes (pm/v2).
     *
     * @return void
     */
    public function register_routes() {
        $this->route( 'GET', 'projects/{project_id}/kanboard', 'index', [ \WeDevs\PM\Core\Permissions\Access_Project::class ] );
        $this->route( 'POST', 'projects/{project_id}/kanboard', 'store', [ \WeDevs\PM\Core\Permissions\Project_Manage_Capability::class ] );
        $this->route( 'POST', 'projects/{project_id}/kanboard/{board_id}/task/{task_id}', 'store_searchable_task', [ \WeDevs\PM\Core\Permissions\Access_Project::class, \WeDevs\PM\Kanban\Permissions\Kanboard_Permission::class ] );
        $this->route( 'GET', 'projects/{project_id}/kanboard/{board_id}', 'show', [ \WeDevs\PM\Core\Permissions\Access_Project::class ] );
        $this->route( 'POST', 'projects/{project_id}/kanboard/{board_id}/update', 'update', [ \WeDevs\PM\Core\Permissions\Project_Manage_Capability::class ] );
        $this->route( 'POST', 'projects/{project_id}/kanboard/board-order', 'board_order', [ \WeDevs\PM\Core\Permissions\Project_Manage_Capability::class ] );
        $this->route( 'POST', 'projects/{project_id}/kanboard/task-order', 'task_order', [ \WeDevs\PM\Core\Permissions\Access_Project::class ] );
        $this->route( 'POST', 'projects/{project_id}/kanboard/{board_id}/delete', 'destroy', [ \WeDevs\PM\Core\Permissions\Project_Manage_Capability::class ] );
        $this->route( 'POST', 'projects/{project_id}/kanboard/{board_id}/tasks/{task_id}/delete', 'delte_task', [ \WeDevs\PM\Core\Permissions\Delete_Task::class ] );
        $this->route( 'POST', 'projects/{project_id}/list-view-type', 'list_view_type', [ \WeDevs\PM\Core\Permissions\Project_Manage_Capability::class ] );
        $this->route( 'POST', 'projects/{project_id}/boards/{board_id}/automation', 'automation', [ \WeDevs\PM\Core\Permissions\Project_Manage_Capability::class ] );
        $this->route( 'POST', 'projects/{project_id}/kanboard/{board_id}/header_background', 'header_background', [ \WeDevs\PM\Core\Permissions\Project_Manage_Capability::class ] );
        $this->route( 'GET', 'projects/{project_id}/kanboard-background', 'get_board_background', [ \WeDevs\PM\Core\Permissions\Access_Project::class ] );
        $this->route( 'POST', 'projects/{project_id}/kanboard-background', 'set_board_background', [ \WeDevs\PM\Core\Permissions\Access_Project::class ] );
        $this->route( 'POST', 'projects/{project_id}/kanboard-background/upload', 'upload_board_background', [ \WeDevs\PM\Core\Permissions\Access_Project::class ] );
        $this->route( 'POST', 'projects/{project_id}/kanboard/filter', 'search_tasks', [ \WeDevs\PM\Core\Permissions\Access_Project::class ] );
        $this->route( 'POST', 'projects/{project_id}/kanboard/import-tasks', 'import_bulk_task', [ \WeDevs\PM\Core\Permissions\Access_Project::class ] );
        $this->route( 'GET', 'projects/{project_id}/kanboard/tasks', 'get_tasks', [ \WeDevs\PM\Core\Permissions\Access_Project::class, \WeDevs\PM\Kanban\Permissions\Kanboard_Permission::class ] );
    }


    private static $_instance;

    public static function getInstance() {
        if ( !self::$_instance ) {
            self::$_instance = new self();
        }

        return self::$_instance;
    }

    private function get_scoped_board( $board_id, $project_id ) {
        return ( new Kanboard_Store() )->in_project( $board_id, $project_id );
    }

    private function board_in_project( $board_id, $project_id ) {
        return (bool) $this->get_scoped_board( $board_id, $project_id );
    }

    /**
     * A column as the API returns it, with its automation and header colour.
     *
     * @param Kanboard $item Column.
     *
     * @return array
     */
    public static function prepare_kanboard( Kanboard $item ) {
        $automation = [];
        $background = '#fbfcfd';
        $found      = [];

        // The first row of each key wins, as the transformer read them.
        foreach ( ( new Meta_Store() )->for_entity( 'kanboard', $item->id ) as $meta ) {
            if ( in_array( $meta->meta_key, [ 'automation', 'header_background' ], true ) && empty( $found[ $meta->meta_key ] ) ) {
                $found[ $meta->meta_key ] = true;

                if ( 'automation' === $meta->meta_key ) {
                    $automation = $meta->meta_value;
                } else {
                    $background = $meta->meta_value;
                }
            }
        }

        return [
            'id'                => $item->id,
            'title'             => $item->title,
            'order'             => $item->order,
            'project_id'        => $item->project_id,
            'automation'        => $automation,
            'header_background' => $background,
        ];
    }

    private function tasks_in_project( array $task_ids, $project_id ) {
        $task_ids = array_filter( array_map( 'intval', $task_ids ) );

        if ( empty( $task_ids ) ) {
            return true;
        }

        $task_ids = array_unique( $task_ids );

        $count = ( new Task_Store() )->count( [ 'where' => [ 'id' => array_values( $task_ids ), 'project_id' => intval( $project_id ) ] ] );

        return $count === count( $task_ids );
    }

    public function index( WP_REST_Request $request ) {
        $project_id = $request->get_param( 'project_id' );

        if ( !$this->hsaDefautlBoard( $project_id ) ) {
            $default_bords = $this->setDefaultBoard( $project_id );
        }

        $boards = ( new Kanboard_Store() )->query( [
            'where'   => [ 'project_id' => $project_id ],
            'orderby' => 'order',
        ] );

        return [ 'data' => array_map( [ self::class, 'prepare_kanboard' ], $boards ) ];
    }

    public function store_searchable_task(WP_REST_Request $request) {
        $board_id   = $request->get_param( 'board_id' );
        $project_id = $request->get_param( 'project_id' );
        $task_id    = $request->get_param( 'task_id' );

        if ( ! $this->board_in_project( $board_id, $project_id ) ) {
            return new \WP_Error( 'not_found', __( 'Board not found', 'wedevs-project-manager' ), [ 'status' => 404 ] );
        }

        if ( ! $this->tasks_in_project( [ $task_id ], $project_id ) ) {
            return new \WP_Error( 'rest_forbidden', __( 'Task does not belong to this project.', 'wedevs-project-manager' ), [ 'status' => 403 ] );
        }

        // Placing a card is a card move: the task's editor or a project manager only.
        if ( ! current_user_can( 'pm_edit_task', absint( $task_id ), absint( $project_id ) ) ) {
            return new \WP_Error( 'rest_forbidden', __( 'You have no permission.', 'wedevs-project-manager' ), [ 'status' => 403 ] );
        }

        $this->store_column_task( $board_id, $project_id, $task_id );

        wp_send_json_success();
    }

    public function store_column_task( $board_id, $project_id, $task_id ) {
        if ( ! $this->board_in_project( $board_id, $project_id ) ) {
            return [];
        }

        if ( ! $this->tasks_in_project( [ $task_id ], $project_id ) ) {
            return [];
        }

        $store    = new Boardable_Store();
        $has_task = $store->find_first( [
            'board_type'   => 'kanboard',
            'boardable_id' => $task_id,
        ] );

        if ( ! $has_task ) {

            $data = [
                'board_id'       => $board_id,
                'board_type'     => 'kanboard',
                'boardable_id'   => $task_id,
                'boardable_type' => 'task',
                'order'          => 0
            ];

            $store->create_item( $data );

        }

        return [];
    }

    public function hsaDefautlBoard( $project_id ) {
        $default_board = ( new Kanboard_Store() )->find_first( [ 'project_id' => $project_id ] );

        if ( ! $default_board ) {
            return false;
        }

        return true;
    }

    function setDefaultBoard( $project_id ) {
        $default = array(
            array(
                'title'      => __( 'Open', 'wedevs-project-manager' ),
                'order'      => 0,
                'type'       => 'kanboard',
                'project_id' => $project_id
            ),

            array(
                'title'       => __( 'In Progress', 'wedevs-project-manager' ),
                'order'      => 1,
                'type'       => 'kanboard',
                'project_id' => $project_id
            ),
            array(
                'title'       => __( 'Done', 'wedevs-project-manager' ),
                'order'      => 2,
                'type'       => 'kanboard',
                'project_id' => $project_id
            ),

            array(

                'title'      => __( 'Overdue', 'wedevs-project-manager' ),
                'order'      => 3,
                'type'       => 'kanboard',
                'project_id' => $project_id
            )
        );

        $default = apply_filters( 'wedevs_pm_kanban_default_boards', $default, $project_id );

        // Hookless and without timestamps, as the ORM's builder insert wrote them.
        ( new Kanboard_Store() )->insert_rows( (array) $default );
    }

    public function show( WP_REST_Request $request ) {
        $board_id       = $request->get_param( 'board_id' );
        $project_id     = $request->get_param( 'project_id' );
        $per_page       = $request->get_param( 'per_page' );
        $per_page       = $per_page ? $per_page : 50;
        $page           = $request->get_param( 'page' );
        $page           = $page ? $page : 1;
        $bortable_table = 'pm_boardables';
        $task_table     = 'pm_tasks';

        $board = $this->get_scoped_board( $board_id, $project_id );

        if ( ! $board ) {
            return new \WP_Error( 'not_found', __( 'Board not found', 'wedevs-project-manager' ), [ 'status' => 404 ] );
        }

        $page     = is_scalar( $page ) ? max( 1, (int) $page ) : 1;
        $per_page = is_scalar( $per_page ) ? (int) $per_page : 50;
        // Private tasks stay out (they were filtered by pm-pro).
        $tasks    = ( new Task_Store() )->on_board( $board->id, 'kanboard', [
            'extra'    => Privacy::where_visible( 'task', 't.id' ),
            'orderby'  => 'l.`order` ASC',
            'per_page' => $per_page,
            'page'     => $page,
        ] );

        // The board relation carried no link order, so every task read order 0.
        $response = $this->collection_response( Task_Controller::prepare_tasks( $tasks['items'], '', array_fill_keys( array_keys( $tasks['orders'] ), 0 ) ), $tasks['total'], $per_page, $page );

        // Inject Pro labels into each task (parity with the task-list endpoint,
        // which applies the same filter). No-op when Pro/Label module is absent.
        $task_ids = array_keys( $tasks['orders'] );
        if ( ! empty( $task_ids ) ) {
            $response = apply_filters( 'wedevs_pm_after_transformer_list_tasks', $response, $task_ids );
        }

        return $response;
    }


    public function store( WP_REST_Request $request ) {
        $project_id  = $request->get_param( 'project_id' );
        $title       = $request->get_param( 'board_title' );
        $title       = is_scalar( $title ) ? sanitize_text_field( (string) $title ) : '';

        if ( '' === $title || mb_strlen( $title ) > 255 ) {
            return new \WP_Error( 'rest_invalid_param', __( 'Enter a board title of at most 255 characters.', 'wedevs-project-manager' ), [ 'status' => 400 ] );
        }

        $store        = new Kanboard_Store();
        $latest_order = $store->latest_order( $project_id );

        $data = [
            'title'      => $title,
            'order'      => $latest_order + 1,
            'type'       => 'kanboard',
            'project_id' => $request->get_param( 'project_id' ),
        ];

        $kanboard = $store->create_item( $data );

        if ( ! $kanboard ) {
            return new \WP_Error( 'pm_kanboard', __( 'The board could not be saved.', 'wedevs-project-manager' ), [ 'status' => 500 ] );
        }

        $message  = [
            'message' => 'New board has been created successfully'
        ];

        return $this->item_response( self::prepare_kanboard( $kanboard ), $message );
    }


    public function update( WP_REST_Request $request ) {
        $title      = $request->get_param( 'title' );
        $title      = is_scalar( $title ) ? sanitize_text_field( (string) $title ) : '';
        $board_id   = $request->get_param( 'board_id' );
        $project_id = $request->get_param( 'project_id' );

        $board = $this->get_scoped_board( $board_id, $project_id );

        if ( ! $board ) {
            return new \WP_Error( 'not_found', __( 'Board not found', 'wedevs-project-manager' ), [ 'status' => 404 ] );
        }

        if ( '' === $title || mb_strlen( $title ) > 255 ) {
            return new \WP_Error( 'rest_invalid_param', __( 'Enter a board title of at most 255 characters.', 'wedevs-project-manager' ), [ 'status' => 400 ] );
        }

        $data = [
            'title' => $title,
        ];

        $board = ( new Kanboard_Store() )->update_item( $board, $data );

        $message = [
            'message' => 'Your traking time was stop successfully'
        ];

        return $this->item_response( self::prepare_kanboard( $board ), $message );
    }

    public function destroy( WP_REST_Request $request ) {
        $board_id = $request->get_param( 'board_id' );
        $project_id = $request->get_param( 'project_id' );

        // Select the time
        $board = $this->get_scoped_board( $board_id, $project_id );

        if ( ! $board ) {
            return new \WP_Error( 'not_found', __( 'Board not found', 'wedevs-project-manager' ), [ 'status' => 404 ] );
        }

        $this->delete_all_relation($board);

        ( new Kanboard_Store() )->delete( $board->id );

        $message = [
            'message' => 'Time log deleted successfully'
        ];

        return $message;
    }

    function delete_all_relation(Kanboard $board) {
        ( new Boardable_Store() )->delete_where( [ 'board_id' => $board->id, 'board_type' => 'kanboard' ] );

        // The column's own meta (header_background, automation) outlived the
        // column, leaving rows keyed to an id that no longer exists.
        ( new Meta_Store() )->delete_where( [ 'entity_id' => $board->id, 'entity_type' => 'kanboard' ] );
    }

    function board_order( WP_REST_Request $request ) {
        $board_orders = $request->get_param('board_orders');
        $project_id = $request->get_param('project_id');

        $store = new Kanboard_Store();

        foreach ( (array) $board_orders as $key => $value) {
            if ( ! isset( $value['section_id'], $value['order'] ) ) {
                continue;
            }

            $store->update_where( [ 'project_id' => $project_id, 'id' => $value['section_id'] ], [ 'order' => $value['order'] ] );
        }

        wp_send_json_success();
    }

    function task_order( WP_REST_Request $request ) {

        $is_move         = $request->get_param('is_move');
        $board_id        = $request->get_param('section_id');
        $sender_board_id = $request->get_param('sender_section_id');
        $task_ids        = $request->get_param('task_ids');
        $project_id      = $request->get_param('project_id');
        $task_id         = $request->get_param('dragabel_task_id');

        $task_ids = is_array( $task_ids ) ? array_map( 'intval', $task_ids ) : [];

        if ( ! $this->board_in_project( $board_id, $project_id ) ) {
            return new \WP_Error( 'not_found', __( 'Board not found', 'wedevs-project-manager' ), [ 'status' => 404 ] );
        }

        if ( ! $this->tasks_in_project( $task_ids, $project_id )
            || ! $this->tasks_in_project( [ $task_id ], $project_id ) ) {
            return new \WP_Error( 'rest_forbidden', __( 'One or more tasks do not belong to this project.', 'wedevs-project-manager' ), [ 'status' => 403 ] );
        }

        // Moving a card changes the task and runs the column's automation: its editor or a project manager only.
        if ( ! current_user_can( 'pm_edit_task', $task_id, $project_id ) ) {
            return new \WP_Error( 'rest_forbidden', __( 'You have no permission.', 'wedevs-project-manager' ), [ 'status' => 403 ] );
        }

        if ( $is_move == 'yes' ) {
            if ( ! $this->board_in_project( $sender_board_id, $project_id ) ) {
                return new \WP_Error( 'not_found', __( 'Board not found', 'wedevs-project-manager' ), [ 'status' => 404 ] );
            }

            $store             = new Boardable_Store();
            $from_sender_board = $task_ids ? $store->query( [ 'where' => [
                'board_id'       => $sender_board_id,
                'board_type'     => 'kanboard',
                'boardable_type' => 'task',
                'boardable_id'   => $task_ids,
            ] ] ) : [];

            foreach ( $from_sender_board as $key => $board ) {
                if ( current_user_can( 'pm_edit_task', $board->boardable_id, $project_id ) ) {
                    $store->update_where( [ 'id' => $board->id ], [ 'board_id' => $board_id ] );
                }
            }

            $this->check_automation( $request->get_params() );
        } else {

            $store = new Boardable_Store();

            foreach ( $task_ids as $order_key => $task_id ) {

                $boardable = $store->find_first( [
                    'board_id'       => $board_id,
                    'board_type'     => 'kanboard',
                    'boardable_type' => 'task',
                    'boardable_id'   => $task_id,
                ] );

                if ( $boardable ) {
                    $store->update_item( $boardable, [ 'order' => $order_key ] );
                }
            }
        }

        wp_send_json_success([
            'drag_task' => Task_Controller::get_task( $task_id, $project_id )
        ]);
    }
    /**
     * When task drop one column to another column for changing their status
     */
    function check_automation( $params ) {
        $project_id = $params['project_id'];
        $board_id   = $params['section_id'];
        $task_id    = $params['dragabel_task_id'];

        $meta = ( new Meta_Store() )->find_first( [
            'project_id'  => $project_id,
            'entity_type' => 'kanboard',
            'meta_key'    => 'automation', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- pm_meta column.
            'entity_id'   => $board_id,
        ] );

        if ( ! $meta ) {
            return;
        }

        $meta_value = $meta->meta_value;

        if ( $meta->project_id != $project_id ) {
            return;
        }

        if ( isset( $params['is_move'] ) && $params['is_move'] == 'yes' ) {
            if ( ! empty( $meta_value['users'] ) ) {
                $users_id = wp_list_pluck( $meta_value['users'], 'id' );

                $prev_users = wp_list_pluck( ( new Assignee_Store() )->query( [ 'where' => [ 'task_id' => $task_id, 'project_id' => $project_id ] ] ), 'assigned_to' );

                $users_id = array_unique( array_merge( $users_id, $prev_users ) );

                $task = [
                    'task_id'    => $task_id,
                    'assignees'  => $users_id
                ];

                Task_Controller::task_update( $task );
            }

            if ( $meta_value['taskStatus'] == 'completed' ) {

                $task = [
                    'task_id' => $task_id,
                    'status'  => 1
                ];

                Task_Controller::task_update( $task );
            }

            if ( $meta_value['taskStatus'] == 'incomplete' ) {

                $task = [
                    'task_id' => $task_id,
                    'status'  => 0
                ];

                Task_Controller::task_update( $task );
            }
        }
    }

    function delte_task( WP_REST_Request $request ) {
        $board_id = $request->get_param('board_id');
        $task_id = $request->get_param('task_id');
        $project_id = $request->get_param('project_id');
        if ( ! $this->board_in_project( $board_id, $project_id ) ) {
            return new \WP_Error( 'not_found', __( 'Board not found', 'wedevs-project-manager' ), [ 'status' => 404 ] );
        }

        $store     = new Boardable_Store();
        $boardable = $store->find_first( [
            'board_id'       => $board_id,
            'board_type'     => 'kanboard',
            'boardable_type' => 'task',
            'boardable_id'   => $task_id,
        ] );

        if ( $boardable ) {
            $store->delete( $boardable->id );
        }

        return [];
    }

    function list_view_type( WP_REST_Request $request ) {
        $user_id = get_current_user_id();
        $view_type = $request->get_param('view_type');
        $project_id = $request->get_param('project_id');

        wedevs_pm_update_meta( $user_id, $project_id, 'list_view', 'list_view_type', $view_type );

        return [];
    }

    // Per-user Kanban board background (Trello-style). Stored in pm_meta keyed by
    // the current user + project so each member keeps their own preference.
    function get_board_background( WP_REST_Request $request ) {
        $user_id    = get_current_user_id();
        $project_id = $request->get_param('project_id');
        $meta       = wedevs_pm_get_meta( $user_id, $project_id, 'kanban_bg', 'board_background' );
        $meta_id    = wedevs_pm_get_meta( $user_id, $project_id, 'kanban_bg', 'board_background_id' );

        wp_send_json_success( [
            'background'    => $meta ? $meta->meta_value : '',
            'attachment_id' => $meta_id ? intval( $meta_id->meta_value ) : 0,
        ] );
    }

    function set_board_background( WP_REST_Request $request ) {
        $user_id       = get_current_user_id();
        $project_id    = $request->get_param('project_id');
        $background     = esc_url_raw( (string) $request->get_param('background') );
        $attachment_id = intval( $request->get_param('attachment_id') );

        // Only an image this user uploaded through this endpoint may be stored or
        // deleted, so a crafted attachment_id cannot remove someone else's media.
        if ( $attachment_id && ! $this->is_own_board_background( $attachment_id, $user_id ) ) {
            $attachment_id = 0;
        }

        // Replacing or removing the background deletes the previous asset from
        // the media library so uploads don't pile up unused.
        $old    = wedevs_pm_get_meta( $user_id, $project_id, 'kanban_bg', 'board_background_id' );
        $old_id = $old ? intval( $old->meta_value ) : 0;
        if ( $old_id && $old_id !== $attachment_id && $this->is_own_board_background( $old_id, $user_id ) ) {
            wp_delete_attachment( $old_id, true );
        }

        wedevs_pm_update_meta( $user_id, $project_id, 'kanban_bg', 'board_background', $background );
        wedevs_pm_update_meta( $user_id, $project_id, 'kanban_bg', 'board_background_id', $attachment_id ? $attachment_id : '' );

        return [];
    }

    // Uploads a background image to the media library and returns its public URL.
    // Kept separate from project Files so board backgrounds don't clutter them.
    function upload_board_background( WP_REST_Request $request ) {
        $files = $request->get_file_params();
        $file  = isset( $files['file'] ) ? $files['file'] : null;

        if ( empty( $file ) || empty( $file['name'] ) ) {
            wp_send_json_error( [ 'message' => __( 'No file provided', 'wedevs-project-manager' ) ], 400 );
        }

        // Raster images only: an SVG background is a document that can carry script.
        $file_type = wp_check_filetype( $file['name'] );
        if ( ! in_array( (string) $file_type['type'], [ 'image/jpeg', 'image/png', 'image/gif', 'image/webp' ], true ) ) {
            wp_send_json_error( [ 'message' => __( 'Please choose an image file', 'wedevs-project-manager' ) ], 400 );
        }

        $attachment_id = \WeDevs\PM\Core\File_System\File_System::upload( $file, $upload_error );

        if ( is_wp_error( $attachment_id ) || empty( $attachment_id ) ) {
            wp_send_json_error( [ 'message' => $upload_error ? $upload_error : __( 'Upload failed', 'wedevs-project-manager' ) ], $upload_error ? 400 : 500 );
        }

        update_post_meta( $attachment_id, '_pm_kanban_bg', get_current_user_id() );

        wp_send_json_success( [
            'url'           => wp_get_attachment_url( $attachment_id ),
            'attachment_id' => $attachment_id,
        ] );
    }

    private function is_own_board_background( $attachment_id, $user_id ) {
        return 'attachment' === get_post_type( $attachment_id )
            && (int) get_post_field( 'post_author', $attachment_id ) === (int) $user_id
            && (int) get_post_meta( $attachment_id, '_pm_kanban_bg', true ) === (int) $user_id;
    }

    static function after_new_comment( $response, $params ) {
        return $response;
    }

    function automation( WP_REST_Request $request ) {
        $project_id = $request->get_param('project_id');
        $board_id = $request->get_param('board_id');
        if ( ! $this->board_in_project( $board_id, $project_id ) ) {
            return new \WP_Error( 'not_found', __( 'Board not found', 'wedevs-project-manager' ), [ 'status' => 404 ] );
        }
        $postdata = $request->get_param('data');
        $postdata = maybe_serialize( $postdata );

        $validation = $this->automation_validation_before_save( $request->get_params() );

        if ( is_wp_error( $validation ) ) {
            return new \WP_REST_Response([
                'success' => false,
                'message' => $validation->get_error_message(),
            ], 400);
        }

        wedevs_pm_update_meta( $board_id, $project_id, 'kanboard', 'automation', $postdata );

        $this->set_automation_default_items( $request->get_params() );

        return [];
    }

    /**
     * Fills the keys an automation rule may leave out, so the checks below
     * read defaults instead of raising PHP warnings.
     */
    private static function automation_rule( $rule ) {
        $rule = is_array( $rule ) ? $rule : [];
        $rule = wp_parse_args( $rule, [ 'type' => '', 'taskStatus' => '', 'todo' => [], 'done' => [], 'inProgress' => [] ] );

        $rule['todo']       = wp_parse_args( is_array( $rule['todo'] ) ? $rule['todo'] : [], [ 'section' => '', 'lists' => [] ] );
        $rule['todo']['lists'] = is_array( $rule['todo']['lists'] ) ? $rule['todo']['lists'] : [];
        $rule['done']       = wp_parse_args( is_array( $rule['done'] ) ? $rule['done'] : [], [ 'completed' => '' ] );
        $rule['inProgress'] = wp_parse_args( is_array( $rule['inProgress'] ) ? $rule['inProgress'] : [], [ 'reOpened' => '' ] );

        return $rule;
    }

    public function automation_validation_before_save( $postData ) {
        $project_id = $postData['project_id'] ?? 0;
        $column_id = $postData['board_id'] ?? 0;

        $metas = ( new Meta_Store() )->rows_of_key( $project_id, 'kanboard', 'automation' );
        foreach ( $metas as $key => $meta ) {
            $metas[ $key ]['meta_value'] = self::automation_rule( $meta['meta_value'] ?? [] );
        }

        $data = self::automation_rule( $postData['data'] ?? [] );
        if ( $data['type'] == 'todo' ) {
            if ( $data['todo']['section'] == 'newlyadded' ) {
                foreach ( $metas as $key => $meta ) {

                    if( $column_id == $meta['entity_id'] ) {
                        continue;
                    }

                    if ( $meta['meta_value']['type'] == 'todo' ) {

                        if ( $meta['meta_value']['todo']['section'] == 'lists' ) {
                            if ( !empty( $meta['meta_value']['todo']['lists'] ) ) {
                                return new \WP_Error( 'newlyadded', __( "Plase remove the 'task lists' item from others column", 'wedevs-project-manager' ) );
                            }
                        }

                        if ( $meta['meta_value']['todo']['section'] == 'newlyadded' ) {
                            return new \WP_Error( 'newlyadded', __( "You have selectd 'Newlyadded' option for others column", 'wedevs-project-manager' ) );
                        }
                    }
                }
            }

            if ( $data['todo']['section'] == 'lists' ) {
                foreach ( $metas as $key => $meta ) {

                    if ( $column_id == $meta['entity_id'] ) {
                        continue;
                    }

                    if ( $meta['meta_value']['type'] == 'todo' ) {

                        if ( $meta['meta_value']['todo']['section'] == 'newlyadded' ) {
                            if ( !empty( $data['todo']['lists'] ) ) {
                                return new \WP_Error( 'newlyadded', __( "Please remove the 'Newlyadded' option from others column", 'wedevs-project-manager' ) );
                            }
                        }

                        if ( $meta['meta_value']['todo']['section'] == 'lists' ) {
                            $db_list_ids = wp_list_pluck( $meta['meta_value']['todo']['lists'], 'id' );
                            $req_list_ids = wp_list_pluck( $data['todo']['lists'], 'id' );

                            $diff = array_intersect($db_list_ids, $req_list_ids);

                            if ( ! empty( $diff ) ) {
                                $common_id = reset( $diff );
                                foreach ( $data['todo']['lists'] as $key => $list ) {
                                    if( $list['id'] == $common_id ) {
                                        return new \WP_Error( 'lists', sprintf( /* translators: %s: task list title */ __( "'%s' has already assign in others column automation", 'wedevs-project-manager' ), $list['title'] ?? '' ) );
                                    }
                                }
                            }
                        }
                    }
                }
            }
        }

        if ( $data['type'] == 'done' ) {

            foreach ( $metas as $key => $meta ) {
                if( $column_id == $meta['entity_id'] ) {
                    continue;
                }

                if ( $meta['meta_value']['type'] == 'done' ) {

                    if ( $meta['meta_value']['done']['completed'] == $data['done']['completed'] && $data['done']['completed'] != 'false' && !empty($data['done']['completed']) ) {
                        return new \WP_Error( 'done', __( "You have already selected 'completed tasks' in others column", 'wedevs-project-manager' ) );
                    }
                }
            }
        }

        if ( $data['type'] == 'in_progress' ) {

            foreach ( $metas as $key => $meta ) {
                if( $column_id == $meta['entity_id'] ) {
                    continue;
                }

                if ( $meta['meta_value']['type'] == 'in_progress') {

                    if( $meta['meta_value']['inProgress']['reOpened'] == $data['inProgress']['reOpened'] && $data['inProgress']['reOpened'] != 'false' && !empty($data['inProgress']['reOpened']) ) {
                        return new \WP_Error( 'done', __( "You have selectd 'in progress' in others column", 'wedevs-project-manager' ) );
                    }
                }
            }
        }

        if ( $data['taskStatus'] == 'completed' ) {

            foreach ( $metas as $key => $meta ) {
                if( $column_id == $meta['entity_id'] ) {
                    continue;
                }

                // if( $project_id != $meta['project_id'] ) {
                //     continue;
                // }

                if ( $meta['meta_value']['taskStatus'] == 'completed' ) {

                    return new \WP_Error( 'done', __( "You have already selected 'completed task status' in others column", 'wedevs-project-manager' ) );
                }
            }
        }

        if ( $data['taskStatus'] == 'incomplete' ) {

            foreach ( $metas as $key => $meta ) {
                if( $column_id == $meta['entity_id'] ) {
                    continue;
                }

                if ( $meta['meta_value']['taskStatus'] == 'incomplete' ) {

                    return new \WP_Error( 'done', __( "You have already selected 'incomplete task status' in others column", 'wedevs-project-manager' ) );
                }
            }
        }
    }

    function set_automation_default_items( $postData ) {
        $project_id = $postData['project_id'];
        $board_id = $postData['board_id'];

        $tasks = ( new Task_Store() )->on_board( $board_id, 'kanboard', [ 'orderby' => 'l.`order` ASC' ] )['items'];

        foreach ( $tasks as $key => $task ) {
            $params['project_id']       = $project_id;
            $params['section_id']       = $board_id;
            $params['dragabel_task_id'] = $task->id;
            $params['is_move']          = 'yes';

            $this->check_automation( $params );
        }
    }

    public static function after_create_task( $task, $params ) {
        $project_id = empty( $params['project_id'] ) ? 0 : intval( $params['project_id'] );
        $kan_board_id = empty( $params['kan_board_id'] ) ? false : intval( $params['kan_board_id'] );


        //Create new task from kanboard and change their status
        if ( ! empty( $kan_board_id ) ) {
            $params['project_id']       = $project_id;
            $params['section_id']       = $kan_board_id;
            $params['dragabel_task_id'] = $task->id;
            $params['is_move']          = 'yes';
            self::getInstance()->check_automation( $params );
        }


        $metas = ( new Meta_Store() )->rows_of_key( $project_id, 'kanboard', 'automation' );

        foreach ( $metas as $key => $meta ) {
            $meta_value = $meta['meta_value'];
            $type = empty( $meta_value['type'] ) ? false : $meta_value['type'];

            $meta_value['users'] = empty( $meta_value['users'] ) ? [] : $meta_value['users'];

            if ( $type == 'todo' && !$kan_board_id ) {
                //create new task from list view and move them to kanboard
                switch ( $meta_value['todo']['section'] ) {
                    case 'lists':
                        self::automation_new_task_in_list( $task, $params, $meta );
                        //self::getInstance()->automaiton_add_users( $meta_value['users'], $task->id, $project_id );
                        break;

                    case 'newlyadded':
                        self::automation_newlyadded( $task, $params, $meta );
                        //self::getInstance()->automaiton_add_users( $meta_value['users'], $task->id, $project_id );
                        break;
                }
            }

            if ( $type == 'none' && ( $meta['entity_id'] == $kan_board_id ) ) {
                self::getInstance()->automaiton_add_users( $meta_value['users'], $task->id, $project_id );
            }

            if ( $type == 'in_progress' && ( $meta['entity_id'] == $kan_board_id ) ) {
                self::getInstance()->automaiton_add_users( $meta_value['users'], $task->id, $project_id );
            }

            if ( $type == 'done' && ( $meta['entity_id'] == $kan_board_id ) ) {
                self::getInstance()->automaiton_add_users( $meta_value['users'], $task->id, $project_id );
            }

        }
    }

    public function automaiton_add_users( $users, $task_id, $project_id ) {
        if ( ! empty( $users ) ) {
            $users_id = wp_list_pluck( $users, 'id' );

            $prev_users = wp_list_pluck( ( new Assignee_Store() )->query( [ 'where' => [ 'task_id' => $task_id, 'project_id' => $project_id ] ] ), 'assigned_to' );

            $users_id = array_unique( array_merge( $users_id, $prev_users ) );

            $task = [
                'task_id'    => $task_id,
                'assignees'  => $users_id
            ];

            Task_Controller::task_update( $task );
        }
    }

    public static function automation_new_task_in_list( $task, $params, $config ) {
        $meta_value = $config['meta_value'];
        $column_id = $config['entity_id'];
        $lists     = $config['meta_value']['todo']['lists'];
        $list_ids  = wp_list_pluck( $lists, 'id' );
        $list_id   = $params['board_id'];
        $task_id   = $task->id;
        $project_id = $task->project_id;
        $config_project = $config['project_id'];
        $meta_value['users'] = empty( $meta_value['users'] ) ? [] : $meta_value['users'];

        if ( in_array( $list_id, $list_ids ) &&  $config_project == $project_id ) {
            self::getInstance()->store_column_task( $column_id, $project_id, $task_id );
            self::getInstance()->automaiton_add_users( $meta_value['users'], $task_id, $project_id );
        }
    }

    public static function automation_newlyadded( $task, $params, $config ) {
        $column_id = $config['entity_id'];
        $meta_value = $config['meta_value'];
        //$lists     = $config['meta_value']['todo']['lists'];
        //$list_ids  = wp_list_pluck( $lists, 'id' );
        //$list_id   = $params['board_id'];
        $task_id   = $task->id;
        $project_id = $task->project_id;
        $config_project = $config['project_id'];
        $meta_value['users'] = empty( $meta_value['users'] ) ? [] : $meta_value['users'];

        if ( $config_project == $project_id ) {
            self::getInstance()->store_column_task( $column_id, $project_id, $task_id );
            self::getInstance()->automaiton_add_users( $meta_value['users'], $task_id, $project_id );
        }
    }

    /**
     * Task status cange to complete or incomplete from list view and move it kanboard according their status
     */
    public static function before_change_task_status( $task, $old_task, $params ) {

        $project_id = empty( $task->project_id ) ? 0 : intval( $task->project_id );
        $task_id    = $task->id;
        // The task reads its status as a name ('complete'); (int) of a name was always 0, so every change ran as a reopen.
        $status     = is_numeric( $task->status ) ? (int) $task->status : array_search( $task->status, Task::$status, true );

        // When task mark undone or reopen
        if ( $status === Task::INCOMPLETE ) {

            // Finding in_progress type columna and none type column and add this task
            $metas = ( new Meta_Store() )->rows_of_key( $project_id, 'kanboard', 'automation' );

            foreach ( $metas as $key => $meta ) {

                $meta_value          = $meta['meta_value'];
                $type                = empty( $meta_value['type'] ) ? false : $meta_value['type'];
                $meta_project        = $meta['project_id'];
                $meta_value['users'] = empty( $meta_value['users'] ) ? [] : $meta_value['users'];



                if ( $type == 'in_progress' ) {
                    if( $meta['meta_value']['inProgress']['reOpened'] != 'yes' ) {
                        continue;
                    }
                    $in_progress_column_id = $meta['entity_id'];


                    $has_task = self::other_column_link( $in_progress_column_id, $task_id );

                    if( $has_task ) {
                        ( new Boardable_Store() )->delete( $has_task->id );
                    }

                    if ( $meta_project == $project_id ) {

                        self::getInstance()->store_column_task( $in_progress_column_id, $project_id, $task_id );
                        self::getInstance()->automaiton_add_users( $meta_value['users'], $task_id, $project_id );
                    }

                }
            }

            return;

        }

        // When task mark undone or reopen
        if ( $status === Task::COMPLETE ) {

            //When task mark done
            $metas = ( new Meta_Store() )->rows_of_key( $project_id, 'kanboard', 'automation' );

            foreach ( $metas as $key => $meta ) {
                $column_id = $meta['entity_id'];
                $meta_value = $meta['meta_value'];
                $type = empty( $meta_value['type'] ) ? false : $meta_value['type'];
                $config_project = $meta['project_id'];


                if ( $type != 'done' ) {
                    continue;
                }

                if (
                    ( $meta_value['done']['completed'] == 'yes' )
                        &&
                    $config_project == $project_id
                )
                {

                    $column_id = $meta['entity_id'];
                    $has_task = self::other_column_link( $column_id, $task_id );

                    if( $has_task ) {
                        ( new Boardable_Store() )->delete( $has_task->id );
                    }

                    $meta_value['users'] = empty( $meta_value['users'] ) ? [] : $meta_value['users'];
                    self::getInstance()->store_column_task( $column_id, $project_id, $task_id );
                    self::getInstance()->automaiton_add_users( $meta_value['users'], $task->id, $project_id );
                }
            }
        }
    }

    /**
     * The task's kanban link in any column but $column_id.
     *
     * @param int $column_id Column to skip.
     * @param int $task_id   Task id.
     *
     * @return \WeDevs\PM\Common\Models\Boardable|null
     */
    private static function other_column_link( $column_id, $task_id ) {
        global $wpdb;

        return ( new Boardable_Store() )->find_first(
            [ 'board_type' => 'kanboard', 'boardable_id' => $task_id ],
            'id',
            'ASC',
            $wpdb->prepare( ' AND board_id != %d', $column_id )
        );
    }

    public function header_background( WP_REST_Request $request ) {
        $project_id        = $request->get_param('project_id');
        $board_id          = $request->get_param('board_id');
        if ( ! $this->board_in_project( $board_id, $project_id ) ) {
            return new \WP_Error( 'not_found', __( 'Board not found', 'wedevs-project-manager' ), [ 'status' => 404 ] );
        }
        $header_background = $request->get_param( 'header_background' );
        $header_background = ( is_string( $header_background ) ? sanitize_hex_color( $header_background ) : '' ) ?: '#fbfcfd';

        wedevs_pm_update_meta( $board_id, $project_id, 'kanboard', 'header_background', $header_background );

        wp_send_json_success();
    }

    function search_tasks( WP_REST_Request $request ) {
        $project_id   = intval( $request->get_param( 'project_id' ) );
        $task_ids     = ( new Task_Controller )->filter_query( $request )['task_ids'];

        // Scope to the project in the route. Without this the response carried
        // every kanban column on the site, and the board ids of other projects
        // with it.
        $boards = array_map( function ( Kanboard $board ) use ( $task_ids ) {
            $tasks = $task_ids ? ( new Task_Store() )->on_board( $board->id, 'kanboard', [
                'extra'   => ' AND t.id IN (' . implode( ',', array_map( 'absint', $task_ids ) ) . ')',
                'orderby' => 'l.`order` ASC',
            ] )['items'] : [];

            return [
                'id'    => $board->id,
                'tasks' => array_map( function ( Task $task ) {
                    return [ 'task_id' => $task->id ];
                }, $tasks ),
            ];
        }, ( new Kanboard_Store() )->query( [ 'where' => [ 'project_id' => $project_id ] ] ) );

        $tasks = ( new Task_Controller )->get_tasks( $task_ids, [
            'list_task_transormer_filter' => false
        ] );

        $tasks_by_id = [];

        foreach ( $tasks['data'] as $key => $task ) {
            $tasks_by_id[$task['id']] = $task;
        }

        foreach ( $boards as $bkey => $board ) {
            foreach ( $board['tasks'] as $tkey => $task ) {
                if ( empty( $tasks_by_id[$task['task_id']] ) ) {
                    continue;
                }

                $boards[$bkey]['tasks'][$tkey] = $tasks_by_id[$task['task_id']];
            }
        }

        wp_send_json_success( $boards );
    }

    function import_bulk_task( WP_REST_Request $request ) {
        $project_id = $request->get_param('project_id');
        $board_id   = $request->get_param('board_id');
        $items      = $request->get_param('items');

        if ( ! $this->board_in_project( $board_id, $project_id ) ) {
            return new \WP_Error( 'not_found', __( 'Board not found', 'wedevs-project-manager' ), [ 'status' => 404 ] );
        }

        $items = is_array( $items ) ? array_filter( array_map( 'intval', $items ) ) : [];

        if ( ! empty( $items ) ) {
            $items = array_map( function ( Task $task ) {
                return $task->get_id();
            }, ( new Task_Store() )->query( [ 'where' => [ 'id' => array_values( $items ), 'project_id' => intval( $project_id ) ] ] ) );

            // Only tasks the user may move (their editor or a project manager).
            $items = array_values( array_filter( $items, function ( $task_id ) use ( $project_id ) {
                return current_user_can( 'pm_edit_task', $task_id, intval( $project_id ) );
            } ) );
        }

        $store    = new Boardable_Store();
        $has_task = $items ? $store->query( [ 'where' => [ 'board_type' => 'kanboard', 'boardable_id' => $items ] ] ) : [];

        $has_items     = wp_list_pluck( $has_task, 'boardable_id' );
        $exclude_items = array_diff( $items,  $has_items );

        $datas = [];

        foreach ( $exclude_items as $task_id ) {
            $datas[] = [
                'board_id'       => $board_id,
                'board_type'     => 'kanboard',
                'boardable_id'   => $task_id,
                'boardable_type' => 'task',
                'order'          => 0,
                'created_by'     => get_current_user_id(),
                'updated_by'     => get_current_user_id(),
                'created_at'     => date( 'Y-m-d h:i:s', strtotime( current_time( 'mysql' ) ) ),
                'updated_at'     => date( 'Y-m-d h:i:s', strtotime( current_time( 'mysql' ) ) )
            ];
        }

        if ( ! empty( $datas ) ) {
            // Hookless, as the ORM's builder insert wrote them.
            $store->insert_rows( $datas );
        }

        return [
            'success' => true,
            'imported' => count( $datas ),
        ];
    }

    public function get_tasks( WP_REST_Request $request ) {
        global $wpdb;
        $project_id = $request->get_param('project_id');
        $lists = $request->get_param('lists');
        $with = $request->get_param('with');
        $title = $request->get_param('title');
        $per_page = $request->get_param('per_page');
        $tk_ids = [];

        $helper_params = [
            'project_id' => $project_id,
            'lists'      => $lists,
            'with'       => $with,
        ];

        if ( ! empty( $title ) ) {
            $helper_params['title'] = $title;
        }

        if ( ! empty( $per_page ) ) {
            $helper_params['per_page'] = intval( $per_page );
        }

        $tasks = Task_Helper::get_results( $helper_params );

        $tk_ids = wp_list_pluck( $tasks['data'], 'id' );

        $tk_ids = array_filter( array_map( 'intval', $tk_ids ) );

        if ( empty( $tk_ids ) ) {
            wp_send_json_success( [] );
        }

        $ids_placeholder = implode( ',', array_fill( 0, count( $tk_ids ), '%d' ) );

        $query = $wpdb->prepare(
            "SELECT *
            FROM {$wpdb->prefix}pm_boardables as bor
            LEFT JOIN {$wpdb->prefix}pm_tasks as tsk ON bor.boardable_id=tsk.id
            WHERE bor.board_type='kanboard'
            AND bor.boardable_type='task'
            AND tsk.id IN ($ids_placeholder)
            AND tsk.project_id=%d",
            array_merge( $tk_ids, [ intval( $project_id ) ] )
        );

        $results = $wpdb->get_results( $query );

        $kb_tk_ids = wp_list_pluck( $results, 'id' );

        foreach ( $tasks['data'] as $key => $task ) {
            //pmpr($task);
            if ( in_array( $task['id'], $kb_tk_ids ) ) {
                unset( $tasks['data'][$key] );
            }
        }

        wp_send_json_success( array_values( $tasks['data'] ) );
    }
}


