<?php
/**
 * Self-check: files attached to a private item, the comments on those files,
 * the replies and their Google Drive data are hidden from members who may not
 * see the item, and stay visible to everyone else. The activity feed and the
 * project totals leave out the same items.
 *
 * Everything is written in one transaction and rolled back.
 *
 * Run inside WordPress: wp eval-file wp-content/plugins/wedevs-project-manager/tests/contract/tools/selfcheck-private-attachments.php
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

use WeDevs\PM\Common\Privacy;
use WeDevs\PM\File\DataStore\File_Store;

global $wpdb;

add_filter( 'pre_wp_mail', '__return_false' );
add_filter( 'pre_http_request', function () {
    return new WP_Error( 'blocked', 'No outbound calls in a self-check.' );
} );
rest_get_server();

$pm    = $wpdb->prefix . 'pm_';
$tag   = 'selfcheck' . strtolower( wp_generate_password( 8, false ) );
$now   = current_time( 'mysql' );
$fail  = [];
$count = 0;

$insert = function ( $table, array $row ) use ( $wpdb ) {
    if ( ! $wpdb->insert( $table, $row ) ) {
        throw new RuntimeException( $table . ': ' . $wpdb->last_error );
    }

    return (int) $wpdb->insert_id;
};

$as = function ( $user_id ) {
    clean_user_cache( $user_id );
    wp_set_current_user( $user_id );
    \WeDevs\PM\REST\Manager::flush_caches();
    \WeDevs\PM\User\DataStore\User_Role_Store::flush();
};

$check = function ( $label, $expected, $actual ) use ( &$fail, &$count ) {
    $count++;

    if ( $expected !== $actual ) {
        $fail[] = $label . ': expected ' . wp_json_encode( $expected ) . ', got ' . wp_json_encode( $actual );
    }
};

$wpdb->query( 'START TRANSACTION' );

try {
    $users = [];

    foreach ( [ 'manager', 'viewer', 'member', 'outsider' ] as $name ) {
        $users[ $name ] = $insert( $wpdb->users, [ 'user_login' => $tag . $name, 'user_nicename' => $tag . $name, 'user_email' => $tag . $name . '@example.test', 'user_pass' => 'x', 'user_registered' => $now, 'display_name' => $name ] );
        $insert( $wpdb->usermeta, [ 'user_id' => $users[ $name ], 'meta_key' => $wpdb->prefix . 'capabilities', 'meta_value' => serialize( [ 'subscriber' => true ] ) ] );
    }

    $by      = [ 'created_by' => $users['manager'], 'created_at' => $now, 'updated_at' => $now ];
    $project = $insert( $pm . 'projects', [ 'title' => $tag ] + $by );
    $base    = '/pm/v2/projects/' . $project;

    // Project A: the member is a co-worker without any view_private capability, the viewer is a manager.
    foreach ( [ 'manager' => 1, 'viewer' => 1, 'member' => 2 ] as $name => $role ) {
        $insert( $pm . 'role_user', [ 'user_id' => $users[ $name ], 'role_id' => $role, 'project_id' => $project, 'assigned_by' => $users['manager'] ] );
    }

    $set_caps = function ( $file ) use ( $wpdb, $pm, $project, $insert, $now ) {
        // Stored as strings, as the settings screen saves them.
        $caps = [ 'create_task' => 'true', 'view_private_task' => 'false', 'view_private_list' => 'false', 'view_private_milestone' => 'false', 'view_private_message' => 'false', 'view_private_file' => $file ];
        $wpdb->delete( $pm . 'settings', [ 'project_id' => $project, 'key' => 'capabilities' ] );
        $insert( $pm . 'settings', [ 'project_id' => $project, 'key' => 'capabilities', 'value' => maybe_serialize( [ 'co_worker' => $caps, 'client' => $caps ] ), 'created_at' => $now, 'updated_at' => $now ] );
    };
    $set_caps( 'false' );

    $file = function ( $type, $id, $owner = 0 ) use ( $insert, $pm, $project, $by ) {
        return $insert( $pm . 'files', array_merge( [ 'fileable_type' => $type, 'fileable_id' => $id, 'type' => 'file', 'attachment_id' => 0, 'parent' => 0, 'project_id' => $project ] + $by, $owner ? [ 'created_by' => $owner ] : [] ) );
    };
    $comment = function ( $type, $id ) use ( $insert, $pm, $project, $by, $tag ) {
        return $insert( $pm . 'comments', [ 'content' => $tag, 'commentable_type' => $type, 'commentable_id' => $id, 'project_id' => $project ] + $by );
    };

    // Everything that can hang under one item.
    $attach = function ( $type, $id ) use ( $file, $comment, $users ) {
        $on_item       = $file( $type, $id );
        $file_comment  = $comment( 'file', $on_item );
        $item_comment  = $comment( $type, $id );
        $reply         = $comment( 'comment', $item_comment );

        return [
            'files'    => [ $on_item, $file( 'comment', $file_comment ), $file( 'comment', $item_comment ), $file( 'comment', $reply ) ],
            'comments' => [ $file_comment, $comment( 'comment', $file_comment ), $item_comment, $reply ],
            'own'      => $file( $type, $id, $users['member'] ),
        ];
    };

    $sets = [];

    foreach ( [ 'task' => 'tasks', 'task_list' => 'boards', 'milestone' => 'boards', 'discussion_board' => 'boards' ] as $type => $table ) {
        foreach ( [ 'private' => 1, 'public' => 0 ] as $label => $private ) {
            $row = [ 'title' => $tag, 'status' => 0, 'is_private' => $private, 'project_id' => $project ] + $by;
            $sets[ "$label $type" ] = $attach( $type, $insert( $pm . $table, 'boards' === $table ? $row + [ 'type' => $type ] : $row ) );
        }
    }

    $assigned = $insert( $pm . 'tasks', [ 'title' => $tag, 'status' => 0, 'is_private' => 1, 'project_id' => $project ] + $by );
    $insert( $pm . 'assignees', [ 'task_id' => $assigned, 'assigned_to' => $users['member'], 'project_id' => $project ] + $by );
    $sets['assigned task'] = $attach( 'task', $assigned );

    foreach ( $sets as $set ) {
        foreach ( [ 'file' => array_merge( $set['files'], [ $set['own'] ] ), 'comment' => $set['comments'] ] as $type => $ids ) {
            foreach ( $ids as $id ) {
                $insert( $wpdb->prefix . 'pm_google_drive_files', [ 'project_id' => $project, 'attachable_type' => $type, 'attachable_id' => $id, 'user_id' => $users['manager'], 'file_id' => $tag, 'name' => $tag, 'created_at' => $now, 'updated_at' => $now ] );
            }
        }
    }

    // A completed task with its "marked as done" note, and a sub-task of it.
    $notes = [];

    foreach ( [ 'private' => 1, 'public' => 0 ] as $label => $private ) {
        $done            = $insert( $pm . 'tasks', [ 'title' => $tag, 'status' => 1, 'is_private' => $private, 'project_id' => $project ] + $by );
        $notes[ $label ] = $comment( 'task_activity', $done );
        $insert( $pm . 'tasks', [ 'title' => $tag, 'status' => 0, 'parent_id' => $done, 'project_id' => $project ] + $by );
    }

    // One activity per file and comment.
    foreach ( $sets as $set ) {
        foreach ( [ 'file' => $set['files'], 'comment' => $set['comments'] ] as $type => $ids ) {
            foreach ( $ids as $id ) {
                $insert( $pm . 'activities', [ 'actor_id' => $users['manager'], 'action' => 'selfcheck', 'action_type' => 'create', 'resource_id' => $id, 'resource_type' => $type, 'meta' => serialize( [] ), 'project_id' => $project, 'created_at' => $now, 'updated_at' => $now ] );
            }
        }
    }

    $get = function ( $route, array $query = [] ) {
        $request = new WP_REST_Request( 'GET', $route );
        $request->set_query_params( $query );

        return rest_do_request( $request );
    };

    // Nine sets of 5 files (one uploaded by the member), 4 comments and 8 activities, plus the two notes; four sets hang under a private item.
    $totals = function ( $who, $sees_private ) use ( $get, $base, $check, $project, $notes ) {
        $expected = $sees_private
            ? [ 'total_tasks' => 5, 'total_incomplete_tasks' => 3, 'total_complete_tasks' => 2, 'total_subtasks' => 2, 'total_task_lists' => 2, 'total_milestones' => 2, 'total_discussion_boards' => 2, 'total_files' => 45, 'total_comments' => 38, 'total_activities' => 72 ]
            : [ 'total_tasks' => 3, 'total_incomplete_tasks' => 2, 'total_complete_tasks' => 1, 'total_subtasks' => 1, 'total_task_lists' => 1, 'total_milestones' => 1, 'total_discussion_boards' => 1, 'total_files' => 29, 'total_comments' => 21, 'total_activities' => 40 ];
        $item     = wedevs_pm_get_projects( [ 'id' => $project ] )['data'];
        $counts   = isset( $item['meta']['data'] ) ? $item['meta']['data'] : $item['meta'];

        foreach ( $expected as $key => $number ) {
            $check( "$who, project $key", $number, (int) $counts[ $key ] );
        }

        $check( "$who, note on a private task", $sees_private ? 200 : 404, $get( "$base/comments/{$notes['private']}" )->get_status() );
        $check( "$who, note on a public task", 200, $get( "$base/comments/{$notes['public']}" )->get_status() );
        $check( "$who, activity feed", $expected['total_activities'], (int) $get( "$base/activities" )->get_data()['meta']['pagination']['total'] );
    };

    $walk = function ( $who, $sees_private ) use ( $sets, $get, $base, $check, $tag, $project ) {
        $hidden = ( new File_Store() )->private_ids( $project );
        $listed = [];
        $page   = $get( $base . '/comments', [ 'per_page' => 500 ] )->get_data();

        foreach ( (array) ( $page['data'] ?? [] ) as $row ) {
            $listed[] = (int) $row['id'];
        }

        foreach ( $sets as $label => $set ) {
            $sees = $sees_private || 0 !== strpos( $label, 'private' );

            foreach ( $set['files'] as $n => $id ) {
                $drive = $get( $base . '/google-drive', [ 'attachable_type' => 'file', 'attachable_id' => $id ] );
                $check( "$who, $label, file $n, drive", $sees ? 200 : 403, $drive->get_status() );
                $check( "$who, $label, file $n, drive data", $sees, false !== strpos( wp_json_encode( $drive->get_data() ), $tag ) );
                $check( "$who, $label, file $n, show", $sees ? 200 : 404, $get( "$base/files/$id" )->get_status() );
                $check( "$who, $label, file $n, private_ids", ! $sees, in_array( $id, $hidden, true ) );
            }

            foreach ( $set['comments'] as $n => $id ) {
                $check( "$who, $label, comment $n, drive", $sees ? 200 : 403, $get( $base . '/google-drive', [ 'attachable_type' => 'comment', 'attachable_id' => $id ] )->get_status() );
                $check( "$who, $label, comment $n, show", $sees ? 200 : 404, $get( "$base/comments/$id" )->get_status() );
                $check( "$who, $label, comment $n, count rule", ! $sees, in_array( $id, Privacy::hidden_comments(), true ) );

                if ( ! $sees ) {
                    $check( "$who, $label, comment $n, list", false, in_array( $id, $listed, true ) );
                }
            }

            $check( "$who, $label, own upload", 200, $get( "$base/files/{$set['own']}" )->get_status() );
        }
    };

    $as( $users['viewer'] );
    $walk( 'viewer', true );
    $totals( 'viewer', true );

    $as( $users['member'] );
    $walk( 'member', false );
    $totals( 'member', false );

    // May see private files, but not private tasks, lists, milestones or discussions.
    $set_caps( 'true' );
    $as( $users['member'] );
    $check( 'split caps are in force', [ true, false ], [ (bool) wedevs_pm_user_can( 'view_private_file', $project ), (bool) wedevs_pm_user_can( 'view_private_task', $project ) ] );
    $walk( 'member with view_private_file', false );

    $as( $users['outsider'] );
    $check( 'outsider, drive', 403, $get( $base . '/google-drive', [ 'attachable_type' => 'file', 'attachable_id' => $sets['public task']['files'][0] ] )->get_status() );
} catch ( Throwable $e ) {
    $fail[] = 'stopped: ' . $e->getMessage() . ' (' . basename( $e->getFile() ) . ':' . $e->getLine() . ')';
}

$wpdb->query( 'ROLLBACK' );
$check( 'rows left behind', '0', $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->users} WHERE user_login LIKE %s", $wpdb->esc_like( $tag ) . '%' ) ) );

foreach ( $fail as $line ) {
    echo 'FAIL ' . $line . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI output.
}

echo ( $fail ? count( $fail ) . ' of ' . $count . ' checks failed' : 'OK, ' . $count . ' checks' ) . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI output.

exit( $fail ? 1 : 0 );
