<?php

namespace WeDevs\PM\Comment\Controllers;

use WP_REST_Request;
use WeDevs\PM\Common\Privacy;
use WeDevs\PM\Common\Prefetch;
use WeDevs\PM\Common\Traits\Last_Activity;
use WeDevs\PM\Common\Traits\Request_Filter;
use WeDevs\PM\Comment\Models\Comment;
use WeDevs\PM\Comment\DataStore\Comment_Store;
use WeDevs\PM\Core\File_System\File_System;
use WeDevs\PM\Core\Router\WP_Router;
use WeDevs\PM\Common\Traits\File_Attachment;
use WeDevs\PM\File\Controllers\File_Controller;
use WeDevs\PM\File\DataStore\File_Store;
use WeDevs\PM\Task\DataStore\Task_Store;
use WeDevs\PM\Task_List\DataStore\Task_List_Store;
use WeDevs\PM\Discussion_Board\DataStore\Discussion_Board_Store;
use WeDevs\PM\Milestone\DataStore\Milestone_Store;
use WeDevs\PM\REST\RestController;
use WeDevs\PM\User\Helper\User_Response;

class Comment_Controller extends RestController {

    use Request_Filter, File_Attachment, Last_Activity;

    /**
     * @var Comment_Store
     */
    private $store;

    public function __construct() {
        parent::__construct();
        $this->store = new Comment_Store();
    }

    /**
     * Register this controller's REST routes (pm/v2).
     *
     * @return void
     */
    public function register_routes() {
        $this->route( 'GET', 'projects/{project_id}/comments', 'index', [ \WeDevs\PM\Core\Permissions\Access_Project::class ] );
        $this->route( 'POST', 'projects/{project_id}/comments', 'store', [ \WeDevs\PM\Core\Permissions\Access_Project::class ], \WeDevs\PM\Comment\Validators\Create_Comment::class, \WeDevs\PM\Comment\Validators\Comment_Sanitizer::class );
        $this->route( 'GET', 'projects/{project_id}/comments/{comment_id}', 'show', [ \WeDevs\PM\Core\Permissions\Access_Project::class ] );
        $this->route( 'POST', 'projects/{project_id}/comments/{comment_id}', 'update', [ \WeDevs\PM\Core\Permissions\Edit_Comment::class ], \WeDevs\PM\Comment\Validators\Create_Comment::class, \WeDevs\PM\Comment\Validators\Comment_Sanitizer::class );
        $this->route( 'POST', 'projects/{project_id}/comments/{comment_id}/delete', 'destroy', [ \WeDevs\PM\Core\Permissions\Edit_Comment::class ] );
    }


    public function index( WP_REST_Request $request ) {
        $project_id = intval( $this->url_param( $request, 'project_id' ) );
        $per_page   = intval( $request->get_param( 'per_page' ) );
        $page       = intval( $request->get_param( 'page' ) );

        $per_page = $per_page ? $per_page : wedevs_pm_config('app.comment_per_page');
        $page     = $page ? $page : 1;

        $on = $request->get_param( 'on' );
        $id = intval( $request->get_param( 'id' ) );
        $by = $request->get_param( 'by' );

        $where = [ 'project_id' => $project_id ];

        if ( $on && is_scalar( $on ) ) {
            $where['commentable_type'] = $on;
        }

        if ( $id ) {
            $where['commentable_id'] = $id;
        }

        if ( $by && is_scalar( $by ) ) {
            $where['created_by'] = $by;
        }

        $comments = $this->store->paginate( $where, $per_page, $page, '`created_at` ASC', self::where_visible( esc_sql( Comment::table() ) ) );
        $replies  = $this->store->replies_of( array_map( function ( $comment ) {
            return $comment->get_id();
        }, $comments['items'] ) );

        $items = self::prepare_comments( $comments['items'], '', $replies );

        return $this->collection_response( $items, $comments['total'], $per_page, $page );
    }

    public function show( WP_REST_Request $request ) {
        // Bind the comment to the gated project (IDOR guard).
        $comment = $this->store->in_project( $this->url_param( $request, 'comment_id' ), $this->url_param( $request, 'project_id' ) );

        // A comment, or a reply, on a private item the user may not see reads as missing, as in index().
        if ( ! $comment || self::is_hidden( $this->store->parent_comment( $comment->get_id() ) ) ) {
            return new \WP_Error( 'pm_comment', __( 'Comment not found in this project.', 'wedevs-project-manager' ), [ 'status' => 404 ] );
        }

        return $this->item_response( self::prepare_comment( $comment ) );
    }

