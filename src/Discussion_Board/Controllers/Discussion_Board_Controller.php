<?php

namespace WeDevs\PM\Discussion_Board\Controllers;

use WP_REST_Request;
use WeDevs\PM\Common\Privacy;
use WeDevs\PM\Discussion_Board\Models\Discussion_Board;
use WeDevs\PM\Discussion_Board\DataStore\Discussion_Board_Store;
use WeDevs\PM\Common\Traits\Transformer_Manager;
use WeDevs\PM\Common\DataStore\Boardable_Store;
use WeDevs\PM\Common\Traits\Request_Filter;
use WeDevs\PM\Comment\Controllers\Comment_Controller;
use WeDevs\PM\Comment\DataStore\Comment_Store;
use WeDevs\PM\Milestone\Models\Milestone;
use WeDevs\PM\Milestone\Controllers\Milestone_Controller;
use WeDevs\PM\Milestone\DataStore\Milestone_Store;
use WeDevs\PM\File\Controllers\File_Controller;
use WeDevs\PM\File\DataStore\File_Store;
use WeDevs\PM\Common\Traits\File_Attachment;
use WeDevs\PM\REST\RestController;
use WeDevs\PM\User\Helper\User_Response;

class Discussion_Board_Controller extends RestController {

    use Transformer_Manager, Request_Filter, File_Attachment;

    /**
     * @var Discussion_Board_Store
     */
    private $store;

    public function __construct() {
        parent::__construct();
        $this->store = new Discussion_Board_Store();
    }

    /**
     * Register this controller's REST routes (pm/v2).
     *
     * @return void
     */
    public function register_routes() {
        $this->route( 'GET', 'projects/{project_id}/discussion-boards', 'index', [ \WeDevs\PM\Core\Permissions\Access_Project::class ] );
        $this->route( 'POST', 'projects/{project_id}/discussion-boards', 'store', [ \WeDevs\PM\Core\Permissions\Create_Discuss::class ], \WeDevs\PM\Discussion_Board\Validators\Create_Discussion_Board::class, \WeDevs\PM\Discussion_Board\Validators\Discussion_Board_Sanitizer::class );
        $this->route( 'GET', 'projects/{project_id}/discussion-boards/{discussion_board_id}', 'show', [ \WeDevs\PM\Core\Permissions\Access_Project::class ] );
        $this->route( 'POST', 'projects/{project_id}/discussion-boards/{discussion_board_id}', 'update', [ \WeDevs\PM\Core\Permissions\Edit_Discuss::class ], \WeDevs\PM\Discussion_Board\Validators\Create_Discussion_Board::class, \WeDevs\PM\Discussion_Board\Validators\Discussion_Board_Sanitizer::class );
        $this->route( 'POST', 'projects/{project_id}/discussion-boards/privacy/{discussion_board_id}', 'privacy', [ \WeDevs\PM\Core\Permissions\Edit_Discuss::class ] );
        $this->route( 'POST', 'projects/{project_id}/discussion-boards/{discussion_board_id}/delete', 'destroy', [ \WeDevs\PM\Core\Permissions\Edit_Discuss::class ] );
        $this->route( 'PUT', 'projects/{project_id}/discussion-boards/{discussion_board_id}/attach-users', 'attach_users', [ \WeDevs\PM\Core\Permissions\Edit_Discuss::class ] );
        $this->route( 'PUT', 'projects/{project_id}/discussion-boards/{discussion_board_id}/detach-users', 'detach_users', [ \WeDevs\PM\Core\Permissions\Edit_Discuss::class ] );
    }


    public function index( WP_REST_Request $request ) {
        global $wpdb;

        $project_id = intval( $this->url_param( $request, 'project_id' ) );
        $per_page = intval( $request->get_param( 'per_page' ) );
        $per_page = $per_page ? $per_page : 15;

        $page = intval( $request->get_param( 'page' ) );
        $page = $page ? $page : 1;

        $title = sanitize_text_field( (string) $request->get_param( 'title' ) );
        $extra = '' !== $title ? $wpdb->prepare( ' AND `title` LIKE %s', '%' . $title . '%' ) : '';

        // Private discussions stay with their creator and those allowed to
        // see them; a search can never widen that.
        $extra .= self::privacy_sql();

        $boards   = $this->store->paginate( [ 'project_id' => $project_id ], $per_page, $page, '`created_at` DESC', $extra );
        $response = $this->collection_response( array_map( [ __CLASS__, 'prepare_discussion_board' ], $boards['items'] ), $boards['total'], $per_page, $page );

        return apply_filters( 'wedevs_pm_get_messages', $response, $request );
    }

