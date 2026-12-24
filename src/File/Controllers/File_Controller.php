<?php

namespace WeDevs\PM\File\Controllers;

use WP_REST_Request;
use WeDevs\PM\File\Models\File;
use WeDevs\PM\File\DataStore\File_Store;
use WeDevs\PM\Core\File_System\File_System;
use WeDevs\PM\Common\Traits\Request_Filter;
use WeDevs\PM\Common\DataStore\Meta_Store;
use WeDevs\PM\REST\RestController;
use WeDevs\PM\User\Helper\User_Response;
use WeDevs\PM\Common\Prefetch;
use WeDevs\PM\Common\Privacy;
use WeDevs\PM\Task\DataStore\Task_Store;
use WeDevs\PM\Task_List\DataStore\Task_List_Store;
use WeDevs\PM\Milestone\DataStore\Milestone_Store;
use WeDevs\PM\Discussion_Board\DataStore\Discussion_Board_Store;
use WeDevs\PM\Comment\DataStore\Comment_Store;

class File_Controller extends RestController {

    use Request_Filter;

    /**
     * @var File_Store
     */
    private $store;

    public function __construct() {
        parent::__construct();
        $this->store = new File_Store();
    }

    /**
     * Register this controller's REST routes (pm/v2).
     *
     * @return void
     */
    public function register_routes() {
        $this->route( 'GET', 'projects/{project_id}/files', 'index', [ \WeDevs\PM\Core\Permissions\Access_Project::class ] );
        $this->route( 'POST', 'projects/{project_id}/files', 'store', [ \WeDevs\PM\Core\Permissions\Create_File::class ], null, \WeDevs\PM\File\Sanitizers\File_Sanitizer::class );
        $this->route( 'GET', 'projects/{project_id}/files/{file_id}', 'show', [ \WeDevs\PM\Core\Permissions\Access_Project::class ] );
        $this->route( 'POST', 'projects/{project_id}/files/{file_id}/update', 'rename', [ \WeDevs\PM\Core\Permissions\Edit_File::class ], null, \WeDevs\PM\File\Sanitizers\File_Sanitizer::class );
        $this->route( 'POST', 'projects/{project_id}/files/{file_id}/delete', 'destroy', [ \WeDevs\PM\Core\Permissions\Edit_File::class ] );
        $this->route( 'GET', 'projects/{project_id}/files/{file_id}/users/{user_id}/download', 'download', [ \WeDevs\PM\Core\Permissions\Access_Project::class ] );
        $this->route( 'GET', 'get-mime-type-icon', 'get_mime_type_icon', [ \WeDevs\PM\Core\Permissions\Authentic::class ] );
    }


    public function index( WP_REST_Request $request ) {
        $project_id = intval( $this->url_param( $request, 'project_id' ) );
        $per_page   = intval( $request->get_param( 'per_page' ) );
        $per_page   = $per_page ? $per_page : 200;
        $page       = intval( $request->get_param( 'page' ) );
        $page       = $page ? $page : 1;

        // Files flagged private are only visible to roles holding
        // view_private_file (the uploader always sees their own).
        $private_ids = $this->store->private_ids( $project_id );
        $extra       = $private_ids ? ' AND id NOT IN (' . implode( ',', array_map( 'intval', $private_ids ) ) . ')' : '';
        // Newest first, as the Files screen lists them, so page 1 holds the latest uploads.
        $files       = $this->store->paginate( [ 'project_id' => $project_id ], $per_page, $page, 'id DESC', $extra );

        $response = $this->collection_response( self::prepare_files( $files['items'] ), $files['total'], $per_page, $page );

        return apply_filters( 'wedevs_pm_after_get_files', $response, $files['items'], null, $request->get_params() );
    }

    public function show( WP_REST_Request $request ) {
        $project_id = intval( $this->url_param( $request, 'project_id' ) );
        $file       = $this->store->in_project( $this->url_param( $request, 'file_id' ), $project_id );

        if ( ! $file || in_array( $file->get_id(), $this->store->private_ids( $project_id ), true ) ) {
            return new \WP_Error( 'pm_file', __( 'File not found in this project.', 'wedevs-project-manager' ), [ 'status' => 404 ] );
        }

        return $this->item_response( self::prepare_file( $file ) );
    }

    public function store( WP_REST_Request $request ) {
        $project_id = intval( $this->url_param( $request, 'project_id' ) );

        if ( ! $this->target_in_project( $request, $project_id ) ) {
            return new \WP_Error( 'pm_file', __( 'The item or folder was not found in this project.', 'wedevs-project-manager' ), [ 'status' => 404 ] );
        }

        $media_data = $request->get_file_params();
        $file       = isset( $media_data['file'] ) ? $media_data['file'] : null;
        $upload_error = '';

        $attachment_id = $file ? File_System::upload( $file, $upload_error, true ) : 0;

        if ( ! $attachment_id ) {
            return new \WP_Error( 'pm_file_upload', $upload_error ? $upload_error : __( 'The file could not be saved.', 'wedevs-project-manager' ), [ 'status' => 400 ] );
        }

        $request->set_param( 'attachment_id', $attachment_id );

        $data               = $this->extract_non_empty_values( $request );
        $data['project_id'] = $project_id;
        $file               = $this->store->create_item( $data );

        if ( ! $file ) {
            return new \WP_Error( 'pm_file_upload', __( 'The file could not be saved.', 'wedevs-project-manager' ), [ 'status' => 500 ] );
        }

        return $this->item_response( self::prepare_file( $file ) );
    }