    /**
     * Top-level comments on private items the current user may not see.
     *
     * @return int[]
     */
    private static function hidden_ids() {
        $ids = [];

        foreach ( array_keys( Privacy::TYPES ) as $type ) {
            $ids = array_merge( $ids, Privacy::hidden_comment_ids( $type ) );
        }

        return $ids;
    }

    /**
     * Whether a thread's top comment is hidden from the current user.
     *
     * @param Comment|null $thread Top-level comment.
     *
     * @return bool
     */
    private static function is_hidden( $thread ) {
        return $thread && in_array( $thread->get_id(), self::hidden_ids(), true );
    }

    /**
     * Condition that drops hidden comments and the replies under them.
     *
     * @param string $table Comments table name.
     *
     * @return string " AND ..." or ''.
     */
    private static function where_visible( $table ) {
        $ids = self::hidden_ids();

        if ( ! $ids ) {
            return '';
        }

        $in = implode( ',', array_map( 'absint', $ids ) );

        return " AND {$table}.id NOT IN ({$in}) AND NOT ( {$table}.commentable_type = 'comment' AND {$table}.commentable_id IN ({$in}) )";
    }

    public function store( WP_REST_Request $request ) {
        $data       = $this->extract_non_empty_values( $request );
        $media_data = $request->get_file_params();
        $type       = $request->get_param('type');

        $commentable_type = $request->get_param( 'commentable_type' );
        $commentable_id = $request->get_param('commentable_id');
        $project_id     = intval( $this->url_param( $request, 'project_id' ) );

        $data['project_id'] = $project_id;

        if ( 'comment' === $commentable_type ) {
            $parent = $this->store->in_project( is_scalar( $commentable_id ) ? intval( $commentable_id ) : 0, $project_id );

            if ( ! $parent ) {
                return new \WP_Error( 'pm_comment', __( 'Comment not found in this project.', 'wedevs-project-manager' ), [ 'status' => 404 ] );
            }

            // Replies are one level deep: a reply to a reply joins the top comment's thread.
            $root           = $this->store->parent_comment( $parent->get_id() );

            // A thread the user may not read takes no replies either.
            if ( self::is_hidden( $root ) ) {
                return new \WP_Error( 'pm_comment', __( 'Comment not found in this project.', 'wedevs-project-manager' ), [ 'status' => 404 ] );
            }

            $commentable_id = $root ? $root->get_id() : $parent->get_id();
            $data['commentable_id'] = $commentable_id;
            $request->set_param( 'commentable_id', $commentable_id );
        } elseif ( ! $this->commentable_in_project( $commentable_type, $commentable_id, $project_id ) || self::commentable_hidden( $commentable_type, $commentable_id ) ) {
            return new \WP_Error( 'pm_comment', __( 'The item you are commenting on was not found in this project.', 'wedevs-project-manager' ), [ 'status' => 404 ] );
        }
    
        $files      = array_key_exists( 'files', $media_data ) ? $media_data['files'] : null;

        $size_error = $files ? \WeDevs\PM\Core\File_System\File_System::size_limit_error( $files ) : '';

        if ( $size_error ) {
            return new \WP_Error( 'pm_file_too_large', $size_error, [ 'status' => 400 ] );
        }

        if ( $files && ! current_user_can( 'pm_create_file', $project_id ) ) {
            return new \WP_Error( 'pm_comment', __( 'You have no permission to upload files.', 'wedevs-project-manager' ), [ 'status' => 403 ] );
        }

        $comment = $this->store->create_item( $data );

        if ( ! $comment ) {
            return new \WP_Error( 'pm_comment', __( 'The comment could not be saved.', 'wedevs-project-manager' ), [ 'status' => 500 ] );
        }

        if ( $type ) {
            $comment->set_prop( 'type', $type );
        }

        if ( $files ) {
            $this->attach_files( $comment, $files );
        }

        $message = [
            'message' => __( 'Successfully commented.', 'wedevs-project-manager' ),
            'activity' => $this->last_activity( $commentable_type, $commentable_id ),
        ];

        do_action( 'wedevs_cpm_comment_new', $comment->id , $request->get_param('project_id'), $request->get_params() );
        
        $response = $this->item_response( self::prepare_comment( $comment ), $message );
        
        do_action( 'wedevs_pm_after_new_comment', $response, $request->get_params());
        
        return $response;
    }