    public function show( WP_REST_Request $request ) {
        $discussion_board = $this->store->in_project( $this->url_param( $request, 'discussion_board_id' ), $this->url_param( $request, 'project_id' ) );

        if ( ! $discussion_board || ! self::visible( $discussion_board ) ) {
            return [
                'message' => __( 'No elements found.', 'wedevs-project-manager' )
            ];
        }

        $response = $this->item_response( self::prepare_discussion_board( $discussion_board ) );

        return apply_filters( 'wedevs_pm_get_message', $response, $request );
    }

    public function store( WP_REST_Request $request ) {

        $data         = $this->extract_non_empty_values( $request );
        $media_data   = $request->get_file_params();
        $project_id   = intval( $this->url_param( $request, 'project_id' ) );
        $milestone_id = intval( $request->get_param( 'milestone' ) );
        $files        = array_key_exists( 'files', $media_data ) ? $media_data['files'] : null;
        

        $is_private    = $request->get_param( 'privacy' );
        $data['is_private']    = $is_private == 'true' || $is_private === true ? 1 : 0;
        $data['project_id']    = $project_id;
        
        $size_error = $files ? \WeDevs\PM\Core\File_System\File_System::size_limit_error( $files ) : '';

        if ( $size_error ) {
            return new \WP_Error( 'pm_file_too_large', $size_error, [ 'status' => 400 ] );
        }

        $milestone = ( new Milestone_Store() )->in_project( $milestone_id, $project_id );
        $discussion_board = $this->store->create_item( $data );

        if ( ! $discussion_board ) {
            return new \WP_Error( 'pm_discussion_board', __( 'The discussion could not be saved.', 'wedevs-project-manager' ), [ 'status' => 500 ] );
        }

        if ( $milestone ) {
            $this->attach_milestone( $discussion_board, $milestone );
        }

        if ( $files ) {
            $this->attach_files( $discussion_board, $files );
        }
        do_action( 'wedevs_pm_new_message_before_response', $discussion_board, $request->get_params() );
        $message = [
            'message' => __( 'A new discussion has been created successfully.', 'wedevs-project-manager' )
        ];
        $response = $this->item_response( self::prepare_discussion_board( $discussion_board ), $message );
        $response = apply_filters( 'wedevs_pm_ater_new_message',  $response,  $request );
        do_action( 'wedevs_cpm_message_new', $discussion_board->id, $request->get_params( 'project_id' ), $request->get_params() );
        do_action( 'wedevs_pm_after_new_message', $response, $request->get_params(), $discussion_board );
        return $response;
    }

    public function update( WP_REST_Request $request ) {
        $data                = $this->extract_non_empty_values( $request );
        $media_data          = $request->get_file_params();
        $project_id          = intval( $this->url_param( $request, 'project_id' ) );
        $discussion_board_id = intval( $this->url_param( $request, 'discussion_board_id' ) );
        $milestone_id        = intval( $request->get_param( 'milestone' ) );
        $files               = array_key_exists( 'files', $media_data ) ? $media_data['files'] : null;
        $files_to_delete     = $request->get_param( 'files_to_delete' );
        
        // Validate files_to_delete is array and sanitize
        if ( $files_to_delete && is_array( $files_to_delete ) ) {
            $files_to_delete = array_map( 'intval', $files_to_delete );
        } else {
            $files_to_delete = array();
        }

        $is_private    = sanitize_text_field( (string) $request->get_param( 'privacy' ) );
        $data['is_private']    = $is_private == 'true' || $is_private === true ? 1 : 0;

        // Who made a discussion is not editable.
        unset( $data['created_by'], $data['updated_by'] );

        $milestone = ( new Milestone_Store() )->in_project( $milestone_id, $project_id );
        $discussion_board = $this->store->in_project( $discussion_board_id, $project_id );

        if ( ! $discussion_board ) {
            return new \WP_Error( 'pm_discussion_board', __( 'Discussion not found in this project.', 'wedevs-project-manager' ), [ 'status' => 404 ] );
        }

        $size_error = $files ? \WeDevs\PM\Core\File_System\File_System::size_limit_error( $files ) : '';

        if ( $size_error ) {
            return new \WP_Error( 'pm_file_too_large', $size_error, [ 'status' => 400 ] );
        }

        $discussion_board = $this->store->update_item( $discussion_board, $data );

        if ( $milestone ) {
            $this->attach_milestone( $discussion_board, $milestone );
        }

        if ( $files ) {
            $this->attach_files( $discussion_board, $files );
        }

        if ( $files_to_delete ) {
            $this->detach_files( $discussion_board, $files_to_delete );
        }
        do_action( 'wedevs_pm_update_message_before_response', $discussion_board, $request->get_params() );

        $message = [
            'message' => __( 'A discussion has been updated successfully.', 'wedevs-project-manager' )
        ];
        
        $response = $this->item_response( self::prepare_discussion_board( $discussion_board ), $message );
        $response = apply_filters( 'wedevs_pm_ater_new_message',  $response,  $request );
        do_action( 'wedevs_cpm_message_update', $discussion_board_id, $project_id, $request->get_params() );
        do_action( 'wedevs_pm_after_update_message', $response, $request->get_params(), $discussion_board );
        return $response;
    }

