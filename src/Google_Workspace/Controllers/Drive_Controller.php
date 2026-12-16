<?php
namespace WeDevs\PM\Google_Workspace\Controllers;

use WP_REST_Request;
use WeDevs\PM\Google_Workspace\Google_Service;
use WeDevs\PM\Google_Workspace\DataStore\Google_Drive_File_Store;
use WeDevs\PM\Task\DataStore\Task_Store;
use WeDevs\PM\Comment\DataStore\Comment_Store;
use WeDevs\PM\Discussion_Board\DataStore\Discussion_Board_Store;
use WeDevs\PM\File\DataStore\File_Store;
use WeDevs\PM\Activity\DataStore\Activity_Store;
use WeDevs\PM\Common\Privacy;
use WeDevs\PM\REST\RestController;

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Hands the user their own access token + Picker keys, and stores file
 * references (drive.file scope) attached to tasks. No file content is copied.
 */
class Drive_Controller extends RestController {

    /**
     * Register this controller's REST routes (pm/v2).
     *
     * @return void
     */
    public function register_routes() {
        $this->route( 'GET', 'google-workspace/drive/picker-config', 'picker_config', [ \WeDevs\PM\Core\Permissions\Authentic::class ] );
        $this->route( 'GET', 'projects/{project_id}/google-workspace/access', 'get_access', [ \WeDevs\PM\Core\Permissions\Project_Settings_Page_Access::class ] );
        $this->route( 'POST', 'projects/{project_id}/google-workspace/access', 'save_access', [ \WeDevs\PM\Core\Permissions\Project_Settings_Page_Access::class ] );
        $this->route( 'GET', 'projects/{project_id}/google-workspace/can-use', 'can_use', [ \WeDevs\PM\Core\Permissions\Access_Project::class ] );
        $this->route( 'GET', 'projects/{project_id}/google-drive', 'index', [ \WeDevs\PM\Core\Permissions\Access_Project::class ] );
        $this->route( 'POST', 'projects/{project_id}/google-drive', 'attach', [ \WeDevs\PM\Core\Permissions\Access_Project::class ] );
        $this->route( 'DELETE', 'projects/{project_id}/google-drive/{id}', 'destroy', [ \WeDevs\PM\Core\Permissions\Access_Project::class ] );
        $this->route( 'GET', 'projects/{project_id}/tasks/{task_id}/google-drive', 'index', [ \WeDevs\PM\Core\Permissions\Access_Project::class ] );
        $this->route( 'POST', 'projects/{project_id}/tasks/{task_id}/google-drive', 'attach', [ \WeDevs\PM\Core\Permissions\Access_Project::class ] );
    }


    /** GET google-workspace/drive/picker-config */
    public function picker_config( WP_REST_Request $request ) {
        if ( ! Google_Service::drive_enabled() ) {
            return new \WP_Error( 'pm_google_drive_disabled', __( 'Google Drive integration is disabled.', 'wedevs-project-manager' ), [ 'status' => 403 ] );
        }

        if ( ! Google_Service::picker_ready() ) {
            return new \WP_Error( 'pm_google_not_ready', __( 'Google Picker is not fully configured. An administrator must add the API key and App ID.', 'wedevs-project-manager' ), [ 'status' => 400 ] );
        }

        $access_token = Google_Service::get_access_token( get_current_user_id() );
        if ( empty( $access_token ) ) {
            return new \WP_Error( 'pm_google_not_connected', __( 'Connect your Google account first.', 'wedevs-project-manager' ), [ 'status' => 401 ] );
        }

        return [
            'data' => [
                'access_token' => $access_token,
                'api_key'      => Google_Service::get_api_key(),
                'app_id'       => Google_Service::get_app_id(),
            ],
        ];
    }

