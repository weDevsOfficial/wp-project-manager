<?php

use WeDevs\PM\Pusher\Core\Pusher\Pusher;
use WeDevs\PM\Task\Helper\Task;
use WeDevs\PM\Task_List\Helper\Task_List;
use WeDevs\PM\Project\Helper\Project;
use WeDevs\PM\Discussion_Board\DataStore\Discussion_Board_Store;

/**
 * Whether Pusher notification links should target the WP admin backend.
 * Reads the `pusher_link_to_backend` setting; falls back to backend when
 * no front-end project page is configured.
 *
 * @return bool
 */
function wedevs_pm_pusher_is_admin_request() {
    $setting = wedevs_pm_get_setting( 'pusher_link_to_backend' );

    if ( $setting !== null ) {
        return filter_var( $setting, FILTER_VALIDATE_BOOLEAN );
    }

    $pages = get_option( 'pm_pages', [] );
    return empty( $pages['project'] );
}

function wedevs_pm_pusher_normalize_user_ids( $value ) {
    if ( empty( $value ) ) {
        return [];
    }

    $ids = is_array( $value )
        ? array_map( 'intval', $value )
        : array_map( 'intval', explode( ',', (string) $value ) );

    $ids = array_filter( $ids, static function ( $id ) {
        return $id > 0;
    } );

    return array_values( array_unique( $ids ) );
}

function wedevs_pm_pusher_has_task_update_content( $model, $old = null ) {

    $content  = [];
    $original = $old ? $old->to_array() : $model->to_array();
    // Changed columns, as the ORM's getDirty() gave them at the updated event.
    $dirty    = array_filter( $model->to_array(), function ( $value, $key ) use ( $original ) {
        return ! array_key_exists( $key, $original ) || (string) $value !== (string) $original[ $key ];
    }, ARRAY_FILTER_USE_BOTH );

    foreach ( $dirty as $key => $value ) {
        switch ( $key ) {
            case 'title':
                $content['title'] = $value;
                break;

            case 'description':
                $content['description'] = $value;
                break;

            case 'due_date':
                $formated_due = wedevs_pm_format_date( $value );
                $original_due = gmdate( 'Y-m-d', strtotime( $original['due_date'] ) );
                $updated_due  = gmdate( 'Y-m-d', strtotime( $formated_due['date'] ) );

                if ( $original_due != $updated_due ) {
                    $content['due_date'] = $formated_due['date'];
                }
                break;
        }
    }

    return $content;
}

function wedevs_pm_pusher_before_assignees( $task, $assignees ) {
    if ( ! wedevs_pm_pusher_is_event_enabled( 'task_assign' ) ) {
        return;
    }

    $is_admin      = wedevs_pm_pusher_is_admin_request();
    $task          = wedevs_pm_get_task( $task->id );
    $task          = $task['data'];
    $task_user_ids = wp_list_pluck( $task['assignees']['data'], 'id' );

    $id_diff = array_diff( $assignees, $task_user_ids );

    $task_title = $task['title'];
    $url     = wedevs_pm_get_task_url( $task['project_id'], $task['task_list']['data']['id'], $task['id'], $is_admin );
    
    $message = sprintf( '%s <a class="pm-pro-pusher-anchor" class="pm-pro-pusher-anchor" target="_blank" href="' . $url . '">%s</a>', __( "You've been assigned a new", 'wedevs-project-manager' ), __( 'task', 'wedevs-project-manager' ) );
    $nc_message = sprintf( '%1$s <strong>%2$s</strong> %3$s', __( "You've assigned in", 'wedevs-project-manager' ), $task_title, __( 'task', 'wedevs-project-manager' ) );
    
    $event    = wedevs_pm_pusher_get_event( 'task_update' );
    $channels = [];

    foreach ( $id_diff as $user_id ) {
        if ( get_current_user_id() ==  $user_id ) {
            continue;
        }

        $channels[] = wedevs_pm_pusher_channel( $user_id );

        wedevs_pm_wp_notification_center( 
            get_current_user_id(), 
            $user_id, 
            wp_kses_post( htmlspecialchars_decode( $nc_message ) ),
            $url 
        );
    }

    if ( empty( $channels ) ) {
        return;
    }

    Pusher::trigger( $channels, $event, array(
        'title'   => '',
        'message' => wp_kses_post( htmlspecialchars_decode( $message ) )
    ));
}

