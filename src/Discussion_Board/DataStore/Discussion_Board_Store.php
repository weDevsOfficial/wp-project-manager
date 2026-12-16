<?php

namespace WeDevs\PM\Discussion_Board\DataStore;

use WeDevs\PM\Discussion_Board\Models\Discussion_Board;
use WeDevs\PM\Core\Abstracts\Base_Store;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Discussion persistence: pm_boards rows of type discussion_board.
 */
class Discussion_Board_Store extends Base_Store {

    /**
     * @var string
     */
    protected $model = Discussion_Board::class;

    /**
     * @var array
     */
    protected $scope = [ 'type' => 'discussion_board' ];

    /**
     * user_ids() of many discussions in one query.
     *
     * @param int[] $board_ids Discussion ids.
     *
     * @return array Discussion id => user ids; discussions without users are left out.
     */
    public function user_ids_of( array $board_ids ) {
        global $wpdb;

        $board_ids = array_values( array_unique( array_filter( array_map( 'absint', $board_ids ) ) ) );
        $ids       = [];

        if ( ! $board_ids ) {
            return [];
        }

        $boardables = esc_sql( wedevs_pm_tb_prefix() . 'pm_boardables' );
        $rows       = $wpdb->get_results( "SELECT b.board_id, b.boardable_id FROM {$boardables} b INNER JOIN {$wpdb->users} u ON u.ID = b.boardable_id WHERE b.board_id IN (" . implode( ',', $board_ids ) . ") AND b.board_type = 'discussion_board' AND b.boardable_type = 'user' ORDER BY b.id" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- tables escaped, absint ids.

        foreach ( (array) $rows as $row ) {
            $ids[ (int) $row->board_id ][] = (int) $row->boardable_id;
        }

        return $ids;
    }

    /**
     * Ids of the users linked to a discussion that still exist.
     *
     * @param int $board_id Discussion id.
     *
     * @return int[]
     */
    public function user_ids( $board_id ) {
        global $wpdb;

        $boardables = esc_sql( wedevs_pm_tb_prefix() . 'pm_boardables' );

        return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare(
            "SELECT b.boardable_id FROM {$boardables} b INNER JOIN {$wpdb->users} u ON u.ID = b.boardable_id WHERE b.board_id = %d AND b.board_type = 'discussion_board' AND b.boardable_type = 'user' ORDER BY b.id", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- tables escaped.
            $board_id
        ) ) );
    }

    /**
     * A page of the discussions in a milestone, newest first.
     *
     * @param int    $milestone_id Milestone id.
     * @param int    $per_page     Page size.
     * @param int    $page         1-based page.
     * @param string $extra        Prepared condition on the boards table alias "d" (privacy), or ''.
     *
     * @return array { items: Discussion_Board[], total: int }
     */
    public function in_milestone( $milestone_id, $per_page, $page, $extra = '' ) {
        global $wpdb;

        $boards     = esc_sql( Discussion_Board::table() );
        $boardables = esc_sql( wedevs_pm_tb_prefix() . 'pm_boardables' );
        $from       = $wpdb->prepare( " FROM {$boards} d INNER JOIN {$boardables} b ON d.id = b.boardable_id WHERE b.board_id = %d AND b.board_type = 'milestone' AND b.boardable_type = 'discussion_board' AND d.type = 'discussion_board'", $milestone_id ) . $extra; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- tables escaped.
        $total      = (int) $wpdb->get_var( 'SELECT COUNT(*)' . $from ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared above.

        if ( ! $total ) {
            return [ 'items' => [], 'total' => 0 ];
        }

        $rows = $wpdb->get_results( 'SELECT d.*' . $from . $wpdb->prepare( ' ORDER BY d.created_at DESC LIMIT %d OFFSET %d', $per_page, ( max( 1, (int) $page ) - 1 ) * $per_page ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared above.

        return [
            'items' => array_map( function ( $row ) {
                return new Discussion_Board( $row );
            }, (array) $rows ),
            'total' => $total,
        ];
    }
}