    /** GET projects/{project_id}/tasks/{task_id}/google-drive */
    /**
     * Resolve the polymorphic target from the request. Prefers
     * attachable_type/attachable_id; falls back to task_id (legacy task route).
     *
     * @return array{0:string,1:int}
     */
    private function resolve_attachable( WP_REST_Request $request ) {
        $type = sanitize_text_field( (string) $request->get_param( 'attachable_type' ) );
        $id   = (int) $request->get_param( 'attachable_id' );

        if ( $type === '' ) {
            $task_id = (int) $request->get_param( 'task_id' );
            if ( $task_id ) {
                return [ 'task', $task_id ];
            }
        }

        // Whitelist supported entity types.
        $allowed = [ 'task', 'comment', 'discussion', 'project', 'file' ];
        if ( ! in_array( $type, $allowed, true ) ) {
            $type = '';
        }

        return [ $type, $id ];
    }

    /**
     * Resolve the real project that owns a polymorphic attachable target.
     * Returns 0 when the target does not exist, is a private item the user may
     * not see, or the type is not verifiable.
     */
    private function attachable_project_id( $type, $id ) {
        $id = (int) $id;

        if ( ! $id ) {
            return 0;
        }

        switch ( $type ) {
            case 'task':
                $model = ( new Task_Store() )->read( $id );
                return $model && ! Privacy::hides( 'task', $model ) ? (int) $model->project_id : 0;

            case 'comment':
                $model = ( new Comment_Store() )->read( $id );
                return $model && ! in_array( $id, Privacy::hidden_comments(), true ) ? (int) $model->project_id : 0;

            case 'discussion':
                $model = ( new Discussion_Board_Store() )->read( $id );
                return $model && ! Privacy::hides( 'discussion_board', $model ) ? (int) $model->project_id : 0;

            case 'file':
                $model = ( new File_Store() )->read( $id );
                return $model && ! Privacy::hides( 'file', $model ) ? (int) $model->project_id : 0;

            case 'project':
                return $id;

            default:
                return 0;
        }
    }

    /**
     * Adding or removing a Drive file changes its item: whoever may edit it
     * (its creator or a project manager); project-level files need a project manager.
     */
    private function can_manage_attachable( $type, $id, $project_id ) {
        if ( current_user_can( 'pm_manage_project', $project_id ) ) {
            return true;
        }

        $caps = [
            'task'       => 'pm_edit_task',
            'comment'    => 'pm_edit_comment',
            'discussion' => 'pm_edit_discussion',
            'file'       => 'pm_edit_file',
        ];

        return isset( $caps[ $type ] ) && current_user_can( $caps[ $type ], $id, $project_id );
    }

    public function index( WP_REST_Request $request ) {
        $project_id        = (int) $request->get_param( 'project_id' );
        list( $type, $id ) = $this->resolve_attachable( $request );

        if ( $type === '' ) {
            return [ 'data' => [] ];
        }

        $owner_project_id = $this->attachable_project_id( $type, $id );
        if ( ! $owner_project_id || $owner_project_id !== $project_id ) {
            return new \WP_Error( 'pm_google_forbidden', __( 'This attachment target does not belong to the current project.', 'wedevs-project-manager' ), [ 'status' => 403 ] );
        }

        $files = ( new Google_Drive_File_Store() )->query( [
            'where'   => [
                'attachable_type' => $type,
                'attachable_id'   => $id,
                'project_id'      => $project_id,
            ],
            'orderby' => 'created_at',
            'order'   => 'DESC',
        ] );

        return [ 'data' => $this->transform_collection( $files ) ];
    }

    /** GET projects/{project_id}/google-workspace/access — manager: read role access */
    public function get_access( WP_REST_Request $request ) {
        $project_id = (int) $request->get_param( 'project_id' );
        return [ 'data' => Google_Service::project_drive_access( $project_id ) ];
    }

