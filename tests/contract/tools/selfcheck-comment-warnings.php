<?php
/**
 * Self-check: commenting raises no PHP warnings when a file's attachment was
 * deleted from Media, or when the comment is on a sub-task (Pro).
 *
 * Run inside WordPress: wp eval-file tests/contract/tools/selfcheck-comment-warnings.php
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

$warnings = [];
error_reporting( E_ALL ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.prevent_path_disclosure_error_reporting, WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_error_reporting -- self-check.
set_error_handler( function ( $no, $str, $file, $line ) use ( &$warnings ) { // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- self-check.
    if ( false !== strpos( $file, 'wedevs-project-manager' ) || false !== strpos( $file, 'pm-pro' ) ) {
        $warnings[] = basename( $file ) . ":$line $str";
    }
    return true;
} );
add_filter( 'pre_http_request', function () {
    return new WP_Error( 'blocked', 'No outbound calls in this self-check.' );
} );

wp_set_current_user( 1 );

$post = function ( $route, $params ) {
    $request = new WP_REST_Request( 'POST', $route );
    foreach ( $params as $key => $value ) {
        $request->set_param( $key, $value );
    }
    $response = rest_do_request( $request );
    return $response->get_data();
};

$project = $post( '/pm/v2/projects', [ 'title' => 'Comment warnings self-check', 'status' => 'incomplete' ] );
$pid     = (int) $project['data']['id'];
$list    = $post( "/pm/v2/projects/$pid/task-lists", [ 'title' => 'Self-check list' ] );
$list_id = (int) $list['data']['id'];
$task    = $post( "/pm/v2/projects/$pid/tasks", [ 'title' => 'Self-check task', 'board_id' => $list_id ] );
$task_id = (int) $task['data']['id'];

// A file whose attachment no longer exists.
$file = ( new \WeDevs\PM\File\DataStore\File_Store() )->create_item( [
    'fileable_id'   => $pid,
    'fileable_type' => 'project',
    'attachment_id' => 987654321,
    'project_id'    => $pid,
] );
$warnings = [];
$post( "/pm/v2/projects/$pid/comments", [ 'content' => 'On a file with no attachment', 'commentable_type' => 'file', 'commentable_id' => $file->get_id(), 'project_id' => $pid ] );
$fail = $warnings ? [ 'file without attachment: ' . implode( ' | ', array_unique( $warnings ) ) ] : [];

// A sub-task (Pro).
if ( class_exists( '\WeDevs\PM_Pro\Modules\Sub_Tasks\Src\Controllers\Sub_Tasks_Controller' ) ) {
    $sub      = $post( "/pm-pro/v2/tasks/$task_id/sub-tasks", [ 'title' => 'Self-check sub-task', 'project_id' => $pid, 'board_id' => $list_id ] );
    $sub_id   = (int) ( $sub['data']['id'] ?? 0 );
    $warnings = [];
    $post( "/pm/v2/projects/$pid/comments", [ 'content' => 'On a sub-task', 'commentable_type' => 'task', 'commentable_id' => $sub_id, 'project_id' => $pid, 'notify_users' => '' ] );
    if ( $warnings ) {
        $fail[] = 'sub-task: ' . implode( ' | ', array_unique( $warnings ) );
    }
}

$post( "/pm/v2/projects/$pid/delete", [] );
restore_error_handler();

if ( $fail ) {
    echo 'FAIL: ' . implode( '; ', $fail ) . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI output.
    exit( 1 );
}

echo "Comment warnings self-check passed.\n";