    public function destroy( WP_REST_Request $request ) {
        $discussion_board_id = $this->url_param( $request, 'discussion_board_id' );
        $discussion_board    = $this->store->in_project( $discussion_board_id, $this->url_param( $request, 'project_id' ) );

        if ( ! $discussion_board ) {
            return new \WP_Error( 'pm_discussion_board', __( 'Discussion not found in this project.', 'wedevs-project-manager' ), [ 'status' => 404 ] );
        }

        do_action( 'wedevs_pm_before_delete_message', $discussion_board, $request->get_params() );
        do_action( 'wedevs_cpm_message_delete', $discussion_board_id, false );

        $comment_store = new Comment_Store();
        $comments      = $comment_store->paginate( [ 'commentable_type' => 'discussion_board', 'commentable_id' => $discussion_board->get_id() ] )['items'];

        foreach ( $comments as $comment ) {
            $comment_store->delete_where( [ 'commentable_type' => 'comment', 'commentable_id' => $comment->get_id() ] );
            $this->detach_files( $comment );
        }

        $comment_store->delete_where( [ 'commentable_type' => 'discussion_board', 'commentable_id' => $discussion_board->get_id() ] );
        $this->detach_files( $discussion_board );

        // Its user links; the user list belongs to this discussion only.
        ( new Boardable_Store() )->delete_where( [ 'board_id' => $discussion_board->get_id(), 'board_type' => 'discussion_board' ] );

        $this->store->delete( $discussion_board->get_id() );

        $message = [
            'message' => __( 'A discussion has been deleted successfully.', 'wedevs-project-manager' )
        ];
        do_action( 'wedevs_pm_after_delete_message', $request->get_params() );
        return $message;
    }

    private function attach_milestone( Discussion_Board $board, Milestone $milestone ) {
        $boardables = new Boardable_Store();
        $boardable  = $boardables->find_first( [
            'boardable_id'   => $board->id,
            'boardable_type' => 'discussion_board',
            'board_type'     => 'milestone',
        ] );

        if ( !$boardable ) {
            $boardables->find_or_create( [
                'boardable_id'   => $board->id,
                'boardable_type' => 'discussion_board',
                'board_id'       => $milestone->id,
                'board_type'     => 'milestone'
            ] );
        } else {
            $boardables->update_item( $boardable, [
                'board_id'   => $milestone->id
            ] );
        }
    }

    public function attach_users( WP_REST_Request $request ) {
        $discussion_board = $this->store->in_project( $this->url_param( $request, 'discussion_board_id' ), $this->url_param( $request, 'project_id' ) );

        if ( ! $discussion_board ) {
            return new \WP_Error( 'pm_discussion_board', __( 'Discussion not found in this project.', 'wedevs-project-manager' ), [ 'status' => 404 ] );
        }

        $user_ids = $request->get_param( 'users' );
        
        // Validate and sanitize user_ids
        if ( is_array( $user_ids ) ) {
            $user_ids = array_map( 'intval', $user_ids );
            $user_ids = array_filter( $user_ids ); // Remove 0 values
            
            foreach ( $user_ids as $user_id ) {
                $data = [
                    'board_id' => $discussion_board->id,
                    'board_type' => 'discussion_board',
                    'boardable_id' => $user_id,
                    'boardable_type' => 'user'
                ];
                ( new Boardable_Store() )->find_or_create( $data );
            }
        }

        return $this->item_response( self::prepare_discussion_board( $discussion_board ) );
    }

    public function detach_users( WP_REST_Request $request ) {
        $discussion_board = $this->store->in_project( $this->url_param( $request, 'discussion_board_id' ), $this->url_param( $request, 'project_id' ) );

        if ( ! $discussion_board ) {
            return new \WP_Error( 'pm_discussion_board', __( 'Discussion not found in this project.', 'wedevs-project-manager' ), [ 'status' => 404 ] );
        }

        $user_ids = $request->get_param( 'users' );
        
        // Validate and sanitize user_ids
        if ( is_array( $user_ids ) ) {
            $user_ids = array_map( 'intval', $user_ids );
            $user_ids = array_filter( $user_ids ); // Remove 0 values

            if ( $user_ids ) {
                ( new Boardable_Store() )->delete_where( [
                    'board_id'       => $discussion_board->get_id(),
                    'board_type'     => 'discussion_board',
                    'boardable_type' => 'user',
                    'boardable_id'   => array_values( $user_ids ),
                ] );
            }
        }

        return $this->item_response( self::prepare_discussion_board( $discussion_board ) );
    }

