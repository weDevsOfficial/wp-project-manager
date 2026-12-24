<?php

namespace WeDevs\PM\Milestone\DataStore;

use WeDevs\PM\Milestone\Models\Milestone;
use WeDevs\PM\Core\Abstracts\Base_Store;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Milestone persistence: pm_boards rows of type milestone, their
 * achieve_date meta and the lists, tasks and discussions linked to them.
 */
class Milestone_Store extends Base_Store {

    /**
     * @var string
     */
    protected $model = Milestone::class;

    /**
     * @var array
     */
    protected $scope = [ 'type' => 'milestone' ];

    /**
     * Stored achieve_date, or null when the milestone has no such meta row.
     *
     * @param int $milestone_id Milestone id.
     *
     * @return string|null
     */
    public function achieve_date( $milestone_id ) {
        global $wpdb;

        $meta = esc_sql( wedevs_pm_tb_prefix() . 'pm_meta' );
        $row  = $wpdb->get_row( $wpdb->prepare( "SELECT meta_value FROM {$meta} WHERE entity_id = %d AND entity_type = 'milestone' AND meta_key = 'achieve_date' LIMIT 1", $milestone_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table escaped.

        return $row ? wedevs_pm_safe_unserialize( $row->meta_value ) : null;
    }

    /**
     * Ids of the items of one type linked to a milestone, in link order.
     *
     * @param int    $milestone_id Milestone id.
     * @param string $type         task_list, discussion_board or task.
     *
     * @return int[]
     */
    public function linked_ids( $milestone_id, $type ) {
        global $wpdb;

        $boardables = esc_sql( wedevs_pm_tb_prefix() . 'pm_boardables' );
        $join       = 'task' === $type
            ? esc_sql( wedevs_pm_tb_prefix() . 'pm_tasks' ) . ' i ON i.id = b.boardable_id'
            : $wpdb->prepare( esc_sql( Milestone::table() ) . ' i ON i.id = b.boardable_id AND i.type = %s', $type ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table escaped.

        return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare(
            "SELECT b.boardable_id FROM {$boardables} b INNER JOIN {$join} WHERE b.board_id = %d AND b.board_type = 'milestone' AND b.boardable_type = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- tables escaped, join prepared.
            $milestone_id,
            $type
        ) ) );
    }

    /**
     * Top-level tasks of a milestone, through its lists and linked directly.
     *
     * @param int $milestone_id Milestone id.
     *
     * @return array { total: int, completed: int }
     */
    public function task_count( $milestone_id ) {
        global $wpdb;

        $tasks      = esc_sql( wedevs_pm_tb_prefix() . 'pm_tasks' );
        $boardables = esc_sql( wedevs_pm_tb_prefix() . 'pm_boardables' );
        $list_ids   = $this->linked_ids( $milestone_id, 'task_list' );
        $counts     = [ 'total' => 0, 'completed' => 0 ];
        $queries    = [
            $wpdb->prepare( "b.board_id = %d AND b.board_type = 'milestone'", $milestone_id ),
        ];

        if ( $list_ids ) {
            array_unshift( $queries, 'b.board_id IN (' . implode( ',', $list_ids ) . ") AND b.board_type = 'task_list'" );
        }

        foreach ( $queries as $where ) {
            $row = $wpdb->get_row( "SELECT COUNT(*) AS total, SUM( CASE WHEN t.status = 1 THEN 1 ELSE 0 END ) AS completed FROM {$boardables} b INNER JOIN {$tasks} t ON t.id = b.boardable_id WHERE {$where} AND b.boardable_type = 'task' AND t.parent_id = 0" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- tables escaped, conditions prepared or ints.

            $counts['total']     += (int) ( $row->total ?? 0 );
            $counts['completed'] += (int) ( $row->completed ?? 0 );
        }

        return $counts;
    }

    /**
     * The first milestone an item (task list, discussion) is linked to.
     *
     * @param string $boardable_type task_list or discussion_board.
     * @param int    $boardable_id   Item id.
     *
     * @return Milestone|null
     */
    public function for_item( $boardable_type, $boardable_id ) {
        global $wpdb;

        $boards     = esc_sql( Milestone::table() );
        $boardables = esc_sql( wedevs_pm_tb_prefix() . 'pm_boardables' );
        $row        = $wpdb->get_row( $wpdb->prepare( "SELECT m.* FROM {$boards} m INNER JOIN {$boardables} b ON m.id = b.board_id WHERE b.boardable_id = %d AND b.board_type = 'milestone' AND b.boardable_type = %s AND m.type = 'milestone' LIMIT 1", $boardable_id, $boardable_type ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- tables escaped.

        return $row ? new Milestone( $row ) : null;
    }

    /**
     * achieve_date() of many milestones in one query.
     *
     * @param int[] $milestone_ids Milestone ids.
     *
     * @return array Milestone id => date; milestones without one are left out.
     */
    public function achieve_dates( array $milestone_ids ) {
        global $wpdb;

        $milestone_ids = array_values( array_unique( array_filter( array_map( 'absint', $milestone_ids ) ) ) );
        $dates         = [];

        if ( ! $milestone_ids ) {
            return [];
        }

        $meta = esc_sql( wedevs_pm_tb_prefix() . 'pm_meta' );

        foreach ( (array) $wpdb->get_results( "SELECT entity_id, meta_value FROM {$meta} WHERE entity_id IN (" . implode( ',', $milestone_ids ) . ") AND entity_type = 'milestone' AND meta_key = 'achieve_date' ORDER BY id" ) as $row ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- table escaped, absint ids.
            if ( ! array_key_exists( (int) $row->entity_id, $dates ) ) {
                $dates[ (int) $row->entity_id ] = wedevs_pm_safe_unserialize( $row->meta_value );
            }
        }

        return $dates;
    }

    /**
     * linked_ids() of many milestones in one query.
     *
     * @param int[]  $milestone_ids Milestone ids.
     * @param string $type          task, task_list or discussion_board.
     *
     * @return array Milestone id => item ids; milestones without items are left out.
     */
    public function linked_ids_of( array $milestone_ids, $type ) {
        global $wpdb;

        $milestone_ids = array_values( array_unique( array_filter( array_map( 'absint', $milestone_ids ) ) ) );
        $ids           = [];

        if ( ! $milestone_ids ) {
            return [];
        }

        $boardables = esc_sql( wedevs_pm_tb_prefix() . 'pm_boardables' );
        $join       = 'task' === $type
            ? esc_sql( wedevs_pm_tb_prefix() . 'pm_tasks' ) . ' i ON i.id = b.boardable_id'
            : $wpdb->prepare( esc_sql( Milestone::table() ) . ' i ON i.id = b.boardable_id AND i.type = %s', $type ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table escaped.
        $rows       = $wpdb->get_results( $wpdb->prepare(
            "SELECT b.board_id, b.boardable_id FROM {$boardables} b INNER JOIN {$join} WHERE b.board_id IN (" . implode( ',', $milestone_ids ) . ") AND b.board_type = 'milestone' AND b.boardable_type = %s ORDER BY b.id", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- tables escaped, join prepared, absint ids.
            $type
        ) );

        foreach ( (array) $rows as $row ) {
            $ids[ (int) $row->board_id ][] = (int) $row->boardable_id;
        }

        return $ids;
    }

    /**
     * task_count() of many milestones: one query for their lists' tasks, one
     * for the tasks linked to them directly.
     *
     * @param int[] $milestone_ids Milestone ids.
     *
     * @return array Milestone id => { total, completed }.
     */
    public function task_counts( array $milestone_ids ) {
        global $wpdb;

        $milestone_ids = array_values( array_unique( array_filter( array_map( 'absint', $milestone_ids ) ) ) );
        $lists         = $this->linked_ids_of( $milestone_ids, 'task_list' );
        $tasks         = esc_sql( wedevs_pm_tb_prefix() . 'pm_tasks' );
        $boardables    = esc_sql( wedevs_pm_tb_prefix() . 'pm_boardables' );
        $counts        = [];
        // Counts match what the viewer can list: private tasks they may not see are left out.
        $hidden        = \WeDevs\PM\Common\Privacy::hidden_ids( 'task' );
        $not_hidden    = $hidden ? ' AND t.id NOT IN (' . implode( ',', array_map( 'absint', $hidden ) ) . ')' : '';
        $by_board      = function ( $board_ids, $board_type ) use ( $wpdb, $tasks, $boardables, $not_hidden ) {
            $found = [];

            if ( ! $board_ids ) {
                return $found;
            }

            $rows = $wpdb->get_results( $wpdb->prepare( "SELECT b.board_id, COUNT(*) AS total, SUM( CASE WHEN t.status = 1 THEN 1 ELSE 0 END ) AS completed FROM {$boardables} b INNER JOIN {$tasks} t ON t.id = b.boardable_id WHERE b.board_id IN (" . implode( ',', array_map( 'absint', $board_ids ) ) . ") AND b.board_type = %s AND b.boardable_type = 'task' AND t.parent_id = 0{$not_hidden} GROUP BY b.board_id", $board_type ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- tables escaped, absint ids.

            foreach ( (array) $rows as $row ) {
                $found[ (int) $row->board_id ] = [ (int) $row->total, (int) $row->completed ];
            }

            return $found;
        };
        $list_counts   = $by_board( array_unique( array_merge( [], ...array_values( $lists ) ) ), 'task_list' );
        $direct        = $by_board( $milestone_ids, 'milestone' );

        foreach ( $milestone_ids as $id ) {
            $counts[ $id ] = [ 'total' => 0, 'completed' => 0 ];

            // Each list once, as the one-milestone query's IN () counted it.
            foreach ( array_merge( isset( $lists[ $id ] ) ? array_unique( $lists[ $id ] ) : [], [ null ] ) as $list_id ) {
                $row = null === $list_id ? ( isset( $direct[ $id ] ) ? $direct[ $id ] : null ) : ( isset( $list_counts[ $list_id ] ) ? $list_counts[ $list_id ] : null );

                if ( $row ) {
                    $counts[ $id ]['total']     += $row[0];
                    $counts[ $id ]['completed'] += $row[1];
                }
            }
        }

        return $counts;
    }

    /**
     * for_item() of many items in one query.
     *
     * @param string $boardable_type Item type.
     * @param int[]  $boardable_ids  Item ids.
     *
     * @return Milestone[] Item id => milestone; items in no milestone are left out.
     */
    public function for_items( $boardable_type, array $boardable_ids ) {
        global $wpdb;

        $boardable_ids = array_values( array_unique( array_filter( array_map( 'absint', $boardable_ids ) ) ) );

        if ( ! $boardable_ids ) {
            return [];
        }

        $boards     = esc_sql( Milestone::table() );
        $boardables = esc_sql( wedevs_pm_tb_prefix() . 'pm_boardables' );
        $milestones = [];
        $rows       = $wpdb->get_results( $wpdb->prepare( "SELECT m.*, b.boardable_id AS pm_item_id FROM {$boards} m INNER JOIN {$boardables} b ON m.id = b.board_id WHERE b.boardable_id IN (" . implode( ',', $boardable_ids ) . ") AND b.board_type = 'milestone' AND b.boardable_type = %s AND m.type = 'milestone' ORDER BY b.id", $boardable_type ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- tables escaped, absint ids.

        foreach ( (array) $rows as $row ) {
            $item_id = (int) $row->pm_item_id;

            unset( $row->pm_item_id );

            if ( ! isset( $milestones[ $item_id ] ) ) {
                $milestones[ $item_id ] = new Milestone( $row );
            }
        }

        return $milestones;
    }

    /**
     * Milestone rows of task lists the user may see, keyed by list id, with
     * status as its name.
     *
     * @param int[] $list_ids Task list ids.
     *
     * @return array List id => milestone row (array).
     */
    public function for_lists( array $list_ids ) {
        global $wpdb;

        $list_ids = array_values( array_filter( array_map( 'absint', $list_ids ) ) );

        if ( ! $list_ids ) {
            return [];
        }

        $boards     = esc_sql( Milestone::table() );
        $boardables = esc_sql( wedevs_pm_tb_prefix() . 'pm_boardables' );
        $rows       = $wpdb->get_results( "SELECT m.*, b.boardable_id AS list_id FROM {$boards} m LEFT JOIN {$boardables} b ON m.id = b.board_id WHERE m.type = 'milestone' AND b.board_type = 'milestone' AND b.boardable_id IN (" . implode( ',', $list_ids ) . ") AND b.boardable_type = 'task_list'" . \WeDevs\PM\Common\Privacy::where_visible( 'milestone', 'm.id' ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- tables escaped, absint ids.
        $returns    = [];

        foreach ( (array) $rows as $row ) {
            $row['id']                  = (int) $row['id'];
            $row['status']              = ( new Milestone( $row ) )->status_name();
            $returns[ $row['list_id'] ] = $row;
        }

        return $returns;
    }

    /**
     * Not-complete milestones, in some projects or all, with their project
     * title, achieve_date and the counts of the tasks linked to them.
     *
     * @param int[]|null $project_ids Projects, or null for all.
     *
     * @return Milestone[] Each also has project_title, achieve_date, total_tasks and completed_tasks.
     */
    public function open_milestones( $project_ids = null ) {
        global $wpdb;

        $boards     = esc_sql( Milestone::table() );
        $boardables = esc_sql( wedevs_pm_tb_prefix() . 'pm_boardables' );
        $tasks      = esc_sql( wedevs_pm_tb_prefix() . 'pm_tasks' );
        $projects   = esc_sql( wedevs_pm_tb_prefix() . 'pm_projects' );
        $meta       = esc_sql( wedevs_pm_tb_prefix() . 'pm_meta' );
        $where      = "m.type = 'milestone' AND m.status != " . Milestone::COMPLETE;

        if ( null !== $project_ids ) {
            $project_ids = array_values( array_filter( array_map( 'absint', $project_ids ) ) );
            $where      .= ' AND m.project_id IN (' . ( $project_ids ? implode( ',', $project_ids ) : '0' ) . ')';
        }

        $rows = $wpdb->get_results(
            "SELECT m.*, p.title AS project_title,
                ( SELECT ad.meta_value FROM {$meta} ad WHERE ad.entity_id = m.id AND ad.entity_type = 'milestone' AND ad.meta_key = 'achieve_date' LIMIT 1 ) AS achieve_date,
                ( SELECT COUNT(*) FROM {$tasks} t INNER JOIN {$boardables} b ON t.id = b.boardable_id WHERE b.board_id = m.id AND b.boardable_type = 'task' AND b.board_type = 'milestone' ) AS total_tasks,
                ( SELECT COUNT(*) FROM {$tasks} t INNER JOIN {$boardables} b ON t.id = b.boardable_id WHERE b.board_id = m.id AND b.boardable_type = 'task' AND b.board_type = 'milestone' AND t.status = 1 ) AS completed_tasks
            FROM {$boards} m LEFT JOIN {$projects} p ON p.id = m.project_id
            WHERE {$where}" // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- tables escaped, ids absint.
        );

        return array_map( function ( $row ) {
            return new Milestone( $row );
        }, (array) $rows );
    }

    /**
     * Delete a milestone with its links and meta.
     *
     * @param int $id Milestone id.
     *
     * @return bool
     */
    public function delete( $id ) {
        global $wpdb;

        $boardables = esc_sql( wedevs_pm_tb_prefix() . 'pm_boardables' );
        $meta       = esc_sql( wedevs_pm_tb_prefix() . 'pm_meta' );

        $wpdb->query( $wpdb->prepare( "DELETE FROM {$boardables} WHERE board_id = %d AND board_type = 'milestone'", $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table escaped.
        $wpdb->query( $wpdb->prepare( "DELETE FROM {$meta} WHERE entity_id = %d AND entity_type = 'milestone'", $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table escaped.

        return parent::delete( $id );
    }

    /**
     * status is written as its stored number; a name is mapped to it.
     *
     * @param array $data Input.
     *
     * @return array
     */
    protected function only_fields( array $data ) {
        $row = parent::only_fields( $data );

        if ( array_key_exists( 'status', $row ) ) {
            $status        = strtolower( (string) $row['status'] );
            $row['status'] = array_key_exists( $status, Milestone::STATUSES ) ? $status : array_search( $status, Milestone::STATUSES ); // phpcs:ignore WordPress.PHP.StrictInArray.MissingTrueStrict -- names and numbers, as before.
        }

        return $row;
    }
}
