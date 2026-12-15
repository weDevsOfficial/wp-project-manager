<?php
namespace WeDevs\PM\Core\Upgrades;

use WeDevs\PM\Core\File_System\File_System;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Move project files uploaded before the protected folder existed into it.
 *
 * Runs in small batches on WP cron. A cursor (last attachment id done) makes
 * it resumable, and each move is safe to repeat: a file already in place is
 * kept, and the attachment path is updated once the main file is there.
 * Old public URLs answer with a redirect to the gated download route.
 */
class Upgrade_2_6 {

    const HOOK   = 'wedevs_pm_protect_files_batch';
    const CURSOR = 'pm_protect_files_cursor';
    const BATCH  = 20;

    /**
     * Hooks that must exist on every request (cron, old URLs).
     *
     * @return void
     */
    public static function register() {
        add_action( self::HOOK, [ __CLASS__, 'run_batch' ] );
        add_action( 'template_redirect', [ __CLASS__, 'redirect_moved' ] );
    }

    /**
     * Start (or restart) the move.
     *
     * @return void
     */
    public function upgrade_init() {
        update_option( self::CURSOR, 0, false );
        self::schedule();
    }

    /**
     * @return void
     */
    private static function schedule() {
        if ( ! wp_next_scheduled( self::HOOK ) ) {
            wp_schedule_single_event( time() + 5, self::HOOK );
        }
    }

    /**
     * Move the next batch, then queue the next run until none are left.
     *
     * @return void
     */
    public static function run_batch() {
        global $wpdb;

        $cursor = get_option( self::CURSOR );

        if ( false === $cursor || 'done' === $cursor ) {
            return;
        }

        $table = esc_sql( wedevs_pm_tb_prefix() . 'pm_files' );
        $ids   = array_map( 'absint', (array) $wpdb->get_col( $wpdb->prepare(
            "SELECT DISTINCT attachment_id FROM {$table} WHERE attachment_id > %d ORDER BY attachment_id ASC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table escaped.
            absint( $cursor ),
            self::BATCH
        ) ) );

        if ( ! $ids ) {
            update_option( self::CURSOR, 'done', false );
            return;
        }

        foreach ( $ids as $id ) {
            self::move( $id );
            update_option( self::CURSOR, $id, false );
        }

        self::schedule();
    }

    /**
     * Move one attachment, its generated sizes and its original image into
     * the protected folder, keeping the year/month path below it.
     *
     * @param int $id Attachment id.
     *
     * @return void
     */
    public static function move( $id ) {
        $rel = (string) get_post_meta( $id, '_wp_attached_file', true );

        if ( 'attachment' !== get_post_type( $id ) || '' === $rel || path_is_absolute( $rel ) || File_System::is_protected( $id ) ) {
            return;
        }

        $uploads = wp_get_upload_dir();
        $new_rel = File_System::protected_subdir() . '/' . ltrim( $rel, '/' );
        $old     = $uploads['basedir'] . '/' . ltrim( $rel, '/' );
        $new     = $uploads['basedir'] . '/' . $new_rel;
        $meta    = wp_get_attachment_metadata( $id );
        $names   = [];

        if ( is_array( $meta ) ) {
            foreach ( isset( $meta['sizes'] ) && is_array( $meta['sizes'] ) ? $meta['sizes'] : [] as $size ) {
                if ( ! empty( $size['file'] ) ) {
                    $names[] = wp_basename( $size['file'] );
                }
            }

            if ( ! empty( $meta['original_image'] ) ) {
                $names[] = wp_basename( $meta['original_image'] );
            }
        }

        File_System::protect_root( $uploads['basedir'] );
        wp_mkdir_p( dirname( $new ) );

        // The main file goes last: once it is in place the move only needs the path update.
        $names[] = wp_basename( $old );

        foreach ( array_unique( $names ) as $name ) {
            $from = path_join( dirname( $old ), $name );
            $to   = path_join( dirname( $new ), $name );

            if ( is_file( $from ) && ! file_exists( $to ) ) {
                rename( $from, $to ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- same filesystem, no copy needed.
            }
        }

        if ( ! is_file( $new ) ) {
            return;
        }

        update_attached_file( $id, $new );

        if ( is_array( $meta ) && isset( $meta['file'] ) ) {
            $meta['file'] = $new_rel;
            wp_update_attachment_metadata( $id, $meta );
        }

        update_post_meta( $id, '_pm_moved_from', $rel );
    }

    /**
     * An old public URL of a moved file: send it to the gated download route.
     *
     * @return void
     */
    public static function redirect_moved() {
        global $wpdb;

        if ( ! is_404() || empty( $_SERVER['REQUEST_URI'] ) ) {
            return;
        }

        $base = trailingslashit( (string) wp_parse_url( wp_get_upload_dir()['baseurl'], PHP_URL_PATH ) );
        $path = (string) wp_parse_url( esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ), PHP_URL_PATH );

        if ( 0 !== strpos( $path, $base ) ) {
            return;
        }

        $id = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_pm_moved_from' AND meta_value = %s LIMIT 1",
            rawurldecode( substr( $path, strlen( $base ) ) )
        ) );
        $url = $id ? File_System::gated_url( $id ) : '';

        if ( $url ) {
            wp_safe_redirect( $url );
            exit;
        }
    }
}
