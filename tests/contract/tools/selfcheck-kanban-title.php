<?php
/**
 * Self-check: renaming a kanban column sanitizes the title like other titles
 * (no tags, at most 255 characters, not empty).
 *
 * Run inside WordPress: wp eval-file tests/contract/tools/selfcheck-kanban-title.php
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

$admins = get_users( [ 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ] );
wp_set_current_user( (int) $admins[0] );

$call = function ( $method, $path, array $body = [] ) {
    $req = new WP_REST_Request( $method, $path );
    $req->set_body_params( $body );

    return rest_do_request( $req );
};

$fail    = [];
$project = (int) $call( 'POST', '/pm/v2/projects', [ 'title' => 'selfcheck-kanban-title' ] )->get_data()['data']['id'];
$board   = (int) $call( 'POST', '/pm/v2/projects/' . $project . '/kanboard', [ 'board_title' => 'Column' ] )->get_data()['data']['id'];
$update  = '/pm/v2/projects/' . $project . '/kanboard/' . $board . '/update';
$title   = function () use ( $board ) {
    return ( new \WeDevs\PM\Kanban\DataStore\Kanboard_Store() )->read( $board )->title;
};

$call( 'POST', $update, [ 'title' => '<b>Bold</b><script>x</script> Done' ] );
if ( false !== strpos( (string) $title(), '<' ) ) {
    $fail[] = 'markup kept: ' . $title();
}

foreach ( [ 'too long' => str_repeat( 'a', 256 ), 'empty' => '', 'array' => [ 'x' ] ] as $name => $value ) {
    $res = $call( 'POST', $update, [ 'title' => $value ] );

    if ( 400 !== $res->get_status() ) {
        $fail[] = $name . ' title answered ' . $res->get_status();
    }
}

$res = $call( 'POST', $update, [ 'title' => 'Renamed' ] );
if ( 200 !== $res->get_status() || 'Renamed' !== $title() ) {
    $fail[] = 'plain rename failed (' . $res->get_status() . ')';
}

$call( 'POST', '/pm/v2/projects/' . $project . '/delete' );

if ( $fail ) {
    echo 'FAIL: ' . implode( "\nFAIL: ", $fail ) . "\n";
    exit( 1 );
}

echo "Kanban title self-check passed.\n";