//For task update status
function wedevs_pm_pusher_update_task_status( $new, $old, $task ) {
    if ( ! wedevs_pm_pusher_is_event_enabled( 'task_status' ) ) {
        return;
    }

    $is_admin = wedevs_pm_pusher_is_admin_request();
    $task     = wedevs_pm_get_task( $task->id );
    $task     = $task['data'];
    $status   = $task['status'];

    $task_title     = $task['title'];
    $task_url       = wedevs_pm_get_task_url( $task['project_id'], $task['task_list']['data']['id'], $task['id'], $is_admin );

    if ( $status == 'complete' ) {
        $message = sprintf( '<a class="pm-pro-pusher-anchor" target="_blank" style="color: #fff; text-decoration: underline;" href="%s">%s</a> %s', $task_url, __( 'Task', 'wedevs-project-manager' ), __( 'has been completed', 'wedevs-project-manager' ) );
        $nc_message = sprintf( '<strong>%1$s</strong> %2$s', $task_title, __( 'has been completed', 'wedevs-project-manager' ) );
    }

    if ( $status == 'incomplete' ) {
        $message = sprintf( '<a class="pm-pro-pusher-anchor" target="_blank" style="color: #fff; text-decoration: underline;" href="%s">%s</a> %s', $task_url, __( 'Task', 'wedevs-project-manager' ) , __( 'has been re-opened', 'wedevs-project-manager' ) );
        $nc_message = sprintf( '<strong>%1$s</strong> %2$s', $task_title, __( 'has been re-opened', 'wedevs-project-manager' ) );
    }

    $event    = wedevs_pm_pusher_get_event( 'task_update' );
    $channels = [];

    foreach ( $task['assignees']['data'] as $key => $user ) {
        if ( get_current_user_id() ==  $user['id'] ) {
            continue;
        }

        $channels[] = wedevs_pm_pusher_channel( $user['id'] );

        wedevs_pm_wp_notification_center(
            get_current_user_id(),
            $user['id'],
            wp_kses_post( htmlspecialchars_decode( $nc_message ) ),
            $task_url
        );
    }

    if ( empty( $channels ) ) {
        return;
    }

    Pusher::trigger( $channels, $event, array(
        'title'   => wp_kses_post( htmlspecialchars_decode( $message ) ),
        'message' => ''
    ));
}

function wedevs_pm_pusher_update_task( $model, $old = null ) {
    if ( ! wedevs_pm_pusher_is_event_enabled( 'task_update' ) ) {
        return;
    }

    $class_name = basename( str_replace( '\\', '/', is_object( $model ) ? get_class( $model ) : $model ) );

    if ( $class_name != 'Task' ) {
        return;
    }

    $task     = wedevs_pm_get_task( $model->id );
    $task     = $task['data'];

    $content = wedevs_pm_pusher_has_task_update_content( $model, $old );

    foreach ( $content as $cont_type => $cont_value ) {
        if ( empty( $cont_value ) ) {
            unset( $content[$cont_type] );
        }
    }

    if ( empty( $content ) ) {
        return;
    }

    $is_admin = wedevs_pm_pusher_is_admin_request();
    $url      = wedevs_pm_get_task_url( $task['project_id'], $task['task_list']['data']['id'], $task['id'], $is_admin );

    if ( count( $content ) == 1 ) {

        if ( ! empty( $content['title'] )  ) {
            $update_key = __( 'title', 'wedevs-project-manager' );
        } else if( ! empty( $content['description'] ) ) {
            $update_key = __( 'description', 'wedevs-project-manager' );
        } else if( ! empty( $content['due_date'] ) ) {
            $update_key = __( 'due date', 'wedevs-project-manager' );
        }

        $message  = sprintf( '%s <a class="pm-pro-pusher-anchor" target="_blank" style="color: #fff; text-decoration: underline;" href="' . $url . '">%s</a> %s', __( 'Task', 'wedevs-project-manager' ), $update_key, __('has been updated', 'wedevs-project-manager') );
        $nc_message  = sprintf( '<strong>%1$s</strong> %2$s %3$s', $task['title'], $update_key, __('has been updated', 'wedevs-project-manager') );
    } else {
        $message  = sprintf( '<a class="pm-pro-pusher-anchor" target="_blank" style="color: #fff; text-decoration: underline;" href="' . $url . '">%s</a> %s', __( 'Task', 'wedevs-project-manager' ), __( 'has been updated', 'wedevs-project-manager' ) );
        $nc_message  = sprintf( '<strong>%1$s</strong> %2$s', $task['title'], __('has been updated', 'wedevs-project-manager') );
    }

    $event    = wedevs_pm_pusher_get_event( 'task_update' );
    $channels = [];

    foreach ( $task['assignees']['data'] as $key => $user ) {
        if ( get_current_user_id() ==  $user['id'] ) {
            continue;
        }

        $channels[] = wedevs_pm_pusher_channel( $user['id'] );

        wedevs_pm_wp_notification_center(
            get_current_user_id(),
            $user['id'],
            wp_kses_post( htmlspecialchars_decode( $nc_message ) ),
            $url
        );
    }

    if ( empty( $channels ) ) {
        return;
    }

    Pusher::trigger( $channels, $event, array(
        'title'   => wp_kses_post( htmlspecialchars_decode( $message ) ),
        'message' => ''
    ));
}

