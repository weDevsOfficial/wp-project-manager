<?php
/**
 * Self-check: a comment on an unknown commentable_type is refused; a comment
 * on a task of the project is still saved.
 *
 * Run inside WordPress: wp eval-file tests/contract/tools/selfcheck-comment-type.php
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

$admins = get_users( [ 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ] );
wp_set_current_user( (int) $admins[0] );
add_filter( 'pre_wp_mail', '__return_false' );

$call = function ( $method, $path, array $body = [] ) {
    $req = new WP_REST_Request( $method, $path );
    $req->set_body_params( $body );

    return rest_do_request( $req );
};

$fail    = [];
$project = (int) $call( 'POST', '/pm/v2/projects', [ 'title' => 'selfcheck-comment-type' ] )->get_data()['data']['id'];
$task    = (int) $call( 'POST', '/pm/v2/projects/' . $project . '/tasks', [ 'title' => 'selfcheck task' ] )->get_data()['data']['id'];

foreach ( [ 'zz_unknown', 'task_activity', 'sub_task' ] as $type ) {
    $res = $call( 'POST', '/pm/v2/projects/' . $project . '/comments', [ 'content' => 'x', 'commentable_type' => $type, 'commentable_id' => $task ] );

    if ( $res->get_status() < 400 ) {
        $fail[] = $type . ' comment accepted (' . $res->get_status() . ')';
    }
}

$res = $call( 'POST', '/pm/v2/projects/' . $project . '/comments', [ 'content' => 'ok', 'commentable_type' => 'task', 'commentable_id' => $task ] );

if ( 200 !== $res->get_status() ) {
    $fail[] = 'task comment refused (' . $res->get_status() . ')';
}

$call( 'POST', '/pm/v2/projects/' . $project . '/delete' );

if ( $fail ) {
    echo 'FAIL: ' . implode( "\nFAIL: ", $fail ) . "\n";
    exit( 1 );
}

echo "Comment type self-check passed.\n";