    /**
     * Whether the item a file is put on (fileable) and its folder (parent)
     * are in the project and visible to the user. Both are optional.
     *
     * @param WP_REST_Request $request    Request.
     * @param int             $project_id Route project.
     *
     * @return bool
     */
    private function target_in_project( WP_REST_Request $request, $project_id ) {
        $id     = $request->get_param( 'fileable_id' );
        $type   = $request->get_param( 'fileable_type' );
        $parent = $request->get_param( 'parent' );
        $stores = [
            'task'             => Task_Store::class,
            'task_list'        => Task_List_Store::class,
            'milestone'        => Milestone_Store::class,
            'discussion_board' => Discussion_Board_Store::class,
            'file'             => File_Store::class,
            'comment'          => Comment_Store::class,
        ];

        if ( ! empty( $id ) ) {
            if ( 'project' === $type ) {
                if ( intval( $id ) !== $project_id ) {
                    return false;
                }
            } elseif ( ! is_string( $type ) || ! isset( $stores[ $type ] ) ) {
                return false;
            } else {
                $item = ( new $stores[ $type ]() )->in_project( $id, $project_id );

                if ( ! $item ) {
                    return false;
                }

                if ( 'comment' === $type ? in_array( $item->get_id(), Privacy::hidden_comments(), true ) : Privacy::hides( $type, $item ) ) {
                    return false;
                }
            }
        }

        if ( ! empty( $parent ) ) {
            $folder = $this->store->in_project( $parent, $project_id );

            if ( ! $folder || Privacy::hides( 'file', $folder ) ) {
                return false;
            }
        }

        return true;
    }

    public function rename( WP_REST_Request $request ) {
        $file = $this->store->in_project( $this->url_param( $request, 'file_id' ), $this->url_param( $request, 'project_id' ) );

        if ( ! $file ) {
            return new \WP_Error( 'pm_file', __( 'File not found in this project.', 'wedevs-project-manager' ), [ 'status' => 404 ] );
        }

        File_System::update( $file->attachment_id, array( 'name' => sanitize_file_name( (string) $request->get_param( 'name' ) ) ) );

        return $this->item_response( self::prepare_file( $file ) );
    }

    public function destroy( WP_REST_Request $request ) {
        $project_id = intval( $this->url_param( $request, 'project_id' ) );
        $file       = $this->store->in_project( $this->url_param( $request, 'file_id' ), $project_id );

        if ( ! $file ) {
            wp_send_json_error( [ 'message' => __( 'File not found in this project.', 'wedevs-project-manager' ) ], 404 );
        }

        // A folder's children pointed at a row that no longer exists, so every
        // file inside a deleted folder became unreachable in the UI while its
        // blob and rows stayed behind. Move them up to the folder's own parent.
        $this->store->reparent( $project_id, $file->get_id(), intval( $file->parent ) );

        // Privacy/title/description rows outlived the file they described.
        ( new Meta_Store() )->delete_where( [ 'entity_id' => $file->get_id(), 'project_id' => $project_id, 'entity_type' => 'file' ] );

        File_System::delete( $file->attachment_id );
        $this->store->delete( $file->get_id() );

        wp_send_json_success();
    }