    /** POST projects/{project_id}/google-workspace/access — manager: save role access */
    public function save_access( WP_REST_Request $request ) {
        $project_id = (int) $request->get_param( 'project_id' );
        Google_Service::save_project_drive_access(
            $project_id,
            filter_var( $request->get_param( 'co_worker' ), FILTER_VALIDATE_BOOLEAN ),
            filter_var( $request->get_param( 'client' ), FILTER_VALIDATE_BOOLEAN )
        );
        return [ 'data' => Google_Service::project_drive_access( $project_id ) ];
    }

    /** GET projects/{project_id}/google-workspace/can-use — current user gate */
    public function can_use( WP_REST_Request $request ) {
        $project_id = (int) $request->get_param( 'project_id' );
        return [ 'data' => [ 'can_use' => Google_Service::user_can_use_drive( $project_id ) ] ];
    }

    public function attach( WP_REST_Request $request ) {
        $project_id        = (int) $request->get_param( 'project_id' );
        $file              = $request->get_param( 'file' );
        list( $type, $id ) = $this->resolve_attachable( $request );

        if ( ! Google_Service::user_can_use_drive( $project_id ) ) {
            return new \WP_Error( 'pm_google_forbidden', __( 'You are not allowed to attach Google Drive files in this project.', 'wedevs-project-manager' ), [ 'status' => 403 ] );
        }

        if ( $type === '' || ! $id ) {
            return new \WP_Error( 'pm_google_bad_request', __( 'Invalid attachment target.', 'wedevs-project-manager' ), [ 'status' => 422 ] );
        }

        $owner_project_id = $this->attachable_project_id( $type, $id );
        if ( ! $owner_project_id || $owner_project_id !== $project_id ) {
            return new \WP_Error( 'pm_google_forbidden', __( 'This attachment target does not belong to the current project.', 'wedevs-project-manager' ), [ 'status' => 403 ] );
        }

        if ( $type === 'comment' && ! Google_Service::drive_comments_enabled() ) {
            return new \WP_Error( 'pm_google_forbidden', __( 'Google Drive in comments is turned off.', 'wedevs-project-manager' ), [ 'status' => 403 ] );
        }

        // A task's assignees work on it, so they may add files to it too.
        $works_on_task = 'task' === $type && current_user_can( 'pm_complete_task', $id, $project_id );

        if ( ! $works_on_task && ! $this->can_manage_attachable( $type, $id, $project_id ) ) {
            return new \WP_Error( 'pm_google_forbidden', 'comment' === $type ? __( 'You can only attach Drive files to your own comment.', 'wedevs-project-manager' ) : __( 'You have no permission to change the Drive files of this item.', 'wedevs-project-manager' ), [ 'status' => 403 ] );
        }

        if ( empty( $file ) || empty( $file['id'] ) ) {
            return new \WP_Error( 'pm_google_bad_request', __( 'No file provided.', 'wedevs-project-manager' ), [ 'status' => 422 ] );
        }

        $store    = new Google_Drive_File_Store();
        $existing = $store->find_first( [
            'attachable_type' => $type,
            'attachable_id'   => $id,
            'file_id'         => $file['id'],
        ] );
        if ( $existing ) {
            return [ 'data' => $this->transform( $existing ) ];
        }

        $row = $store->create_item( [
            'project_id'      => $project_id,
            'task_id'         => $type === 'task' ? $id : null,
            'attachable_type' => $type,
            'attachable_id'   => $id,
            'user_id'         => get_current_user_id(),
            'file_id'         => sanitize_text_field( $file['id'] ),
            'name'            => isset( $file['name'] ) ? sanitize_text_field( $file['name'] ) : '',
            'mime_type'       => isset( $file['mimeType'] ) ? sanitize_text_field( $file['mimeType'] ) : '',
            'icon_link'       => isset( $file['iconLink'] ) ? esc_url_raw( $file['iconLink'] ) : '',
            'thumbnail_link'  => isset( $file['thumbnailLink'] ) ? esc_url_raw( $file['thumbnailLink'] ) : '',
            'web_view_link'   => isset( $file['webViewLink'] ) ? esc_url_raw( $file['webViewLink'] ) : '',
            'modified_time'   => isset( $file['modifiedTime'] ) ? sanitize_text_field( $file['modifiedTime'] ) : '',
        ] );

        if ( ! $row ) {
            return new \WP_Error( 'pm_google_save_failed', __( 'The Drive file could not be saved.', 'wedevs-project-manager' ), [ 'status' => 500 ] );
        }

        do_action( 'pm_google_drive_file_attached', $row, $type, $id, $project_id );

        if ( $type === 'task' ) {
            $this->log_task_activity( 'attach_drive_file', 'create', $id, $project_id, [
                'file_name' => $row->name,
                'file_url'  => $row->web_view_link,
                'has_drive' => true,
            ] );
        }

        return [ 'data' => $this->transform( $row ) ];
    }

