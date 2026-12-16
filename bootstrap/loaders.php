<?php

use WeDevs\PM\Core\WP\Frontend;
use enshrined\svgSanitize\Sanitizer;

function wedevs_pm_load_configurations() {
    $files = glob( __DIR__ . "/../config/*.php" );

    if ( $files === false ) {
        throw new RuntimeException( "Failed to glob for config files" );
    }

    foreach ( $files as $file ) {
        $config[basename( $file, '.php' )] = include $file;
    }

    unset( $file );
    unset( $files );

    return $config;
}


function wedevs_pm_load_texts() {
    // Deprecated: texts/*.php files are no longer used
    // All translations now use proper WordPress i18n functions (__(), _e(), etc.)
    return array();
}

function wedevs_pm_load_libs() {
    $files = glob( __DIR__ . "/../libs/*.php" );

    if ( $files === false ) {
        throw new RuntimeException( "Failed to glob for lib files" );
    }

    foreach ($files as $file) {
        require_once $file;
    }

    unset( $file );
    unset( $files );
}

function wedevs_pm_seed_db() {
    (new WeDevs_PM_RoleTableSeeder())->run();
}

function wedevs_pm_view() {
    new Frontend();
}

function wedevs_pm_user_tracking() {
    add_action( 'plugins_loaded', 'wedevs_pm_after_load_pro', 99 );
}

function wedevs_pm_after_load_pro() {
    // add_action( 'init', 'wedevs_pm_init_tracker' ); // No need after v1.1
}

function wedevs_pm_init_tracker() {
    $client = new Appsero\Client( 'd6e3df28-610b-4315-840d-df0b2b02f4fe', 'WP Project Manager', PM_FILE );

    $insights = $client->insights();

    // If client version is upper then or equal to 1.1.1
    if ( version_compare( $client->version, '1.1.1', '>=' ) ) {
        $insights->add_extra( function() {
            return [
                'projects'  => wedevs_pm_total_projects(),
                'tasklist'  => wedevs_pm_total_task(),
                'tasks'     => wedevs_pm_total_task_list(),
                'message'   => wedevs_pm_total_message(),
                'milestone' => wedevs_pm_total_milestone(),
                'is_pro'    => class_exists('WeDevs\PM_Pro\Core\WP\Frontend') ? 'yes' : 'no'
            ];
        } );
    }

    $insights->init_plugin();
}

function wedevs_pm_clean_svg() {
    // Late, so a filter that re-allows SVG cannot run after this one. Fails
    // closed: an SVG is kept only once its sanitized copy is written back.
    add_filter( 'wp_check_filetype_and_ext', function ( $data, $file, $filename, $mimes ) {
        $is_svg = 'svg' === $data['ext']
            || 'image/svg+xml' === $data['type']
            || preg_match( '/\.svgz?$/i', (string) $filename );

        if ( ! $is_svg ) {
            return $data;
        }

        $reject = array_merge( (array) $data, [ 'ext' => false, 'type' => false, 'proper_filename' => false ] );

        global $wp_filesystem;
        if ( empty( $wp_filesystem ) ) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
            WP_Filesystem();
        }

        if ( empty( $wp_filesystem ) || ! $wp_filesystem->exists( $file ) || ! $wp_filesystem->is_readable( $file ) || ! $wp_filesystem->is_writable( $file ) ) {
            return $reject;
        }

        $dirty_svg = $wp_filesystem->get_contents( $file );

        if ( false === $dirty_svg || '' === trim( $dirty_svg ) ) {
            return $reject;
        }

        // .svgz is gzip: sanitize the document inside, then compress it again.
        $is_gzip = "\x1f\x8b" === substr( $dirty_svg, 0, 2 );

        if ( $is_gzip ) {
            // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- malformed gzip is rejected below; a warning would corrupt the JSON response.
            $dirty_svg = function_exists( 'gzdecode' ) ? @gzdecode( $dirty_svg ) : false;

            if ( false === $dirty_svg ) {
                return $reject;
            }
        }

        $sanitizer = new Sanitizer();
        $sanitizer->removeRemoteReferences( true );

        // svg-sanitize throws on a document whose root is not <svg>: refuse it, not a 500.
        try {
            $clean_svg = $sanitizer->sanitize( $dirty_svg );
        } catch ( \Throwable $e ) {
            return $reject;
        }

        // svg-sanitize returns false for a document it refuses (e.g. one that
        // defines DTD entities); keeping the raw file then would store it unsanitized.
        if ( false === $clean_svg || '' === trim( $clean_svg ) ) {
            return $reject;
        }

        if ( $is_gzip ) {
            $clean_svg = gzencode( $clean_svg );
        }

        if ( false === $clean_svg || ! $wp_filesystem->put_contents( $file, $clean_svg, FS_CHMOD_FILE ) ) {
            return $reject;
        }

        return $data;
    }, 999, 4 );
}