    public function download( WP_REST_Request $request ) {
        $file_id    = intval( $this->url_param( $request, 'file_id' ) );
        $project_id = intval( $this->url_param( $request, 'project_id' ) );

        // Bind the requested id to a file in the gated project. The param may be
        // the pm_files id or the WP attachment id; either way it must resolve to a
        // row in THIS project (prevents streaming any attachment on the site).
        $file_row = $this->store->by_id_or_attachment( $project_id, $file_id );

        // Private files stay hidden from roles without view_private_file, as in show().
        if ( ! $file_row || in_array( $file_row->get_id(), $this->store->private_ids( $project_id ), true ) ) {
            status_header( 404 );
            die( esc_html__( 'file not found', 'wedevs-project-manager' ) );
        }

        $attachment_id = intval( $file_row->attachment_id );
        $path          = get_attached_file( $attachment_id );
        $size          = $request->get_param( 'size' );

        // Previews ask for a generated size of an image (thumbnail).
        if ( $path && is_string( $size ) && '' !== $size && wp_attachment_is_image( $attachment_id ) ) {
            $meta = wp_get_attachment_metadata( $attachment_id );
            $size = sanitize_key( $size );

            if ( ! empty( $meta['sizes'][ $size ]['file'] ) ) {
                $path = path_join( dirname( $path ), wp_basename( $meta['sizes'][ $size ]['file'] ) );
            }
        }

        if ( ! $path || ! is_file( $path ) || ! is_readable( $path ) ) {
            status_header( 404 );
            die( esc_html__( 'file not found', 'wedevs-project-manager' ) );
        }

        $type   = wp_check_filetype( $path );
        $mime   = $type['type'] ? $type['type'] : 'application/octet-stream';
        // Only types a browser shows without running script open inline (previews); the rest download.
        $inline = in_array( $mime, [ 'image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/avif', 'application/pdf' ], true )
            || 1 === preg_match( '#^(video|audio)/#', $mime );

        while ( ob_get_level() ) {
            ob_end_clean();
        }

        nocache_headers();
        header( 'Content-Type: ' . $mime );
        header( 'X-Content-Type-Options: nosniff' );
        // The link carries the REST nonce: a PDF opened inline must not pass it on in Referer.
        header( 'Referrer-Policy: no-referrer' );
        header( 'Content-Length: ' . filesize( $path ) );
        header( sprintf( 'Content-Disposition: %s; filename="%s"', $inline ? 'inline' : 'attachment', str_replace( [ '"', "\r", "\n" ], '', wp_basename( $path ) ) ) );

        // Streamed, not read into memory: project files can be large.
        readfile( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile

        exit;
    }

    function get_mime_type_icon( WP_REST_Request $request ) {
        $type = $request->get_param( 'type' );

        wp_send_json_success([
            'icon' => wp_mime_type_icon( is_scalar( $type ) ? (string) $type : '' )
        ]);
    }

    /**
     * One page of the item's files the user may see, as an include: { data, meta.pagination }.
     *
     * @param string $fileable_type Item type.
     * @param int    $fileable_id   Item id.
     * @param int    $per_page      Page size.
     * @param mixed  $page          Requested page.
     *
     * @return array
     */
    public static function attached_page( $fileable_type, $fileable_id, $per_page, $page ) {
        $page  = max( 1, is_scalar( $page ) ? (int) $page : 1 );
        $files = ( new File_Store() )->paginate( [ 'fileable_type' => $fileable_type, 'fileable_id' => $fileable_id ], $per_page, $page, '', Privacy::where_visible( 'file', 'id' ) );

        return [
            'data' => self::prepare_files( $files['items'] ),
            'meta' => [ 'pagination' => self::pagination( $files['total'], count( $files['items'] ), $per_page, $page ) ],
        ];
    }

    /**
     * Files as prepare_file() answers them, their attachments, meta,
     * comments and users read for all of them at once.
     *
     * @param File[] $files File rows.
     *
     * @return array[]
     */
    public static function prepare_files( array $files ) {
        return Prefetch::run( function () use ( $files ) {
            self::want_files( $files );

            return array_map( [ __CLASS__, 'prepare_file' ], $files );
        } );
    }

    /**
     * Queue files for the batched reads of prepare_file() (inside a Prefetch::run()),
     * and load their attachments and users now.
     *
     * @param File[] $files File rows.
     *
     * @return void
     */
    public static function want_files( array $files ) {
        $attachments = [];
        $comments    = [];
        $users       = [];

        foreach ( $files as $file ) {
            $attachments[] = (int) $file->attachment_id;
            $users[]       = $file->created_by;
            $users[]       = $file->updated_by;

            if ( 'comment' === $file->fileable_type ) {
                $comments[] = $file->fileable_id;
            }
        }

        // Attachment posts and their meta in two queries, not two per file.
        _prime_post_caches( array_filter( $attachments ), false, true );
        Prefetch::want( 'file.meta', array_map( function ( File $file ) {
            return $file->get_id();
        }, $files ) );
        Prefetch::want( 'file.comment', $comments );
        User_Response::prime( $users );
    }

    /**
     * A file as the screens read it, also nested in comments, discussions,
     * tasks and lists.
     *
     * @param File $file File row.
     *
     * @return array
     */
    public static function prepare_file( File $file ) {
        $store      = new File_Store();
        $attachment = File_System::get_file( $file->attachment_id, $file );

        $data = array_merge( [
            'id'            => $file->get_id(),
            'fileable_id'   => $file->fileable_id,
            'fileable_type' => $file->fileable_type,
            'directory'     => $file->directory,
            'attachment_id' => $file->attachment_id,
            'attached_at'   => wedevs_pm_format_date( $file->created_at ),
            // A comment the user may not see (on a private item) is not returned.
            'fileable'      => 'comment' === $file->fileable_type && ! in_array( (int) $file->fileable_id, Privacy::hidden_comments(), true ) ? Prefetch::get( 'file.comment', $file->fileable_id, function ( $ids ) use ( $store ) {
                return $store->comment_rows( $ids );
            } ) : null,
            'meta'          => Prefetch::get( 'file.meta', $file->get_id(), function ( $ids ) use ( $store ) {
                return $store->meta_values_of( 'file', $ids );
            }, [] ),
        ], is_array( $attachment ) ? $attachment : [] );

        $includes = self::includes( 'wedevs_pm_file_transformer_default_includes', [ 'creator', 'updater' ], [] );

        foreach ( [ 'creator' => 'created_by', 'updater' => 'updated_by' ] as $key => $column ) {
            if ( in_array( $key, $includes, true ) ) {
                $data[ $key ] = User_Response::item( $file->{$column} );
            }
        }

        return $data;
    }
}