function wedevs_pm_pusher_after_new_comment( $comment, $params ) {
    if ( ! wedevs_pm_pusher_is_event_enabled( 'comment_new' ) ) {
        return;
    }

    $type = $comment['data']['commentable_type'];
    $creator = $comment['data']['creator']['data']['display_name'];
    $title = '';

    // A reply points at its thread's task, list, file or discussion.
    if ( 'comment' === $type ) {
        $root = ( new \WeDevs\PM\Comment\DataStore\Comment_Store() )->parent_comment( intval( $params['commentable_id'] ) );

        if ( ! $root ) {
            return;
        }

        $type                     = $root->commentable_type;
        $params['commentable_id'] = $root->commentable_id;
    }

    switch ( $type ) {
        case 'task_list':
            $task_list = Task_List::get_results([ 'id' =>  $params['commentable_id']]);
            $title     = $task_list['data']['title'];

            $url       = wedevs_pm_pusher_task_list_url( $params['project_id'], $params['commentable_id'] );
            $on        = __( 'task list', 'wedevs-project-manager' );
            break;

        case 'task':
            // The store also reads sub-tasks, which the task helper leaves out.
            $task  = ( new \WeDevs\PM\Task\DataStore\Task_Store() )->read( intval( $params['commentable_id'] ) );
            $title = $task ? $task->title : '';

            $url   = wedevs_pm_pusher_task_url( $params['project_id'], false, $params['commentable_id'] );
            $on    = __( 'task', 'wedevs-project-manager' );
            break;

        case 'file':

            $url = wedevs_pm_pusher_file_url( $params['project_id'], $params['commentable_id'] );
            $title = $on = __( 'file', 'wedevs-project-manager' );
            break;

        case 'discussion_board':
            $discuss = ( new Discussion_Board_Store() )->read( $params['commentable_id'] );
            $title     = $discuss ? $discuss->title : '';

            $url = wedevs_pm_pusher_message_url( $params['project_id'], $params['commentable_id'] );
            $on = __( 'discussion board', 'wedevs-project-manager' );
            break;

        // Milestones and other types have no page to link to: no notification.
        default:
            return;
    }

    $event    = wedevs_pm_pusher_get_event( 'new_comment' );
    $channels = [];

    $users = wedevs_pm_pusher_normalize_user_ids( $params['notify_users'] ?? null );

    $message = sprintf(
        '%s %s <a class="pm-pro-pusher-anchor" target="_blank" style="color: #fff; text-decoration: underline;" href="%s">%s</a>',
        ucfirst( $creator ),
        __( 'commented on a', 'wedevs-project-manager' ),
        $url,
        $on
    );

    $nc_message = sprintf(
        '<strong>%1$s</strong> %2$s <strong>%3$s</strong>',
        ucfirst( $creator ),
        __( 'commented on a', 'wedevs-project-manager' ),
        $title
    );

    foreach ( $users as $user_id ) {
        if ( get_current_user_id() ==  $user_id ) {
            continue;
        }

        $channels[] = wedevs_pm_pusher_channel( $user_id );

        wedevs_pm_wp_notification_center(
            get_current_user_id(),
            $user_id,
            wp_kses_post( htmlspecialchars_decode( $nc_message ) ),
            $url
        );
    }

    if ( empty( $channels ) ) {
        return;
    }

    Pusher::trigger( $channels, $event, array(
        'title' => wp_kses_post( htmlspecialchars_decode( $message ) ),
        'message' => ''
    ));
}

