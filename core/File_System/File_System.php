<?php

namespace WeDevs\PM\Core\File_System;

require_once( ABSPATH . 'wp-admin/includes/file.php' );

Class File_System {

    /**
     * Uploads subfolder that holds project files. They are served only through
     * the gated download route, never by URL.
     */
    const PROTECTED_ROOT = 'pm-files';

    /**
     * pm-files/<random per site>. The random name keeps the folder unguessable
     * where the deny-all .htaccess is ignored (nginx).
     *
     * @return string
     */
    public static function protected_subdir() {
        $dir = get_option( 'pm_files_dir' );

        if ( ! is_string( $dir ) || ! preg_match( '/^[a-z0-9]{20,}$/', $dir ) ) {
            $dir = strtolower( wp_generate_password( 24, false, false ) );
            update_option( 'pm_files_dir', $dir, false );
        }

        return self::PROTECTED_ROOT . '/' . $dir;
    }

    /**
     * upload_dir filter: put the upload under the protected folder.
     *
     * @param array $uploads wp_upload_dir() data.
     *
     * @return array
     */
    public static function protected_upload_dir( $uploads ) {
        $subdir = '/' . self::protected_subdir() . $uploads['subdir'];

        $uploads['path']   = $uploads['basedir'] . $subdir;
        $uploads['url']    = $uploads['baseurl'] . $subdir;
        $uploads['subdir'] = $subdir;

        self::protect_root( $uploads['basedir'] );

        return $uploads;
    }

    /**
     * Deny-all .htaccess and empty index files in the protected folder.
     *
     * @param string $basedir Uploads base dir.
     *
     * @return void
     */
    public static function protect_root( $basedir ) {
        $root = trailingslashit( $basedir ) . self::PROTECTED_ROOT;
        $dir  = trailingslashit( $basedir ) . self::protected_subdir();

        if ( file_exists( $root . '/.htaccess' ) && file_exists( $dir . '/index.php' ) ) {
            return;
        }

        global $wp_filesystem;

        if ( empty( $wp_filesystem ) ) {
            WP_Filesystem();
        }

        wp_mkdir_p( $dir );

        $wp_filesystem->put_contents( $root . '/.htaccess', "# Project Manager files are served by the plugin only.\n<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n    Deny from all\n</IfModule>\n", FS_CHMOD_FILE );
        $wp_filesystem->put_contents( $root . '/index.php', "<?php\n// Silence is golden.\n", FS_CHMOD_FILE );
        $wp_filesystem->put_contents( $dir . '/index.php', "<?php\n// Silence is golden.\n", FS_CHMOD_FILE );
    }

    /**
     * Run an upload with the protected folder as its destination.
     *
     * @param callable $upload Upload callback.
     *
     * @return mixed What the callback returns.
     */
    private static function into_protected_dir( callable $upload ) {
        add_filter( 'upload_dir', [ __CLASS__, 'protected_upload_dir' ] );

        try {
            return $upload();
        } finally {
            remove_filter( 'upload_dir', [ __CLASS__, 'protected_upload_dir' ] );
        }
    }

    /**
     * Whether an attachment lives in the protected folder.
     *
     * @param int $attachment_id Attachment id.
     *
     * @return bool
     */
    public static function is_protected( $attachment_id ) {
        return 0 === strpos( (string) get_post_meta( $attachment_id, '_wp_attached_file', true ), self::PROTECTED_ROOT . '/' );
    }

    /**
     * The gated download URL of a protected attachment, or '' when no project
     * file row points at it. Carries a REST nonce so previews (img src) work
     * with cookie login; app logins authenticate with their own header.
     *
     * @param int         $attachment_id Attachment id.
     * @param object|null $file_row      The pm_files row, when the caller has it.
     *
     * @return string
     */
    public static function gated_url( $attachment_id, $file_row = null ) {
        $row = $file_row ? $file_row : ( new \WeDevs\PM\File\DataStore\File_Store() )->find_first( [ 'attachment_id' => (int) $attachment_id ] );

        if ( ! $row ) {
            return '';
        }

        $url = wedevs_pm_get_file_download_url( (int) $row->project_id, get_current_user_id(), (int) $row->id );

        return is_user_logged_in() ? add_query_arg( '_wpnonce', wp_create_nonce( 'wp_rest' ), $url ) : $url;
    }

    /**
     * Settings > General > File Upload Limit, in bytes; 0 when it is not set.
     */
    public static function size_limit() {
        $megabytes = intval( wedevs_pm_get_setting( 'upload_limit' ) );

        return $megabytes > 0 ? $megabytes * MB_IN_BYTES : 0;
    }

    /**
     * Message for the first file over the limit, or '' when every file fits.
     * Accepts one $_FILES entry or a multi-file entry (arrays per key).
     */
    public static function size_limit_error( $files ) {
        $limit = self::size_limit();

        if ( ! $limit || empty( $files['size'] ) ) {
            return '';
        }

        foreach ( (array) $files['size'] as $size ) {
            if ( intval( $size ) > $limit ) {
                /* translators: %s: the upload limit, for example "2 MB". */
                return sprintf( __( 'Files must be %s or smaller.', 'wedevs-project-manager' ), size_format( $limit ) );
            }
        }

        return '';
    }

    /**
     * @param array  $file      One $_FILES entry.
     * @param string $error     Set to the reason on failure.
     * @param bool   $protected Store in the protected folder (project files).
     *
     * @return int Attachment id, or 0.
     */
    public static function upload( $file, &$error = null, $protected = false ) {
        if ( ! function_exists( 'wp_handle_upload' ) ) {
            require_once( ABSPATH . 'wp-admin/includes/file.php' );
        }

        // The File Upload Limit setting was never applied by the new UI.
        $error = self::size_limit_error( $file );

        if ( $error ) {
            return 0;
        }

        $handle        = function () use ( $file ) {
            return wp_handle_upload( $file, array( 'test_form' => false ) );
        };
        $uploaded_file = $protected ? self::into_protected_dir( $handle ) : $handle();

        if ( isset( $uploaded_file['error'] ) ) {
            $error = $uploaded_file['error'];
        }

        $attachment_id = self::attachment_id( $uploaded_file );
        do_action( 'wedevs_cpm_after_upload_file', $attachment_id );

        return $attachment_id;
    }
    
    public static function upload_base64_file( $file ) {
        if ( ! function_exists( 'wp_handle_sideload' ) ) {
            require_once( ABSPATH . 'wp-admin/includes/file.php' );
        }
        $file_to_upload = self::decode_base64( $file );

        if ( !$file_to_upload ) {
            return;
        }
        $uploaded_file = self::sideload_temp( $file_to_upload );
        $attachment_id = self::attachment_id( $uploaded_file );

        return $attachment_id;
    }

    public static function upload_base64_files( $files ) {
        if ( ! function_exists( 'wp_handle_sideload' ) ) {
            require_once( ABSPATH . 'wp-admin/includes/file.php' );
        }

        $attachment_ids = [];
        
        foreach( $files as $key => $file ) {
            $file_to_upload = self::decode_base64( $file );

            if ( ! $file_to_upload ) {
                continue;
            }

            $uploaded_file    = self::sideload_temp( $file_to_upload );
            $attachment_ids[] = self::attachment_id( $uploaded_file );
        }

        return array_filter( $attachment_ids );
    }


    public static function decode_base64( $file ) {

        $encode_explode   = explode( ',', isset( $file['thumb'] ) ? (string) $file['thumb'] : '' );

        if ( empty( $encode_explode[1] ) || empty( $file['name'] ) ) {
            return false;
        }

        $encodedData      = str_replace( ' ', '+' , $encode_explode[1] );
        $decoded          = base64_decode( $encodedData );

        if ( false === $decoded ) {
            return false;
        }

        // Initialize WP_Filesystem
        global $wp_filesystem;
        if ( empty( $wp_filesystem ) ) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
            WP_Filesystem();
        }

        // A temp file outside uploads: the client's name never becomes a path,
        // and wp_handle_sideload() checks the type before moving it in.
        $tmp_name = wp_tempnam();

        if ( ! $tmp_name || false === $wp_filesystem->put_contents( $tmp_name, $decoded, FS_CHMOD_FILE ) ) {
            return false;
        }

        $uploaded             = array();
        $uploaded['error']    = '';
        $uploaded['tmp_name'] = $tmp_name;
        $uploaded['name']     = sanitize_file_name( wp_basename( (string) $file['name'] ) );
        $uploaded['type']     = isset( $file['type'] ) ? $file['type'] : '';
        $uploaded['size']     = strlen( $decoded );

        return $uploaded;
    }

    /**
     * Move a decoded temp file into uploads; a refused file is deleted.
     */
    private static function sideload_temp( $file_to_upload ) {
        $uploaded_file = wp_handle_sideload( $file_to_upload, array( 'test_form' => false ) );

        if ( isset( $uploaded_file['error'] ) && file_exists( $file_to_upload['tmp_name'] ) ) {
            wp_delete_file( $file_to_upload['tmp_name'] );
        }

        return $uploaded_file;
    }

    public static function multiple_upload( $file, &$errors = [] ) {
        if ( ! function_exists( 'wp_handle_upload' ) ) {
            require_once( ABSPATH . 'wp-admin/includes/file.php' );
        }

        $number_of_files = count( $file['name'] );
        $attachment_ids = [];

        for( $i = 0; $i < $number_of_files; $i++ ) {
            $file_to_upload = [
                'name'     => $file['name'][$i],
                'type'     => $file['type'][$i],
                'tmp_name' => $file['tmp_name'][$i],
                'error'    => $file['error'][$i],
                'size'     => $file['size'][$i],
            ];

            $size_error = self::size_limit_error( $file_to_upload );

            if ( $size_error ) {
                $errors[] = [
                    'name'    => $file_to_upload['name'],
                    'message' => $size_error,
                ];
                continue;
            }

            // Attachments of tasks, comments, discussions and files are project files.
            $uploaded_file = self::into_protected_dir( function () use ( $file_to_upload ) {
                return wp_handle_upload( $file_to_upload, array( 'test_form' => false ) );
            } );

            // Collect rejections instead of dropping them: array_filter() used to
            // swallow every failure, so a disallowed type came back as a plain
            // success with an empty list and the user was told nothing.
            if ( isset( $uploaded_file['error'] ) ) {
                $errors[] = [
                    'name'    => $file_to_upload['name'],
                    'message' => $uploaded_file['error'],
                ];
                continue;
            }

            $attachment_id = self::attachment_id( $uploaded_file );

            if ( ! $attachment_id ) {
                $errors[] = [
                    'name'    => $file_to_upload['name'],
                    'message' => __( 'The file could not be saved.', 'wedevs-project-manager' ),
                ];
                continue;
            }

            $attachment_ids[] = $attachment_id;
        }

        return $attachment_ids;
    }

    public static function attachment_id( $uploaded_file ) {
        if ( ! function_exists( 'wp_generate_attachment_metadata' ) ) {
            require_once( ABSPATH . 'wp-admin/includes/image.php' );
            require_once( ABSPATH . 'wp-admin/includes/media.php' );
        }
        if ( isset( $uploaded_file['error'] ) ) {
            return;
        }

        $file_location = $uploaded_file['file'];
        $file_name = basename( $uploaded_file['file'] );
        $file_type = wp_check_filetype( $file_name );

        $attachment_data = array(
            'post_mime_type' => $file_type['type'],
            'post_title'     => preg_replace( '/\.[^.]+$/', '', basename( $file_name ) ),
            'post_content'   => '',
            // Private keeps project files out of the public media REST route and attachment pages.
            'post_status'    => 'private'
        );

        $attachment_id = wp_insert_attachment( $attachment_data, $file_location );
        $attachment_metadata = wp_generate_attachment_metadata( $attachment_id, $file_location );

        wp_update_attachment_metadata( $attachment_id, $attachment_metadata );

        return $attachment_id;
    }

    /**
     * One-time switch of files uploaded before 4.1.3 from public to private.
     */
    public static function make_uploads_private() {
        if ( get_option( 'pm_uploads_private' ) ) {
            return;
        }

        global $wpdb;

        $ids = $wpdb->get_col(
            "SELECT p.ID FROM {$wpdb->posts} p
            WHERE p.post_type = 'attachment' AND p.post_status = 'inherit' AND (
                p.ID IN ( SELECT attachment_id FROM {$wpdb->prefix}pm_files WHERE attachment_id IS NOT NULL )
                OR p.ID IN ( SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_pm_kanban_bg' )
            )"
        );

        if ( $wpdb->last_error ) {
            return;
        }

        foreach ( array_chunk( array_map( 'intval', $ids ), 500 ) as $chunk ) {
            $wpdb->query( "UPDATE {$wpdb->posts} SET post_status = 'private' WHERE ID IN (" . implode( ',', $chunk ) . ')' ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- list of ints.
            array_map( 'clean_post_cache', $chunk );
        }

        update_option( 'pm_uploads_private', 1 );
    }

    /**
     * @param int         $attachment_id Attachment id.
     * @param object|null $file_row      The pm_files row, when the caller has it.
     *
     * @return array|false
     */
    public static function get_file( $attachment_id, $file_row = null ) {
        $file = get_post( $attachment_id );

        if ( $file ) {
            // Protected files have no public URL: url and thumb point at the gated route.
            $protected = self::is_protected( $attachment_id );

            // Project files are private attachments; their names must not get the "Private: " prefix.
            $bare_title = function () {
                return '%s';
            };
            add_filter( 'private_title_format', $bare_title );
            $name = get_the_title( $attachment_id );
            remove_filter( 'private_title_format', $bare_title );

            $response  = array(
                'name' => $name,
                'url'  => $protected ? self::gated_url( $attachment_id, $file_row ) : wp_get_attachment_url( $attachment_id ),
            );

            $file_type = wp_check_filetype( $protected ? (string) get_attached_file( $attachment_id ) : $response['url'] );

            if ( wp_attachment_is_image( $attachment_id ) ) {
                $thumb             = $protected ? [ $response['url'] ? add_query_arg( 'size', 'thumbnail', $response['url'] ) : '' ] : wp_get_attachment_image_src( $attachment_id, 'thumbnail' );
                $response['thumb'] = $thumb[0];
                $response['type']  = 'image';
            } else {
                $response['thumb'] = wp_mime_type_icon( $file->post_mime_type );
                $response['type']  = 'file';
            }

            $response['file_extension'] = $file_type['ext'];
            $response['mime_type'] = $file_type['type'];
            
            return $response;
        }

        return false;
    }

    public static function delete( $file_id, $force = true ) {
        do_action( 'wedevs_cpm_delete_attachment', $file_id, $force );
        wp_delete_attachment( $file_id, $force );
    }

    public static function update( $attach_id, $attach_data ) {
        $args = array(
            'ID'         => $attach_id,
            'post_title' => $attach_data['name'],
        );

        wp_update_post( $args );
    }

}
