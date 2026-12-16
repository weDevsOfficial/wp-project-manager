<?php
/**
 * Self-check: invalid orderby, order, page and per_page on any pm/v2 or
 * pm-pro/v2 GET route fall back to the defaults: no SQL error (empty ORDER BY,
 * negative LIMIT) and no 500.
 *
 * Run inside WordPress: wp eval-file tests/contract/tools/selfcheck-list-params.php
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

global $wpdb, $EZSQL_ERROR;

if ( ! defined( 'DOING_AJAX' ) ) {
    define( 'DOING_AJAX', true ); // Legacy handlers answer with wp_send_json().
}

// phpcs:disable Generic.Files.OneObjectStructurePerFile.MultipleFound, Squiz.Commenting
class PM_Selfcheck_Json_Sent extends Exception {}
// phpcs:enable

$wpdb->suppress_errors( true );
add_filter( 'wp_doing_ajax', '__return_true' );
add_filter( 'wp_die_ajax_handler', function () {
    return function () {
        throw new PM_Selfcheck_Json_Sent();
    };
} );
add_filter( 'pre_http_request', function () {
    return new WP_Error( 'blocked', 'blocked' );
} );

$admins = get_users( [ 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ] );
wp_set_current_user( (int) $admins[0] );

$project  = (int) $wpdb->get_var( "SELECT id FROM {$wpdb->prefix}pm_projects ORDER BY id LIMIT 1" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$fail     = [];
$variants = [
    [ 'orderby' => "zz'", 'order' => 'zz' ],
    [ 'orderby' => '', 'order' => '' ],
    [ 'page' => '-3', 'per_page' => '-5' ],
    [ 'page' => 'abc', 'pages' => 'abc', 'per_page' => '0' ],
    [ 'page' => [ 1 ], 'per_page' => [ 2 ] ],
];

foreach ( rest_get_server()->get_routes() as $route => $handlers ) {
    // Exports and the Pusher auth stream a file or exit.
    if ( ! preg_match( '#^/pm(-pro)?/v2/#', $route ) || preg_match( '#csv|export|download|pusher|pdf|print#i', $route ) ) {
        continue;
    }

    $get = false;
    foreach ( $handlers as $handler ) {
        $get = $get || ! empty( $handler['methods']['GET'] );
    }
    if ( ! $get ) {
        continue;
    }

    $path = preg_replace_callback( '#\(\?P<([a-z_]+)>[^)]+\)#', function ( $m ) use ( $project ) {
        return in_array( $m[1], [ 'project_id', 'id' ], true ) ? $project : 1;
    }, $route );

    foreach ( $variants as $params ) {
        $EZSQL_ERROR = [];
        $request     = new WP_REST_Request( 'GET', $path );
        $request->set_query_params( $params );
        $_GET   = $params; // phpcs:ignore WordPress.Security.NonceVerification
        $status = 0;

        ob_start();
        try {
            $status = rest_do_request( $request )->get_status();
        } catch ( PM_Selfcheck_Json_Sent $e ) {
            $status = 200;
        } catch ( Throwable $e ) {
            $status = 500;
        }
        ob_end_clean();

        if ( $EZSQL_ERROR || $status >= 500 ) {
            $fail[] = $path . ' ' . wp_json_encode( $params ) . ' => ' . $status . ( $EZSQL_ERROR ? ' SQL: ' . substr( $EZSQL_ERROR[0]['error_str'], 0, 90 ) : '' );
        }
    }
}

if ( $fail ) {
    echo 'FAIL: ' . implode( "\nFAIL: ", $fail ) . "\n";
    exit( 1 );
}

echo "List params self-check passed.\n";