function wedevs_pm_pusher_after_update_comment( $comment, $params ) {
    if ( ! wedevs_pm_pusher_is_event_enabled( 'comment_update' ) ) {
        return;
    }

    $type           = $comment['data']['commentable_type'] ?? '';
    $creator        = $comment['data']['creator']['data']['display_name'] ?? '';
    $commentable_id = (int) ( $comment['data']['commentable_id'] ?? ( $commentable_id ?? 0 ) );
    $title          = '';
    $url            = '';
    $on             = '';

    switch ( $type ) {
        case 'task_list':

            $task_list = Task_List::get_results([ 'id' =>  $commentable_id]);
            $title     = $task_list['data']['title'] ?? '';
            $url       = wedevs_pm_pusher_task_list_url( $params['project_id'], $commentable_id );
            $on        = __( 'task list', 'wedevs-project-manager' );
            break;

        case 'task':

            $task  = ( new \WeDevs\PM\Task\DataStore\Task_Store() )->read( intval( $commentable_id ) );
            $title = $task ? $task->title : '';
            $url   = wedevs_pm_pusher_task_url( $params['project_id'], false, $commentable_id );
            $on    = __( 'task', 'wedevs-project-manager' );
            break;

        case 'file':
            $url   = wedevs_pm_pusher_file_url( $params['project_id'], $commentable_id );
            $title = $on = __( 'file', 'wedevs-project-manager' );
            break;

        case 'discussion_board':

            $discuss = ( new Discussion_Board_Store() )->read( $commentable_id );
            $title   = $discuss ? $discuss->title : '';
            $url     = wedevs_pm_pusher_message_url( $params['project_id'], $commentable_id );
            $on      = __( 'discussion board', 'wedevs-project-manager' );
            break;

        // Milestones and other types have no page to link to: no notification.
        default:
            return;
    }

    $event    = wedevs_pm_pusher_get_event( 'new_comment' );
    $channels = [];

    $users = wedevs_pm_pusher_normalize_user_ids( $params['notify_users'] ?? null );

    $nc_message = sprintf(
        '<strong>%1$s</strong> %2$s <strong>%3$s</strong>',
        ucfirst( $creator ),
        __( 'updated comment on a', 'wedevs-project-manager' ),
        $title
    );

    foreach ( $users as $user_id ) {
        if ( get_current_user_id() ==  $user_id ) {
            continue;
        }

        $channels[] = wedevs_pm_pusher_channel( $user_id );

        wedevs_pm_wp_notification_center(
            get_current_user_id(),
            $user_id,
            wp_kses_post( htmlspecialchars_decode( $nc_message ) ),
            $url
        );
    }

    if ( empty( $channels ) ) {
        return;
    }

    $message = sprintf(
        '%s %s <a class="pm-pro-pusher-anchor" target="_blank" style="color: #fff; text-decoration: underline;" href="%s">%s</a>',
        ucfirst( $creator ),
        __( 'updated his comment on a', 'wedevs-project-manager' ),
        $url,
        $on
    );

    Pusher::trigger( $channels, $event, array(
        'title' => wp_kses_post( htmlspecialchars_decode( $message ) ),
        'message' => ''
    ));
}

function wedevs_pm_pusher_task_list_url( $project_id, $list_id ) {
    $is_admin = wedevs_pm_pusher_is_admin_request();

    return wedevs_pm_get_list_url( $project_id, $list_id, $is_admin );
}

function wedevs_pm_pusher_task_url( $project_id, $list_id, $task_id ) {
    $is_admin = wedevs_pm_pusher_is_admin_request() ? 'admin' : 'frontend';

    if ( ! $list_id  ) {
        return wedevs_pm_get_project_page( $is_admin ) . '#/projects/' . $project_id . '/task-lists/tasks/' . $task_id;
    }

    return wedevs_pm_get_task_url( $project_id, $list_id, $task_id, $is_admin );
}

function wedevs_pm_pusher_file_url( $project_id, $file_id ) {
    return;
    // $file = File::find( $file_id );
    // $is_admin = empty( intval( wedevs_pm_clean( $_POST['is_admin'] ) ) ) ? 'frontend' : 'admin';

    // if ( $file->type == 'doc' ) {
    //     return wedevs_pm_get_project_page( $is_admin ) . '#/projects/' . $project_id . '/files/' . $file->parent . '/doc/' . $file_id;
    // }

    // if ( $file->type == 'link' ) {
    //     return wedevs_pm_get_project_page( $is_admin ) . '#/projects/' . $project_id . '/files/' . $file->parent . '/link/' . $file_id;
    // }

    // if ( $file->type == 'pro_file' || $file->type == 'file' ) {
        
    //     return wedevs_pm_get_project_page( $is_admin ) . '#/projects/' . $project_id . '/files/' . $file->parent . '/files/' . $file_id;
    // }
}

