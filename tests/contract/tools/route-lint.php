<?php
/**
 * Route lint: fails when a pm/v2 or pm-pro/v2 route has no permission check,
 * a public callback, or an unexpected Public_Access permission.
 *
 * Run inside WordPress: wp eval-file tests/contract/tools/route-lint.php
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

// Public by design: inbound webhooks, OAuth callbacks, Pusher auth, link preview.
$public_allow = [
    '#/webhook#', '#/oauth#', '#/stripe/#', '#/mcp#', '#/pusher/auth$#', '#/loom/preview#',
    '#google-workspace/(my-prefs|disconnect)#', '#google-(meet|calendar)/my-prefs#',
    '#/integrations/\(\?P<project_id>[^)]*\)$#',
];

do_action( 'rest_api_init', rest_get_server() );

$namespaces = (array) apply_filters( 'wedevs_pm_rest_namespaces', [ wedevs_pm_api_namespace() ] );
$errors     = [];
$public     = [];
$count      = 0;

foreach ( rest_get_server()->get_routes() as $route => $handlers ) {
    $ns = explode( '/', ltrim( $route, '/' ) );
    if ( count( $ns ) < 3 || ! in_array( $ns[0] . '/' . $ns[1], $namespaces, true ) ) {
        continue;
    }

    foreach ( $handlers as $handler ) {
        $count++;
        $label = implode( ',', array_keys( $handler['methods'] ) ) . ' ' . $route;
        $cb    = isset( $handler['permission_callback'] ) ? $handler['permission_callback'] : null;

        if ( ! $cb || '__return_true' === $cb ) {
            $errors[] = "$label: no permission_callback";
            continue;
        }

        if ( ! $cb instanceof Closure ) {
            continue;
        }

        $vars  = ( new ReflectionFunction( $cb ) )->getStaticVariables();
        $perms = isset( $vars['permissions'] ) ? (array) $vars['permissions'] : null;

        if ( null === $perms ) {
            continue;
        }

        if ( empty( $perms ) ) {
            $errors[] = "$label: empty permission list";
            continue;
        }

        foreach ( $perms as $perm ) {
            if ( false === strpos( ltrim( $perm, '\\' ), 'Public_Access' ) ) {
                continue;
            }
            $allowed = false;
            foreach ( $public_allow as $re ) {
                if ( preg_match( $re, $route ) ) {
                    $allowed = true;
                    break;
                }
            }
            $public[] = $label;
            if ( ! $allowed ) {
                $errors[] = "$label: Public_Access is not on the allowlist";
            }
        }
    }
}

echo "Checked $count handlers; " . count( $public ) . " public by design.\n";

if ( $errors ) {
    echo implode( "\n", $errors ) . "\n";
    exit( 1 );
}

echo "Route lint passed.\n";
