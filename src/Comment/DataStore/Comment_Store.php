<?php

namespace WeDevs\PM\Comment\DataStore;

use WeDevs\PM\Comment\Models\Comment;
use WeDevs\PM\Core\Abstracts\Base_Store;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Comment persistence (pm_comments).
 */
class Comment_Store extends Base_Store {

    /**
     * @var string
     */
    protected $model = Comment::class;

    /**
     * The first comment of a reply chain: a reply's thread is its top comment.
     *
     * @param int $id Comment id.
     *
     * @return Comment|null
     */
    public function parent_comment( $id ) {
        $comment = $this->read( $id );
        $seen    = [];

        while ( $comment && 'comment' === $comment->commentable_type && ! isset( $seen[ $comment->get_id() ] ) ) {
            $seen[ $comment->get_id() ] = true;
            $comment                    = $this->read( $comment->commentable_id );
        }

        return $comment;
    }

    /**
     * Replies of several comments in one query, by parent id.
     *
     * @param int[] $comment_ids Parent comment ids.
     *
     * @return array Parent id => Comment[].
     */
    public function replies_of( array $comment_ids ) {
        $comment_ids = array_values( array_filter( array_map( 'absint', $comment_ids ) ) );
        $replies     = array_fill_keys( $comment_ids, [] );

        if ( ! $comment_ids ) {
            return $replies;
        }

        $found = $this->paginate( [ 'commentable_type' => 'comment', 'commentable_id' => $comment_ids ], 0, 1, '`created_at` ASC, `id` ASC' );

        foreach ( $found['items'] as $reply ) {
            $replies[ (int) $reply->commentable_id ][] = $reply;
        }

        return $replies;
    }

    /**
     * Number of comments on each of several items of one type.
     *
     * @param string $commentable_type Item type.
     * @param int[]  $commentable_ids  Item ids.
     *
     * @return array Item id => count (items without comments are left out).
     */
    public function count_on( $commentable_type, array $commentable_ids ) {
        global $wpdb;

        $commentable_ids = array_values( array_filter( array_map( 'absint', $commentable_ids ) ) );

        if ( ! $commentable_ids ) {
            return [];
        }

        $table = esc_sql( Comment::table() );
        $rows  = $wpdb->get_results( $wpdb->prepare( "SELECT commentable_id, COUNT(*) AS total FROM {$table} WHERE commentable_type = %s AND commentable_id IN (" . implode( ',', $commentable_ids ) . ') GROUP BY commentable_id', $commentable_type ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- table escaped, absint ids.

        return array_column( array_map( 'get_object_vars', (array) $rows ), 'total', 'commentable_id' );
    }

    /**
     * Delete the comments on an item, without hooks or attachment cleanup, as
     * the bulk deletes always did. With $replies their replies and their file
     * rows go too.
     *
     * @param string $commentable_type Item type.
     * @param int    $commentable_id   Item id.
     * @param bool   $replies          Also delete the replies and the comments' file rows.
     *
     * @return void
     */
    public function delete_on( $commentable_type, $commentable_id, $replies = true ) {
        global $wpdb;

        $table = esc_sql( Comment::table() );
        $ids   = array_map( 'absint', (array) $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$table} WHERE commentable_type = %s AND commentable_id = %d", $commentable_type, $commentable_id ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table escaped.

        if ( ! $ids ) {
            return;
        }

        if ( $replies ) {
            $this->delete_where( [ 'commentable_type' => 'comment', 'commentable_id' => $ids ] );
            ( new \WeDevs\PM\File\DataStore\File_Store() )->delete_where( [ 'fileable_type' => 'comment', 'fileable_id' => $ids ] );
        }

        $this->delete_where( [ 'id' => $ids ] );
    }

    /**
     * mentioned_users is stored serialized.
     *
     * @param array $data Input.
     *
     * @return array
     */
    protected function only_fields( array $data ) {
        $row = parent::only_fields( $data );

        if ( array_key_exists( 'mentioned_users', $row ) ) {
            $row['mentioned_users'] = serialize( $row['mentioned_users'] ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- the stored format; read back with wedevs_pm_safe_unserialize().
        }

        return $row;
    }
}