function wedevs_pm_pusher_after_new_message( $message, $params, $discussion_board ) {
    if ( ! wedevs_pm_pusher_is_event_enabled( 'message_new' ) ) {
        return;
    }

    $event    = wedevs_pm_pusher_get_event( 'message_create' );
    $channels = [];
    $creator  = (string) get_the_author_meta( 'display_name', (int) $discussion_board->created_by );
    $title    = $discussion_board->title;

    $users = wedevs_pm_pusher_normalize_user_ids( $params['notify_users'] ?? null );
    $url     = wedevs_pm_pusher_message_url( $params['project_id'], $message['data']['id'] );
    $nc_message = sprintf(
        '<strong>%1$s</strong> %2$s <strong>%3$s</strong>',
        ucfirst( $creator ),
        __( 'started a new discussion on', 'wedevs-project-manager' ),
        $title
    );

    foreach ( $users as $user_id ) {
        if ( get_current_user_id() ==  $user_id ) {
            continue;
        }

        $channels[] = wedevs_pm_pusher_channel( $user_id );

        wedevs_pm_wp_notification_center( 
            get_current_user_id(), 
            $user_id, 
            wp_kses_post( htmlspecialchars_decode( $nc_message ) ),
            $url 
        );
    }

    if ( empty( $channels ) ) {
        return;
    }

    
    $message = sprintf( '%s <a class="pm-pro-pusher-anchor" target="_blank" style="color: #fff; text-decoration: underline;" href="'.$url.'">%s</a>', __( "You've got a new", 'wedevs-project-manager' ), __( 'messsage', 'wedevs-project-manager' ) );

    Pusher::trigger( $channels, $event, array(
        'title' => wp_kses_post( htmlspecialchars_decode( $message ) ),
        'message' => '' 
    ));
}

function wedevs_pm_pusher_after_update_message( $mesage, $params, $discussion_board ) {
    if ( ! wedevs_pm_pusher_is_event_enabled( 'message_update' ) ) {
        return;
    }

    $event    = wedevs_pm_pusher_get_event( 'message_update' );
    $channels = [];

    $updater = (string) get_the_author_meta( 'display_name', (int) $discussion_board->updated_by );
    $title   = $discussion_board->title;

    $users = wedevs_pm_pusher_normalize_user_ids( $params['notify_users'] ?? null );
    $url = wedevs_pm_pusher_message_url( $params['project_id'], $mesage['data']['id'] );

    $nc_message = sprintf(
        '<strong>%1$s</strong> %2$s <strong>%3$s</strong>',
        ucfirst( $updater ),
        __( 'updated discussion on a', 'wedevs-project-manager' ),
        $title
    );

    foreach ( $users as $user_id ) {
        if ( get_current_user_id() ==  $user_id ) {
            continue;
        }

        $channels[] = wedevs_pm_pusher_channel( $user_id );

        wedevs_pm_wp_notification_center( 
            get_current_user_id(), 
            $user_id, 
            wp_kses_post( htmlspecialchars_decode( $nc_message ) ),
            $url 
        );
    }

    if ( empty( $channels ) ) {
        return;
    }

    $message = sprintf( '<a class="pm-pro-pusher-anchor" target="_blank" style="color: #fff; text-decoration: underline;" href="'.$url.'">%s</a> %s', __( 'Message', 'wedevs-project-manager' ), __( 'has been updated', 'wedevs-project-manager' ) );

    Pusher::trigger( $channels, $event, array(
        'title' => wp_kses_post( htmlspecialchars_decode( $message ) ),
        'message' => ''
    ));
}

function wedevs_pm_pusher_message_url( $project_id, $message_id ) {
    $is_admin = wedevs_pm_pusher_is_admin_request();
    return wedevs_pm_get_discuss_url( $project_id, $message_id, $is_admin );
}

function wedevs_pm_wp_notification_center( $sender_id, $receiver_id, $message, $anchor=''  ) {

    if ( ! function_exists( 'wd_notify' ) ) {
        return;
    }

    wd_notify()->to( $receiver_id )
        ->body( $message )
        ->from_user( $sender_id )
        ->link( $anchor )
        ->send();
}