    /**
     * Delete a comment's replies with their attachments in a fixed number of
     * queries: one to load them, one for their file rows, one for the replies.
     */
    private function delete_replies( Comment $comment ) {
        $replies = $this->store->paginate( [ 'commentable_type' => 'comment', 'commentable_id' => $comment->get_id() ] )['items'];

        if ( ! $replies ) {
            return;
        }

        $reply_ids = array_map( function ( $reply ) {
            return $reply->get_id();
        }, $replies );

        $files = ( new File_Store() )->paginate( [ 'fileable_type' => 'comment', 'fileable_id' => $reply_ids ] )['items'];

        foreach ( $files as $file ) {
            File_System::delete( $file->attachment_id );
        }

        ( new File_Store() )->delete_where( [ 'fileable_type' => 'comment', 'fileable_id' => $reply_ids ] );

        /**
         * Fires once before a comment's replies are deleted with it.
         *
         * @param int[]   $reply_ids
         * @param Comment $comment   The parent comment.
         */
        do_action( 'wedevs_pm_comment_replies_delete', $reply_ids, $comment );

        $this->store->delete_where( [ 'id' => $reply_ids ] );
    }

    /**
     * Whether the item is private and hidden from the current user, as its
     * thread is in index() and show(): its creator still sees it.
     *
     * @param string $type Commentable type.
     * @param mixed  $id   Commentable id.
     *
     * @return bool
     */
    private static function commentable_hidden( $type, $id ) {
        $id     = is_scalar( $id ) ? intval( $id ) : 0;
        $stores = [
            'task'             => Task_Store::class,
            'task_list'        => Task_List_Store::class,
            'milestone'        => Milestone_Store::class,
            'discussion_board' => Discussion_Board_Store::class,
            'file'             => File_Store::class,
        ];

        if ( ! isset( $stores[ $type ] ) || ! in_array( $id, Privacy::hidden_ids( $type ), true ) ) {
            return false;
        }

        $item = ( new $stores[ $type ]() )->read( $id );

        return ! $item || (int) $item->created_by !== get_current_user_id();
    }

    /**
     * Whether the item a comment is posted on belongs to the project.
     *
     * Types this plugin does not own (e.g. Pro sprints) are left to the
     * `wedevs_pm_commentable_in_project` filter.
     */
    private function commentable_in_project( $type, $id, $project_id ) {
        if ( ! is_string( $type ) ) {
            return false;
        }

        $id = is_scalar( $id ) ? intval( $id ) : 0;

        switch ( $type ) {
            case 'task':
                $found = (bool) ( new Task_Store() )->in_project( $id, $project_id );
                break;

            case 'task_list':
                $found = (bool) ( new Task_List_Store() )->in_project( $id, $project_id );
                break;

            case 'discussion_board':
                $found = (bool) ( new Discussion_Board_Store() )->in_project( $id, $project_id );
                break;

            case 'milestone':
                $found = (bool) ( new Milestone_Store() )->in_project( $id, $project_id );
                break;

            case 'file':
                $found = (bool) ( new File_Store() )->in_project( $id, $project_id );
                break;

            case 'project':
                $found = $id === intval( $project_id );
                break;

            // An unknown type names nothing in this project; add-ons allow theirs through the filter below.
            default:
                $found = false;
        }

        return (bool) apply_filters( 'wedevs_pm_commentable_in_project', $found, $type, $id, $project_id );
    }

