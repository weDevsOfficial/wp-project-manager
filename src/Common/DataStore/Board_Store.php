<?php

namespace WeDevs\PM\Common\DataStore;

use WeDevs\PM\Common\Models\Board;
use WeDevs\PM\Common\Privacy;
use WeDevs\PM\Core\Abstracts\Base_Store;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * pm_boards rows of any type.
 */
class Board_Store extends Base_Store {

    /**
     * @var string
     */
    protected $model = Board::class;

    /**
     * Boards for the search, newest first, each with `metas`: its privacy
     * meta rows set to 1 (the ids), as the eager-loaded metas gave them.
     *
     * @param array  $where Column => value, as query()'s where.
     * @param string $extra Prepared condition from code (" AND ...").
     *
     * @return Board[]
     */
    public function search( array $where, $extra ) {
        global $wpdb;

        $boards = $this->query( [ 'where' => $where, 'extra' => $extra, 'orderby' => 'created_at', 'order' => 'DESC' ] );

        if ( ! $boards ) {
            return [];
        }

        $meta    = esc_sql( wedevs_pm_tb_prefix() . 'pm_meta' );
        $ids     = array_map( function ( Board $board ) {
            return $board->get_id();
        }, $boards );
        $private = [];

        foreach ( (array) $wpdb->get_results( "SELECT id, entity_id FROM {$meta} WHERE entity_id IN (" . implode( ',', $ids ) . ") AND entity_type IN ( 'milestone', 'task_list', 'discussion_board' ) AND meta_key = 'privacy' AND meta_value = 1 ORDER BY id" ) as $row ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- table escaped, ids are ints.
            $private[ (int) $row->entity_id ][] = (int) $row->id;
        }

        foreach ( $boards as $board ) {
            $board->set_prop( 'metas', isset( $private[ $board->get_id() ] ) ? $private[ $board->get_id() ] : [] );
        }

        return $boards;
    }

    /**
     * Condition that drops the private lists, milestones and discussions the
     * user may not see.
     *
     * @param string $id_col Board id column.
     *
     * @return string " AND ..." or ''.
     */
    private static function visible_boards( $id_col ) {
        return Privacy::where_visible( 'task_list', $id_col ) . Privacy::where_visible( 'milestone', $id_col ) . Privacy::where_visible( 'discussion_board', $id_col );
    }

    /**
     * of_task() totals of many tasks in one query.
     *
     * @param int[] $task_ids Task ids.
     *
     * @return int[] Task id => board count; tasks on no board are left out.
     */
    public function task_counts( array $task_ids ) {
        global $wpdb;

        $task_ids = array_values( array_unique( array_filter( array_map( 'absint', $task_ids ) ) ) );

        if ( ! $task_ids ) {
            return [];
        }

        $boards     = esc_sql( Board::table() );
        $boardables = esc_sql( wedevs_pm_tb_prefix() . 'pm_boardables' );
        $rows       = $wpdb->get_results( "SELECT l.boardable_id AS task_id, COUNT(*) AS total FROM {$boards} b INNER JOIN {$boardables} l ON b.id = l.board_id WHERE l.boardable_id IN (" . implode( ',', $task_ids ) . ") AND l.boardable_type = 'task'" . self::visible_boards( 'b.id' ) . ' GROUP BY l.boardable_id' ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- tables escaped, absint ids.

        return array_map( 'intval', array_column( array_map( 'get_object_vars', (array) $rows ), 'total', 'task_id' ) );
    }

    /**
     * Boards a task is linked to (any board type) and the user may see,
     * newest first.
     *
     * @param int $task_id  Task id.
     * @param int $per_page Page size; 0 counts only.
     * @param int $page     1-based page.
     *
     * @return array { items: Board[], total: int }
     */
    public function of_task( $task_id, $per_page = 0, $page = 1 ) {
        global $wpdb;

        $boards     = esc_sql( Board::table() );
        $boardables = esc_sql( wedevs_pm_tb_prefix() . 'pm_boardables' );
        $from       = $wpdb->prepare( " FROM {$boards} b INNER JOIN {$boardables} l ON b.id = l.board_id WHERE l.boardable_id = %d AND l.boardable_type = 'task'", $task_id ) . self::visible_boards( 'b.id' ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- tables escaped.
        $total      = (int) $wpdb->get_var( 'SELECT COUNT(*)' . $from ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared above.

        if ( ! $total || $per_page < 1 ) {
            return [ 'items' => [], 'total' => $total ];
        }

        $rows = $wpdb->get_results( 'SELECT b.*' . $from . $wpdb->prepare( ' ORDER BY b.created_at DESC LIMIT %d OFFSET %d', $per_page, ( max( 1, (int) $page ) - 1 ) * $per_page ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared above.

        return [
            'items' => array_map( function ( $row ) {
                return new Board( $row );
            }, (array) $rows ),
            'total' => $total,
        ];
    }
}
