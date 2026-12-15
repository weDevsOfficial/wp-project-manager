<?php

namespace WeDevs\PM\File\DataStore;

use WeDevs\PM\File\Models\File;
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
     * Files attached to an item.
     *
     * @param string $fileable_type Item type (task, task_list, discussion_board, comment, ...).
     * @param int    $fileable_id   Item id.
     * @param string $order         ORDER BY clause from code, or '' for table order.
     *
     * @return File[]
     */
    public function attached_to( $fileable_type, $fileable_id, $order = '' ) {
        return $this->paginate( [ 'fileable_type' => $fileable_type, 'fileable_id' => $fileable_id ], 0, 1, $order )['items'];
    }

    /**
     * Ids of files the current user may not see in a project: flagged private
     * (any non-zero `private` meta) and uploaded by someone else. Empty when
     * the user holds view_private_file.
     *
     * @param int $project_id Project id.
     *
     * @return int[]
     */
    public function private_ids( $project_id ) {
        global $wpdb;

        if ( wedevs_pm_user_can( 'view_private_file', $project_id ) ) {
            return [];
        }

        $files = esc_sql( File::table() );
        $meta  = esc_sql( wedevs_pm_tb_prefix() . 'pm_meta' );

        return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare(
            "SELECT DISTINCT m.entity_id FROM {$meta} m INNER JOIN {$files} f ON f.id = m.entity_id WHERE m.project_id = %d AND m.entity_type = 'file' AND m.meta_key = 'private' AND m.meta_value NOT IN ( '0', '', 'false' ) AND ( f.created_by IS NULL OR f.created_by != %d )", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- tables escaped.
            $project_id,
            get_current_user_id()
        ) ) );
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