    /** DELETE projects/{project_id}/google-drive/{id} */
    public function destroy( WP_REST_Request $request ) {
        $project_id = (int) $request->get_param( 'project_id' );
        $id         = (int) $request->get_param( 'id' );

        if ( ! Google_Service::user_can_use_drive( $project_id ) ) {
            return new \WP_Error( 'pm_google_forbidden', __( 'You are not allowed to remove Google Drive files in this project.', 'wedevs-project-manager' ), [ 'status' => 403 ] );
        }

        $store = new Google_Drive_File_Store();
        $row   = $store->in_project( $id, $project_id );
        if ( $row ) {
            // Whoever attached the file may take it off again.
            $own = (int) $row->user_id === get_current_user_id();

            if ( ! $own && ! $this->can_manage_attachable( $row->attachable_type, $row->attachable_id, $project_id ) ) {
                return new \WP_Error( 'pm_google_forbidden', 'comment' === $row->attachable_type ? __( 'You can only remove Drive files from your own comment.', 'wedevs-project-manager' ) : __( 'You have no permission to change the Drive files of this item.', 'wedevs-project-manager' ), [ 'status' => 403 ] );
            }
            do_action( 'pm_google_drive_file_detached', $row );

            if ( $row->attachable_type === 'task' ) {
                $this->log_task_activity( 'detach_drive_file', 'delete', (int) $row->attachable_id, $project_id, [
                    'file_name' => $row->name,
                ] );
            }

            $store->delete( $row->id );
        }

        return [ 'data' => [ 'id' => $id, 'deleted' => true ] ];
    }

    /** Activity rows the Activities page, Progress and the dashboard already label. */
    private function log_task_activity( $action, $action_type, $task_id, $project_id, $meta ) {
        $task = ( new Task_Store() )->read( $task_id );

        ( new Activity_Store() )->create_item( [
            'actor_id'      => get_current_user_id(),
            'action'        => $action,
            'action_type'   => $action_type,
            'resource_id'   => (int) $task_id,
            'resource_type' => 'task',
            'meta'          => array_merge( [ 'task_title' => $task ? $task->title : '' ], $meta ),
            'project_id'    => (int) $project_id,
        ] );
    }

    private function transform_collection( $rows ) {
        $out = [];
        foreach ( $rows as $row ) {
            $out[] = $this->transform( $row );
        }
        return $out;
    }

    private function transform( $row ) {
        $user = $row->user_id ? get_userdata( $row->user_id ) : null;

        return [
            'id'             => (int) $row->id,
            'file_id'        => $row->file_id,
            'name'           => $row->name,
            'mime_type'      => $row->mime_type,
            'icon_link'      => $row->icon_link,
            'thumbnail_link' => $row->thumbnail_link,
            'web_view_link'  => $row->web_view_link,
            'modified_time'  => $row->modified_time,
            'user_id'        => (int) $row->user_id,
            'added_by_name'  => $user ? $user->display_name : '',
            'added_by_avatar'=> $row->user_id ? get_avatar_url( $row->user_id, [ 'size' => 32 ] ) : '',
        ];
    }
}
