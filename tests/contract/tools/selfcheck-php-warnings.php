<?php
/**
 * Self-check: requests that used to raise PHP warnings now answer cleanly.
 * - tasks/sorting with `orders` that is not a list of rows: 400, no warning;
 * - comments on every item type with notify_users (mail and Pusher
 *   notifications): no warning.
 *
 * Run inside WordPress: wp eval-file tests/contract/tools/selfcheck-php-warnings.php
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

if ( ! defined( 'DOING_AJAX' ) ) {
    define( 'DOING_AJAX', true ); // tasks/sorting answers with wp_send_json().
}

// phpcs:disable Generic.Files.OneObjectStructurePerFile.MultipleFound, Squiz.Commenting
class PM_Selfcheck_Warning_Json extends Exception {}
// phpcs:enable

$admins = get_users( [ 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ] );
wp_set_current_user( (int) $admins[0] );
add_filter( 'pre_wp_mail', '__return_false' );
add_filter( 'pre_http_request', function () {
    return new WP_Error( 'blocked', 'blocked' );
} );
add_filter( 'wp_doing_ajax', '__return_true' );
add_filter( 'wp_die_ajax_handler', function () {
    return function () {
        throw new PM_Selfcheck_Warning_Json();
    };
} );

$status = 0;
add_filter( 'status_header', function ( $header, $code ) use ( &$status ) {
    $status = (int) $code;
    return $header;
}, 10, 2 );

$warnings = [];
set_error_handler( function ( $no, $str, $file, $line ) use ( &$warnings ) { // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler
    $warnings[] = basename( $file ) . ":{$line} {$str}";
    return true;
} );

$call = function ( $method, $path, array $body = [] ) use ( &$status ) {
    $req = new WP_REST_Request( $method, $path );
    $req->set_body_params( $body );
    $status = 0;

    ob_start();
    try {
        $status = rest_do_request( $req )->get_status();
    } catch ( PM_Selfcheck_Warning_Json $e ) {
        $status = $status ? $status : 200;
    }
    $out = ob_get_clean();

    return [ $status, $out ];
};

$fail = [];

// Fixtures through the stores the controllers use.
$req     = new WP_REST_Request( 'POST', '/pm/v2/projects' );
$req->set_body_params( [ 'title' => 'selfcheck-warnings' ] );
$project = (int) rest_do_request( $req )->get_data()['data']['id'];
$p       = '/pm/v2/projects/' . $project;
$mk      = function ( $path, $body ) {
    $req = new WP_REST_Request( 'POST', $path );
    $req->set_body_params( $body );
    $data = rest_do_request( $req )->get_data();
    return (int) ( $data['data']['id'] ?? 0 );
};
$list      = $mk( $p . '/task-lists', [ 'title' => 'list' ] );
$task      = $mk( $p . '/tasks', [ 'title' => 'task', 'board_id' => $list ] );
$milestone = $mk( $p . '/milestones', [ 'title' => 'milestone' ] );
$board     = $mk( $p . '/discussion-boards', [ 'title' => 'discussion', 'description' => 'd' ] );

// 1. tasks/sorting with orders that are not a list of rows.
foreach ( [ 'string' => 'x', 'missing' => null, 'scalar rows' => [ 'a', 'b' ] ] as $name => $orders ) {
    $warnings = [];
    $body     = [ 'list_id' => $list ];

    if ( null !== $orders ) {
        $body['orders'] = $orders;
    }

    $res = $call( 'POST', $p . '/tasks/sorting', $body );

    if ( 400 !== $res[0] || $warnings ) {
        $fail[] = "tasks/sorting orders {$name}: {$res[0]} " . implode( ' | ', $warnings );
    }
}

$warnings = [];
$res      = $call( 'POST', $p . '/tasks/sorting', [ 'list_id' => $list, 'orders' => [ [ 'id' => $task, 'index' => 0 ] ] ] );
if ( 200 !== $res[0] || $warnings ) {
    $fail[] = "tasks/sorting with valid orders: {$res[0]} " . implode( ' | ', $warnings );
}

// 2. Comments with notifications on every item type.
$targets = [ 'task' => $task, 'task_list' => $list, 'milestone' => $milestone, 'discussion_board' => $board, 'project' => $project ];

foreach ( $targets as $type => $target ) {
    $warnings = [];
    $res      = $call( 'POST', $p . '/comments', [ 'content' => 'hello', 'commentable_type' => $type, 'commentable_id' => $target, 'notify_users' => [ get_current_user_id() ] ] );

    if ( $res[0] >= 400 || $warnings ) {
        $fail[] = "comment on {$type}: {$res[0]} " . implode( ' | ', array_unique( $warnings ) );
    }
}

restore_error_handler();
rest_do_request( new WP_REST_Request( 'POST', $p . '/delete' ) );

if ( $fail ) {
    echo 'FAIL: ' . implode( "\nFAIL: ", $fail ) . "\n";
    exit( 1 );
}

echo "PHP warnings self-check passed.\n";