    public function privacy( WP_REST_Request $request ) {
        $project_id = intval( $this->url_param( $request, 'project_id' ) );
        $discussion_board_id = intval( $this->url_param( $request, 'discussion_board_id' ) );
        $privacy = intval( $request->get_param( 'is_private' ) );
        
        // Bind the discussion to the gated project (IDOR guard).
        $discuss = $this->store->in_project( $discussion_board_id, $project_id );

        if ( ! $discuss ) {
            return new \WP_Error( 'pm_discussion_board', __( 'Discussion not found in this project.', 'wedevs-project-manager' ), [ 'status' => 404 ] );
        }

        $this->store->update_item( $discuss, [
            'is_private' => $privacy
        ] );
        wedevs_pm_update_meta( $discussion_board_id, $project_id, 'discussion_board', 'privacy', $privacy );
        return [];
    }

    /**
     * Condition on pm_boards that drops the private discussions the current
     * user may not see (their own stay).
     *
     * @param string $table Boards table name or alias in the query.
     *
     * @return string " AND ..." or ''.
     */
    public static function privacy_sql( $table = '' ) {
        global $wpdb;

        $table = '' === $table ? esc_sql( Discussion_Board::table() ) : $table;

        return Privacy::where_visible( 'discussion_board', "{$table}.id", $wpdb->prepare( "{$table}.created_by = %d", get_current_user_id() ) );
    }

    /**
     * Whether the current user may see a discussion.
     *
     * @param Discussion_Board $board Discussion.
     *
     * @return bool
     */
    private static function visible( Discussion_Board $board ) {
        return (int) $board->created_by === get_current_user_id()
            || ! in_array( $board->get_id(), Privacy::hidden_ids( 'discussion_board' ), true );
    }

    /**
     * A discussion as the screens read it, also nested in milestones.
     *
     * @param Discussion_Board $board Discussion.
     * @param string           $scope Include path of the discussion ('' at the top).
     *
     * @return array
     */
    public static function prepare_discussion_board( Discussion_Board $board, $scope = '' ) {
        $id       = $board->get_id();
        $user_ids = ( new Discussion_Board_Store() )->user_ids( $id );

        $data = [
            'id'          => $id,
            'title'       => html_entity_decode( (string) $board->title, ENT_QUOTES, 'UTF-8' ),
            'description' => wedevs_pm_get_content( $board->description ),
            'order'       => $board->order,
            'created_at'  => wedevs_pm_format_date( $board->created_at ),
            'meta'        => array_merge( ( new Discussion_Board_Store() )->meta_values( 'discussion_board', $id ), [
                'total_comments' => ( new Comment_Store() )->count( [ 'where' => [ 'commentable_type' => 'discussion_board', 'commentable_id' => $id ] ] ),
                'total_users'    => count( $user_ids ),
                'total_files'    => ( new File_Store() )->count( [ 'where' => [ 'fileable_type' => 'discussion_board', 'fileable_id' => $id ] ] ),
            ] ),
        ];

        $data     = apply_filters( 'wedevs_pm_discuss_transform', $data, $board );
        $includes = self::includes( 'wedevs_pm_discuss_board_transformer_default_includes', [ 'creator', 'updater', 'users', 'milestone', 'files' ], [ 'comments' ], $scope );

        foreach ( $includes as $include ) {
            switch ( $include ) {
                case 'creator':
                case 'updater':
                    $data[ $include ] = User_Response::item( 'creator' === $include ? $board->created_by : $board->updated_by );
                    break;

                case 'users':
                    $data['users'] = User_Response::collection( $user_ids );
                    break;

                case 'milestone':
                    $milestone = ( new Milestone_Store() )->for_item( 'discussion_board', $id );

                    if ( $milestone ) {
                        $data['milestone'] = [ 'data' => Milestone_Controller::prepare_milestone( $milestone, $scope . 'milestone.' ) ];
                    }
                    break;

                case 'files':
                    $data['files'] = [ 'data' => array_map( [ File_Controller::class, 'prepare_file' ], ( new File_Store() )->attached_to( 'discussion_board', $id, '`created_at` DESC' ) ) ];
                    break;

                case 'comments':
                    $data['comments'] = Comment_Controller::thread( 'discussion_board', $id, $scope . 'comments.' );
                    break;
            }
        }

        return $data;
    }
}
