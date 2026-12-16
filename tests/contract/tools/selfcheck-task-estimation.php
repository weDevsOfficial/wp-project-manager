<?php
/**
 * Self-check: a task estimation (minutes) below 0 or above 9999 hours is
 * refused with a message on create and update; valid values and the Pro
 * "clear" value '00:00' still save; a stored out-of-range value still reads.
 *
 * Run inside WordPress: wp eval-file tests/contract/tools/selfcheck-task-estimation.php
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
$project = (int) $call( 'POST', '/pm/v2/projects', [ 'title' => 'selfcheck-estimation' ] )->get_data()['data']['id'];
$base    = '/pm/v2/projects/' . $project . '/tasks';

foreach ( [ -5, '-1', 599941, '1e9', 'abc', [ 1 ] ] as $bad ) {
    $res = $call( 'POST', $base, [ 'title' => 'bad', 'estimation' => $bad ] );

    if ( 400 !== $res->get_status() ) {
        $fail[] = 'create with estimation ' . wp_json_encode( $bad ) . ' answered ' . $res->get_status();
    }
}

$res  = $call( 'POST', $base, [ 'title' => 'good', 'estimation' => 90 ] );
$task = (int) ( $res->get_data()['data']['id'] ?? 0 );

if ( 200 !== $res->get_status() || ! $task ) {
    $fail[] = 'create with estimation 90 answered ' . $res->get_status();
}

foreach ( [ -1, 600000 ] as $bad ) {
    $res = $call( 'POST', $base . '/' . $task . '/update', [ 'title' => 'good', 'estimation' => $bad ] );

    if ( 400 !== $res->get_status() ) {
        $fail[] = 'update with estimation ' . $bad . ' answered ' . $res->get_status();
    }
}

foreach ( [ 599940, '00:00', 0, '' ] as $good ) {
    $res = $call( 'POST', $base . '/' . $task . '/update', [ 'title' => 'good', 'estimation' => $good ] );

    if ( 200 !== $res->get_status() ) {
        $fail[] = 'update with estimation ' . wp_json_encode( $good ) . ' answered ' . $res->get_status();
    }
}

// A value saved before the limit still reads.
$store = new \WeDevs\PM\Task\DataStore\Task_Store();
$store->update( $task, [ 'estimation' => 9999999 ] );
$res = $call( 'GET', $base . '/' . $task );

if ( 200 !== $res->get_status() || 9999999 * 60 !== (int) $res->get_data()['data']['estimation'] ) {
    $fail[] = 'stored large estimation does not read back';
}

$call( 'POST', '/pm/v2/projects/' . $project . '/delete' );

if ( $fail ) {
    echo 'FAIL: ' . implode( "\nFAIL: ", $fail ) . "\n";
    exit( 1 );
}

echo "Task estimation self-check passed.\n";
