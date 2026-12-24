<?php

namespace WeDevs\PM\File\DataStore;

use WeDevs\PM\File\Models\File;
use WeDevs\PM\Common\Privacy;
use WeDevs\PM\Core\Abstracts\Base_Store;
use WeDevs\PM\Core\File_System\File_System;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * File persistence (pm_files and the files' pm_meta rows).
 */
class File_Store extends Base_Store {

    /**
     * @var string
     */
    protected $model = File::class;

    /**
     * Files attached to an item, without the private files the user may not see.
     *
     * @param string $fileable_type Item type (task, task_list, discussion_board, comment, ...).
     * @param int    $fileable_id   Item id.
     * @param string $order         ORDER BY clause from code, or '' for table order.
     *
     * @return File[]
     */
    public function attached_to( $fileable_type, $fileable_id, $order = '' ) {
        return $this->paginate( [ 'fileable_type' => $fileable_type, 'fileable_id' => $fileable_id ], 0, 1, $order, Privacy::where_visible( 'file', 'id' ) )['items'];
    }

    /**
     * attached_to() of many items in one query (unordered reads come back by id).
     *
     * @param string $fileable_type Item type.
     * @param int[]  $fileable_ids  Item ids.
     * @param string $order         ORDER BY from code, or '' for id order.
     *
     * @return array Item id => File[]; items without files are left out.
     */
    public function attached_to_many( $fileable_type, array $fileable_ids, $order = '' ) {
        $fileable_ids = array_values( array_unique( array_filter( array_map( 'absint', $fileable_ids ) ) ) );
        $files        = [];

        foreach ( $fileable_ids ? $this->paginate( [ 'fileable_type' => $fileable_type, 'fileable_id' => $fileable_ids ], 0, 1, '' === $order ? '`id` ASC' : $order, Privacy::where_visible( 'file', 'id' ) )['items'] : [] as $file ) {
            $files[ (int) $file->fileable_id ][] = $file;
        }

        return $files;
    }

    /**
     * The private files of many projects together, as private_ids() reads
     * them (Privacy, once per request).
     *
     * @param int[] $project_ids Project ids.
     *
     * @return int[]
     */
    public function private_ids_of( array $project_ids ) {
        // Privacy reads every project of the user at once; ids of other projects match nothing here.
        return Privacy::hidden_ids( 'file' );
    }

    /**
     * Ids of files the current user may not see (Privacy): private files, what
     * private folders hold, and files attached to a hidden item or comment,
     * unless they uploaded them.
     *
     * @param int $project_id Project id.
     *
     * @return int[]
     */
    public function private_ids( $project_id ) {
        return $this->private_ids_of( [ $project_id ] );
    }

    /**
     * comment_row() of many comments in one query.
     *
     * @param int[] $comment_ids Comment ids.
     *
     * @return array Comment id => raw row; missing comments are left out.
     */
    public function comment_rows( array $comment_ids ) {
        global $wpdb;

        $comment_ids = array_values( array_unique( array_filter( array_map( 'absint', $comment_ids ) ) ) );
        $rows        = [];

        if ( ! $comment_ids ) {
            return [];
        }

        $table = esc_sql( wedevs_pm_tb_prefix() . 'pm_comments' );

        foreach ( (array) $wpdb->get_results( "SELECT * FROM {$table} WHERE id IN (" . implode( ',', $comment_ids ) . ')', ARRAY_A ) as $row ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- table escaped, absint ids.
            $rows[ (int) $row['id'] ] = $row;
        }

        return $rows;
    }

    /**
     * The comment a comment attachment belongs to, as its raw row.
     *
     * @param int $comment_id Comment id.
     *
     * @return array|null
     */
    public function comment_row( $comment_id ) {
        global $wpdb;

        $table = esc_sql( wedevs_pm_tb_prefix() . 'pm_comments' );
        $row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $comment_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table escaped.

        return $row ? $row : null;
    }

    /**
     * Delete an item's files: their attachments, then the rows. Only the ids
     * in $file_ids when given.
     *
     * @param string $fileable_type Item type.
     * @param int    $fileable_id   Item id.
     * @param int[]  $file_ids      File ids, or empty for all.
     *
     * @return void
     */
    public function detach( $fileable_type, $fileable_id, array $file_ids = [] ) {
        global $wpdb;

        $where = [ 'fileable_type' => $fileable_type, 'fileable_id' => $fileable_id ];

        if ( $file_ids ) {
            $where['id'] = array_map( 'intval', $file_ids );
        }

        $files = $this->paginate( $where )['items'];

        foreach ( $files as $file ) {
            File_System::delete( $file->attachment_id );
        }

        if ( $files ) {
            $table = esc_sql( File::table() );
            $ids   = implode( ',', array_map( function ( $file ) {
                return $file->get_id();
            }, $files ) );

            $wpdb->query( "DELETE FROM {$table} WHERE id IN ({$ids})" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table escaped, ids from rows.
        }
    }

    /**
     * A project's file by its id or by its attachment id; a row with that id
     * wins over another row whose attachment id matches.
     *
     * @param int $project_id Project id.
     * @param int $id         File id or attachment id.
     *
     * @return File|null
     */
    public function by_id_or_attachment( $project_id, $id ) {
        global $wpdb;

        $table = esc_sql( File::table() );
        $row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE project_id = %d AND ( id = %d OR attachment_id = %d ) ORDER BY id = %d DESC LIMIT 1", $project_id, $id, $id, $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table escaped.

        return $row ? new File( $row ) : null;
    }

    /**
     * Move the children of a folder to another parent, without hooks.
     *
     * @param int $project_id Project id.
     * @param int $parent     Folder id.
     * @param int $new_parent New parent id.
     *
     * @return void
     */
    public function reparent( $project_id, $parent, $new_parent ) {
        global $wpdb;

        $wpdb->update( File::table(), [ 'parent' => (int) $new_parent, 'updated_at' => current_time( 'mysql' ) ], [ 'parent' => (int) $parent, 'project_id' => (int) $project_id ] );
    }

    /**
     * Delete every file of a project: attachments and rows.
     *
     * @param int $project_id Project id.
     *
     * @return void
     */
    public function delete_for_project( $project_id ) {
        global $wpdb;

        $table = esc_sql( File::table() );

        foreach ( $this->paginate( [ 'project_id' => $project_id ] )['items'] as $file ) {
            File_System::delete( $file->attachment_id );
        }

        $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE project_id = %d", $project_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table escaped.
    }
}