    public function update( WP_REST_Request $request ) {
        // Grab non-empty inputs
        $data = $this->extract_non_empty_values( $request );

        // Who made a comment is not editable.
        unset( $data['created_by'], $data['updated_by'] );

        // Grab file data inputs
        $media_data = $request->get_file_params();

        // An array of files
        $files = array_key_exists( 'files', $media_data ) ? $media_data['files'] : null;

        // An array of file ids that needs to be deleted
        $files_to_delete = $request->get_param( 'files_to_delete' );

        $project_id = intval( $this->url_param( $request, 'project_id' ) );

        // Bind the comment to the gated project (IDOR guard).
        $comment = $this->store->in_project( $this->url_param( $request, 'comment_id' ), $project_id );

        if ( ! $comment ) {
            return new \WP_Error( 'pm_comment', __( 'Comment not found in this project.', 'wedevs-project-manager' ), [ 'status' => 404 ] );
        }

        // What a comment is on never changes: a value other than the stored one is dropped (an equal one is echoed back).
        foreach ( [ 'commentable_id', 'commentable_type', 'project_id' ] as $key ) {
            if ( array_key_exists( $key, $data ) && ! ( is_scalar( $data[ $key ] ) && (string) $data[ $key ] === (string) $comment->get_prop( $key ) ) ) {
                unset( $data[ $key ] );
            }
        }

        $size_error = $files ? \WeDevs\PM\Core\File_System\File_System::size_limit_error( $files ) : '';

        if ( $size_error ) {
            return new \WP_Error( 'pm_file_too_large', $size_error, [ 'status' => 400 ] );
        }

        if ( $files && ! current_user_can( 'pm_create_file', $project_id ) ) {
            return new \WP_Error( 'pm_comment', __( 'You have no permission to upload files.', 'wedevs-project-manager' ), [ 'status' => 403 ] );
        }

        // The response lists the files the comment had before this request, as it always did.
        $old_files = ( new File_Store() )->attached_to( 'comment', $comment->get_id() );
        $comment   = $this->store->update_item( $comment, $data );

        if ( $files ) {
            $this->attach_files( $comment, $files );
        }

        if ( $files_to_delete ) {
            $this->detach_files( $comment, $files_to_delete );
        }

        $message = [
            'message' => __( 'A comment has been updated successfully.', 'wedevs-project-manager' ),
            'activity' => $this->last_activity( $comment->commentable_type, $comment->commentable_id  ),
        ];

        $response = $this->item_response( self::prepare_comment( $comment, '', null, $old_files ), $message );
        do_action( 'wedevs_cpm_comment_update', $comment->id, $request->get_param('project_id'), $response );
        do_action( 'wedevs_pm_after_update_comment', $response, $request->get_params());
        return $response;
    }

    public function destroy( WP_REST_Request $request ) {
        // Bind the comment to the gated project (IDOR guard).
        $comment = $this->store->in_project( $this->url_param( $request, 'comment_id' ), $this->url_param( $request, 'project_id' ) );

        if ( ! $comment ) {
            wp_send_json_error( [ 'message' => __( 'Comment not found in this project.', 'wedevs-project-manager' ) ], 404 );
        }
        
        $resource_type = $comment->commentable_type;
        $resource_id = $comment->commentable_id;

        do_action( 'wedevs_cpm_comment_delete', $comment, false );
        $this->delete_replies( $comment );
        $this->detach_files( $comment );
        $this->store->delete( $comment->get_id() );

        $message = [
            'message' => __( 'A comment has been deleted successfully.', 'wedevs-project-manager' ),
            'activity' => $this->last_activity( $resource_type, $resource_id ),
        ];

        return $message;
    }

    /**
     * The comments on an item, oldest first, each with its replies, as an
     * include of the item: { data: [...] }, plus meta.pagination when paged.
     *
     * @param string $commentable_type Item type.
     * @param int    $commentable_id   Item id.
     * @param string $scope            Include path of the comments, e.g. 'comments.'.
     * @param int    $per_page         Page size, 0 for all.
     * @param int    $page             1-based page.
     * @param bool   $with_replies     Load the replies with the page; otherwise a
     *                                 requested replies include is paged per comment.
     *
     * @return array
     */
    public static function thread( $commentable_type, $commentable_id, $scope, $per_page = 0, $page = 1, $with_replies = true ) {
        $store    = new Comment_Store();
        $page     = max( 1, (int) $page );
        $comments = $store->paginate( [ 'commentable_type' => $commentable_type, 'commentable_id' => $commentable_id ], $per_page, $page, '`created_at` ASC' );
        $replies  = $with_replies ? $store->replies_of( array_map( function ( $comment ) {
            return $comment->get_id();
        }, $comments['items'] ) ) : [];

        $thread = [
            'data' => self::prepare_comments( $comments['items'], $scope, $with_replies ? $replies : null ),
        ];

        if ( $per_page > 0 ) {
            $thread['meta'] = [ 'pagination' => self::pagination( $comments['total'], count( $comments['items'] ), $per_page, $page ) ];
        }

        return $thread;
    }

    /**
     * Comments as prepare_comment() answers them, their files (and their
     * replies' files) and users read for all of them at once.
     *
     * @param Comment[]  $comments Comments.
     * @param string     $scope    Include path of each comment.
     * @param array|null $replies  Comment id => replies, or null to page them on request.
     *
     * @return array[]
     */
    public static function prepare_comments( array $comments, $scope = '', $replies = null ) {
        return Prefetch::run( function () use ( $comments, $scope, $replies ) {
            $all = $comments;

            foreach ( (array) $replies as $list ) {
                $all = array_merge( $all, $list );
            }

            $ids   = [];
            $users = [];
            $files = [];

            foreach ( $all as $comment ) {
                $ids[] = $comment->get_id();
                array_push( $users, $comment->created_by, $comment->updated_by );
            }

            Prefetch::want( 'comment.files', $ids );

            foreach ( $ids as $id ) {
                $files = array_merge( $files, self::files_of( $id ) );
            }

            File_Controller::want_files( $files );
            User_Response::prime( $users );

            return array_map( function ( $comment ) use ( $scope, $replies ) {
                return self::prepare_comment( $comment, $scope, null === $replies ? null : $replies[ $comment->get_id() ] );
            }, $comments );
        } );
    }

