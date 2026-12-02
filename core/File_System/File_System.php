<?php

namespace WeDevs\PM\Core\File_System;

require_once( ABSPATH . 'wp-admin/includes/file.php' );

Class File_System {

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

    public static function upload( $file, &$error = null ) {
        if ( ! function_exists( 'wp_handle_upload' ) ) {
            require_once( ABSPATH . 'wp-admin/includes/file.php' );
        }

        // The File Upload Limit setting was never applied by the new UI.
        $error = self::size_limit_error( $file );

        if ( $error ) {
            return 0;
        }

        $uploaded_file = wp_handle_upload( $file, array( 'test_form' => false ) );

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
        $uploaded_file = wp_handle_sideload( $file_to_upload, array( 'test_form' => false ) );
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
            
            $uploaded_file    = wp_handle_sideload( $file_to_upload, array( 'test_form' => false ) );
            $attachment_ids[] = self::attachment_id( $uploaded_file );
        }

        return array_filter( $attachment_ids );
    }


    public static function decode_base64( $file ) {

        $upload_dir       = wp_upload_dir();
        $upload_path      = str_replace( '/', DIRECTORY_SEPARATOR, $upload_dir['path'] ) . DIRECTORY_SEPARATOR;
        $encode_explode   = explode( ',', $file['thumb'] );

        if ( empty( $encode_explode[1] ) ) {
            return false;
        }

        $encodedData      = str_replace( ' ', '+' , $encode_explode[1] );
        $decoded          = base64_decode( $encodedData );
        $filename         = $file['id'] .'-'. $file['name'];

        // Initialize WP_Filesystem
        global $wp_filesystem;
        if ( empty( $wp_filesystem ) ) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
            WP_Filesystem();
        }

        // Replace file_put_contents with WP_Filesystem method
        $image_upload = $wp_filesystem->put_contents( $upload_path . $filename, $decoded, FS_CHMOD_FILE );

        if ( $image_upload === false ) {
            return false;
        }

        $uploaded             = array();
        $uploaded['error']    = '';
        $uploaded['tmp_name'] = $upload_path . $filename;
        $uploaded['name']     = $file['name'];
        $uploaded['type']     = $file['type'];
        $uploaded['size']     = $wp_filesystem->size( $upload_path . $filename );

        return $uploaded;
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

            $uploaded_file = wp_handle_upload( $file_to_upload, array( 'test_form' => false ) );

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
            $wpdb->query( "UPDATE {$wpdb->posts} SET post_status = 'private' WHERE ID IN (" . implode( ',', $chunk ) . ')' );
            array_map( 'clean_post_cache', $chunk );
        }

        update_option( 'pm_uploads_private', 1 );
    }

    public static function get_file( $attachment_id ) {
        $file = get_post( $attachment_id );

        if ( $file ) {
            $response = array(
                'name' => get_the_title( $attachment_id ),
                'url'  => wp_get_attachment_url( $attachment_id ),
            );

            $file_type = wp_check_filetype( $response['url'] );

            if ( wp_attachment_is_image( $attachment_id ) ) {
                $thumb             = wp_get_attachment_image_src( $attachment_id, 'thumbnail' );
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
