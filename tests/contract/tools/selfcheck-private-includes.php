<?php
/**
 * Self-check: private files and private milestones on public items stay out of
 * every list, include and count for members who may not see them, and public
 * ones on the same items stay in.
 *
 * Everything is written in one transaction and rolled back.
 *
 * Run inside WordPress: wp eval-file wp-content/plugins/wedevs-project-manager/tests/contract/tools/selfcheck-private-includes.php
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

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

error_reporting( E_ALL ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions, WordPress.PHP.DiscouragedPHPFunctions -- the check collects warnings.
set_error_handler( function ( $no, $message, $file, $line ) use ( &$fail ) { // phpcs:ignore WordPress.PHP.DevelopmentFunctions -- the check collects warnings.
    if ( false !== strpos( $file, 'wedevs-project-manager/src/' ) && ! ( $no & ( E_DEPRECATED | E_USER_DEPRECATED ) ) ) {
        $fail[ $file . $line ] = 'warning: ' . $message . ' (' . basename( $file ) . ':' . $line . ')';
    }

    return true;
} );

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
};

$check = function ( $label, $expected, $actual ) use ( &$fail, &$count ) {
    $count++;

    if ( $expected !== $actual ) {
        $fail[] = $label . ': expected ' . wp_json_encode( $expected ) . ', got ' . wp_json_encode( $actual );
    }
};

$call = function ( $method, $route, array $params = [] ) {
    $request = new WP_REST_Request( $method, $route );
    'GET' === $method ? $request->set_query_params( $params ) : $request->set_body_params( $params );

    return rest_do_request( $request );
};

$wpdb->query( 'START TRANSACTION' );

try {
    $users = [];

    foreach ( [ 'manager', 'member', 'owner' ] as $name ) {
        $users[ $name ] = $insert( $wpdb->users, [ 'user_login' => $tag . $name, 'user_nicename' => $tag . $name, 'user_email' => $tag . $name . '@example.test', 'user_pass' => 'x', 'user_registered' => $now, 'display_name' => $name ] );
        $insert( $wpdb->usermeta, [ 'user_id' => $users[ $name ], 'meta_key' => $wpdb->prefix . 'capabilities', 'meta_value' => serialize( [ 'subscriber' => true ] ) ] );
    }

    $stamp   = [ 'created_at' => $now, 'updated_at' => $now ];
    $project = $insert( $pm . 'projects', [ 'title' => $tag, 'created_by' => $users['manager'] ] + $stamp );

    foreach ( [ 'manager' => 1, 'member' => 2, 'owner' => 2 ] as $name => $role ) {
        $insert( $pm . 'role_user', [ 'user_id' => $users[ $name ], 'role_id' => $role, 'project_id' => $project, 'assigned_by' => $users['manager'] ] );
    }

    // Stored as strings, as the settings screen saves them.
    $set_view_private = function ( $value ) use ( $wpdb, $pm, $project, $insert, $stamp ) {
        $caps = array_fill_keys( [ 'view_private_task', 'view_private_list', 'view_private_milestone', 'view_private_message', 'view_private_file' ], $value ) + [ 'create_list' => 'true' ];
        $wpdb->delete( $pm . 'settings', [ 'project_id' => $project, 'key' => 'capabilities' ] );
        $insert( $pm . 'settings', [ 'project_id' => $project, 'key' => 'capabilities', 'value' => maybe_serialize( [ 'co_worker' => $caps, 'client' => $caps ] ) ] + $stamp );
    };

    // The member owns the public items; the private files and milestone are the owner's.
    $mine  = [ 'project_id' => $project, 'created_by' => $users['member'] ] + $stamp;
    $other = [ 'project_id' => $project, 'created_by' => $users['owner'] ] + $stamp;

    $list       = $insert( $pm . 'boards', [ 'title' => 'list', 'type' => 'task_list', 'status' => 1 ] + $mine );
    $discussion = $insert( $pm . 'boards', [ 'title' => 'discussion', 'type' => 'discussion_board', 'status' => 1 ] + $mine );
    $task       = $insert( $pm . 'tasks', [ 'title' => 'task', 'status' => 0 ] + $mine );
    $comment    = $insert( $pm . 'comments', [ 'content' => 'comment', 'commentable_type' => 'task', 'commentable_id' => $task ] + $mine );
    $insert( $pm . 'boardables', [ 'board_id' => $list, 'board_type' => 'task_list', 'boardable_id' => $task, 'boardable_type' => 'task', 'order' => 0 ] );

    foreach ( [ 'private' => 1, 'public' => 0 ] as $kind => $private ) {
        foreach ( [ 'task' => $task, 'task_list' => $list, 'discussion_board' => $discussion, 'comment' => $comment ] as $type => $id ) {
            $name       = $kind . 'file' . $tag;
            $attachment = wp_insert_attachment( [ 'post_title' => $name, 'post_status' => 'private', 'post_mime_type' => 'text/plain' ], $name . '.txt' );
            $file       = $insert( $pm . 'files', [ 'fileable_type' => $type, 'fileable_id' => $id, 'type' => 'file', 'attachment_id' => $attachment, 'parent' => 0 ] + $other );

            if ( $private ) {
                $insert( $pm . 'meta', [ 'entity_id' => $file, 'entity_type' => 'file', 'meta_key' => 'private', 'meta_value' => '1' ] + $other );
            }
        }
    }

    $milestones = [];

    foreach ( [ 'private' => 1, 'public' => 0 ] as $kind => $private ) {
        $milestones[ $kind ] = $insert( $pm . 'boards', [ 'title' => $kind . 'milestone' . $tag, 'description' => 'x', 'type' => 'milestone', 'status' => 1, 'is_private' => $private ] + $other );
    }

    $link = function ( $kind ) use ( $wpdb, $pm, $insert, $milestones, $task, $list, $discussion ) {
        $wpdb->query( "DELETE FROM {$pm}boardables WHERE board_id IN (" . implode( ',', $milestones ) . ')' ); // phpcs:ignore WordPress.DB.PreparedSQL -- ints.

        foreach ( [ 'task' => $task, 'task_list' => $list, 'discussion_board' => $discussion ] as $type => $id ) {
            $insert( $pm . 'boardables', [ 'board_id' => $milestones[ $kind ], 'board_type' => 'milestone', 'boardable_id' => $id, 'boardable_type' => $type, 'order' => 0 ] );
        }
    };

    $base   = '/pm/v2/projects/' . $project;
    // Route => [ includes, shows files, shows the milestone ].
    $routes = [
        "$base/tasks/$task"                       => [ '', true, false ],
        "$base/tasks"                             => [ 'files,boards', true, true ],
        "$base/task-lists/$list"                  => [ 'tasks.files,tasks.boards,files,milestone,comments', true, true ],
        "$base/task-lists"                        => [ 'milestone', false, true ],
        "$base/comments/$comment"                 => [ '', true, false ],
        "$base/comments"                          => [ '', true, false ],
        "$base/discussion-boards/$discussion"     => [ 'files,milestone', true, true ],
        "$base/discussion-boards"                 => [ 'files,milestone', true, true ],
    ];
    // The advanced/* routes print and exit, so the helpers behind them are called directly.
    $helpers = [
        'lists helper'       => [ 'wedevs_pm_get_task_lists', 'files,milestone', true ],
        'tasks helper'       => [ 'wedevs_pm_get_tasks', 'milestone', false ],
        'discussions helper' => [ 'wedevs_pm_get_discussions', 'files,milestone', true ],
    ];

    $walk = function ( $who, $sees_private ) use ( $routes, $helpers, $project, $call, $check, $tag, $as, $users, $link ) {
        foreach ( [ 'private', 'public' ] as $linked ) {
            $link( $linked );
            $as( $users[ $who ] );

            foreach ( $routes as $route => list( $with, $files, $milestone ) ) {
                $response = $call( 'GET', $route, $with ? [ 'with' => $with ] : [] );
                $body     = wp_json_encode( $response->get_data() );
                $label    = "$who, $linked milestone, $route";

                $check( $label . ', status', 200, $response->get_status() );
                $check( $label . ', private file', $sees_private && $files, false !== strpos( $body, 'privatefile' . $tag ) );
                $check( $label . ', public file', $files, false !== strpos( $body, 'publicfile' . $tag ) );

                if ( $milestone ) {
                    $check( $label . ', milestone', 'public' === $linked || $sees_private, false !== strpos( $body, $linked . 'milestone' . $tag ) );
                }
            }

            foreach ( $helpers as $label => list( $helper, $with, $files ) ) {
                $body = wp_json_encode( $helper( [ 'project_id' => $project, 'with' => $with ] ) );

                $check( "$who, $linked milestone, $label, private file", $sees_private && $files, false !== strpos( $body, 'privatefile' . $tag ) );
                $check( "$who, $linked milestone, $label, public file", $files, false !== strpos( $body, 'publicfile' . $tag ) );
                $check( "$who, $linked milestone, $label, milestone", 'public' === $linked || $sees_private, false !== strpos( $body, $linked . 'milestone' . $tag ) );
            }
        }
    };

    // The last run is the same member with every view_private permission: they made none of the private items.
    foreach ( [ [ 'manager', true, 'false' ], [ 'owner', true, 'false' ], [ 'member', false, 'false' ], [ 'member', true, 'true' ] ] as list( $who, $sees_private, $view_private ) ) {
        $set_view_private( $view_private );
        $as( $users[ $who ] );
        $check( "$who, permission in force", 'manager' === $who || 'true' === $view_private, (bool) wedevs_pm_user_can( 'view_private_file', $project ) );
        $walk( $who, $sees_private );
        $link( 'private' );
        $as( $users[ $who ] );

        $files = $sees_private ? 2 : 1;
        $item  = $call( 'GET', "$base/task-lists/$list", [ 'with' => 'tasks.files,tasks.boards' ] )->get_data()['data']['tasks']['data'][0];
        $check( "$who, task file count", $files, (int) $item['meta']['total_files'] );
        $check( "$who, task file count on its page", $files, (int) $call( 'GET', "$base/tasks/$task" )->get_data()['data']['meta']['total_files'] );
        $check( "$who, task file page total", $files, (int) $item['files']['meta']['pagination']['total'] );
        // The task list and, for those who may see it, the milestone.
        $check( "$who, task board count", $files, (int) $item['meta']['total_board'] );
        $check( "$who, task board page total", $files, (int) $item['boards']['meta']['pagination']['total'] );
        $check( "$who, list file count", $files, (int) $call( 'GET', "$base/task-lists/$list" )->get_data()['data']['meta']['totla_files'] );
        $check( "$who, discussion file count", $files, (int) $call( 'GET', "$base/discussion-boards/$discussion" )->get_data()['data']['meta']['total_files'] );
    }

    $set_view_private( 'false' );

    // One hidden or missing item: an empty answer and no warning. Who may see it still gets it.
    $hidden_task = $insert( $pm . 'tasks', [ 'title' => 'hidden', 'status' => 0, 'is_private' => 1 ] + $other );
    $hidden      = [
        'milestones'  => $milestones['private'],
        'task_lists'  => $insert( $pm . 'boards', [ 'title' => 'hidden', 'type' => 'task_list', 'status' => 1, 'is_private' => 1 ] + $other ),
        'discussions' => $insert( $pm . 'boards', [ 'title' => 'hidden', 'type' => 'discussion_board', 'status' => 1, 'is_private' => 1 ] + $other ),
        'files'       => $insert( $pm . 'files', [ 'fileable_type' => 'task', 'fileable_id' => $hidden_task, 'type' => 'file', 'attachment_id' => 0, 'parent' => 0 ] + $other ),
        'comments'    => $insert( $pm . 'comments', [ 'content' => 'hidden', 'commentable_type' => 'task', 'commentable_id' => $hidden_task ] + $other ),
    ];

    foreach ( [ 'manager' => true, 'owner' => true, 'member' => false ] as $who => $sees ) {
        $as( $users[ $who ] );

        foreach ( $hidden as $helper => $id ) {
            $found = call_user_func( 'wedevs_pm_get_' . $helper, [ 'id' => $id ] )['data'];
            $check( "$who, hidden item by id, $helper", $sees ? $id : null, $sees && $found ? (int) $found['id'] : $found );
        }
    }

    foreach ( [ 'milestones', 'files', 'discussions', 'comments', 'task_lists', 'users' ] as $helper ) {
        $check( "missing item, $helper", null, call_user_func( 'wedevs_pm_get_' . $helper, [ 'id' => 999999999 ] )['data'] );
    }

    $linked = function () use ( $wpdb, $pm, $list ) {
        return (int) $wpdb->get_var( $wpdb->prepare( "SELECT board_id FROM {$pm}boardables WHERE boardable_type = 'task_list' AND board_type = 'milestone' AND boardable_id = %d", $list ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table from the prefix.
    };

    // Saving the list without the milestone: one the member may not see stays, one they may see is taken off.
    $as( $users['member'] );
    $check( 'member saves the list', 200, $call( 'POST', "$base/task-lists/$list/update", [ 'id' => $list, 'title' => 'list saved' ] )->get_status() );
    $check( 'hidden milestone stays linked', $milestones['private'], $linked() );
    $link( 'public' );
    $as( $users['member'] );
    $call( 'POST', "$base/task-lists/$list/update", [ 'id' => $list, 'title' => 'list saved' ] );
    $check( 'visible milestone is taken off', 0, $linked() );
} catch ( Throwable $e ) {
    $fail[] = 'stopped: ' . $e->getMessage() . ' (' . basename( $e->getFile() ) . ':' . $e->getLine() . ')';
}

$wpdb->query( 'ROLLBACK' );
restore_error_handler();
$check( 'rows left behind', '0', $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->users} WHERE user_login LIKE %s", $wpdb->esc_like( $tag ) . '%' ) ) );

foreach ( $fail as $line ) {
    echo 'FAIL ' . $line . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI output.
}

echo ( $fail ? count( $fail ) . ' failures in ' . $count . ' checks' : 'OK, ' . $count . ' checks' ) . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI output.

exit( $fail ? 1 : 0 );