    /**
     * A comment's files (File_Store::attached_to()).
     *
     * @param int $comment_id Comment id.
     *
     * @return \WeDevs\PM\File\Models\File[]
     */
    private static function files_of( $comment_id ) {
        return Prefetch::get( 'comment.files', $comment_id, function ( $ids ) {
            return ( new File_Store() )->attached_to_many( 'comment', $ids );
        }, [] );
    }

    /**
     * A comment as the screens read it, also nested in tasks, lists and
     * discussions.
     *
     * @param Comment      $comment Comment.
     * @param string       $scope   Include path of the comment ('' at the top, 'comments.' inside a task).
     * @param Comment[]|null $replies Its replies when loaded with its page; null pages them on request.
     * @param array|null   $files   Its files when already read.
     *
     * @return array
     */
    public static function prepare_comment( Comment $comment, $scope = '', $replies = null, $files = null ) {
        $store = new Comment_Store();
        $id    = $comment->get_id();

        if ( 'comment' === $comment->commentable_type ) {
            // Replies are one level deep, so a reply never has replies of its own.
            $total_replies = 0;
        } elseif ( null !== $replies ) {
            $total_replies = count( $replies );
        } else {
            $total_replies = $store->count( [ 'where' => [ 'commentable_type' => 'comment', 'commentable_id' => $id ] ] );
        }

        $data = [
            'id'               => $id,
            'content'          => apply_filters( 'wedevs_pm_comment_content_visibility', wedevs_pm_get_content( $comment->content ), (int) $comment->project_id ),
            'commentable_type' => $comment->commentable_type,
            'commentable_id'   => $comment->commentable_id,
            'created_at'       => wedevs_pm_format_date( $comment->created_at ),
            'updated_at'       => wedevs_pm_format_date( $comment->updated_at ),
            'project_id'       => (int) $comment->project_id,
            'meta'       => [
                'total_replies' => $total_replies,
            ],
        ];

        $includes = self::includes( 'wedevs_pm_comment_transformer_default_includes', [ 'files', 'creator', 'updater' ], [ 'replies' ], $scope );

        foreach ( $includes as $include ) {
            switch ( $include ) {
                case 'files':
                    $files         = null === $files ? self::files_of( $id ) : $files;
                    $data['files'] = [ 'data' => array_map( [ File_Controller::class, 'prepare_file' ], $files ) ];
                    break;

                case 'creator':
                case 'updater':
                    $data[ $include ] = User_Response::item( 'creator' === $include ? $comment->created_by : $comment->updated_by );
                    break;

                case 'replies':
                    $data['replies'] = self::replies( $comment, $scope . 'replies.', $replies );
                    break;
            }
        }

        return $data;
    }

    /**
     * The replies include: the loaded replies, or one page of them (?reply_page=).
     *
     * @param Comment        $comment Comment.
     * @param string         $scope   Include path of the replies.
     * @param Comment[]|null $replies Loaded replies.
     *
     * @return array
     */
    private static function replies( Comment $comment, $scope, $replies ) {
        $prepare = function ( $reply ) use ( $scope ) {
            return self::prepare_comment( $reply, $scope );
        };

        if ( null !== $replies ) {
            return [ 'data' => array_map( $prepare, $replies ) ];
        }

        $per_page = (int) wedevs_pm_config( 'app.comment_per_page' );
        $page     = WP_Router::$request ? WP_Router::$request->get_param( 'reply_page' ) : 1;
        $page     = max( 1, is_scalar( $page ) ? (int) $page : 1 );
        $found    = ( new Comment_Store() )->paginate( [ 'commentable_type' => 'comment', 'commentable_id' => $comment->get_id() ], $per_page, $page, '`created_at` ASC, `id` ASC' );

        return [
            'data' => array_map( $prepare, $found['items'] ),
            'meta' => [ 'pagination' => self::pagination( $found['total'], count( $found['items'] ), $per_page, $page, 'reply_page' ) ],
        ];
    }
}
