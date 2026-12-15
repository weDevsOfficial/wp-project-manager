<?php

namespace WeDevs\PM\Task\DataStore;

use WeDevs\PM\Task\Models\Task;
use WeDevs\PM\Core\Abstracts\Base_Model;
use WeDevs\PM\Core\Abstracts\Base_Store;
use WeDevs\PM\Common\Privacy;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Task persistence: pm_tasks rows and the task side of their list links.
 */
class Task_Store extends Base_Store {

    /**
     * @var string
     */
    protected $model = Task::class;

    /**
     * Enum column => Task static map of its names.
     */
    const ENUMS = [
        'status'     => 'status',
        'priority'   => 'priorities',
        'recurrent'  => 'recurrency',
        'payable'    => 'payability',
        'complexity' => 'complexity',
    ];

    /**
     * Insert a task. Names and dates are stored the way the ORM's mutators
     * stored them, and priority defaults to medium as the model did.
     *
     * @param array $data   Column values.
     * @param bool  $events See Base_Store::create_item().
     *
     * @return Task|null
     */
    public function create_item( array $data, $events = true ) {
        return parent::create_item( self::normalize( array_merge( [ 'priority' => 1 ], $data ) ), $events );
    }

    /**
     * @param Base_Model $item Stored task.
     * @param array      $data New column values (names or stored values).
     *
     * @return Task
     */
    public function update_item( Base_Model $item, array $data ) {
        return parent::update_item( $item, self::normalize( $data ) );
    }

    /**
     * Column values as the ORM's mutators stored them: an enum name becomes
     * its stored value, a stored value or NULL stays, and start_at/due_date become
     * 'Y-m-d H:i:s' in the site's timezone (null when not a date).
     *
     * @param array $data Column values.
     *
     * @return array
     */
    public static function normalize( array $data ) {
        foreach ( self::ENUMS as $column => $map ) {
            // NULL stays NULL, as a copied row kept it.
            if ( isset( $data[ $column ] ) ) {
                $names           = Task::$$map;
                $value           = is_scalar( $data[ $column ] ) ? strtolower( (string) $data[ $column ] ) : '';
                $data[ $column ] = array_key_exists( $value, $names ) ? $value : array_search( $value, $names ); // phpcs:ignore WordPress.PHP.StrictInArray.MissingTrueStrict -- loose, as the mutator matched.
            }
        }

        foreach ( [ 'start_at', 'due_date' ] as $column ) {
            if ( array_key_exists( $column, $data ) ) {
                $date            = is_scalar( $data[ $column ] ) ? wedevs_pm_make_carbon_date( $data[ $column ] ) : null;
                $data[ $column ] = $date ? $date->format( 'Y-m-d H:i:s' ) : null;
            }
        }

        return $data;
    }

    /**
     * Id of the first task list the task is in, as the task_list accessor read it.
     *
     * @param int $task_id Task id.
     *
     * @return int|null
     */
    public function list_id( $task_id ) {
        global $wpdb;

        $boards     = esc_sql( wedevs_pm_tb_prefix() . 'pm_boards' );
        $boardables = esc_sql( wedevs_pm_tb_prefix() . 'pm_boardables' );
        $id         = $wpdb->get_var( $wpdb->prepare( "SELECT b.id FROM {$boards} b INNER JOIN {$boardables} l ON b.id = l.board_id WHERE l.boardable_id = %d AND l.board_type = 'task_list' AND l.boardable_type = 'task' AND b.type = 'task_list' LIMIT 1", $task_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- tables escaped.

        return null === $id ? null : (int) $id;
    }

    /**
     * list_id() of many tasks in one query.
     *
     * @param int[] $task_ids Task ids.
     *
     * @return int[] Task id => list id; tasks in no list are left out.
     */
    public function list_ids( array $task_ids ) {
        global $wpdb;

        $task_ids = array_values( array_unique( array_filter( array_map( 'absint', $task_ids ) ) ) );

        if ( ! $task_ids ) {
            return [];
        }

        $boards     = esc_sql( wedevs_pm_tb_prefix() . 'pm_boards' );
        $boardables = esc_sql( wedevs_pm_tb_prefix() . 'pm_boardables' );
        $rows       = $wpdb->get_results( "SELECT l.boardable_id AS task_id, b.id FROM {$boards} b INNER JOIN {$boardables} l ON b.id = l.board_id WHERE l.boardable_id IN (" . implode( ',', $task_ids ) . ") AND l.board_type = 'task_list' AND l.boardable_type = 'task' AND b.type = 'task_list' ORDER BY l.id" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- tables escaped, absint ids.
        $ids        = [];

        foreach ( (array) $rows as $row ) {
            if ( ! isset( $ids[ (int) $row->task_id ] ) ) {
                $ids[ (int) $row->task_id ] = (int) $row->id;
            }
        }

        return $ids;
    }

    /**
     * Tasks linked to a board, each with the link's order, as the board's
     * relation read them.
     *
     * @param int    $board_id   Board id.
     * @param string $board_type task_list, milestone or kanboard.
     * @param array  $args       status (int), extra (prepared " AND ..." on t.),
     *                           orderby (SQL from code), per_page (0 for all), page.
     *
     * @return array { items: Task[], orders: int[] (task id => order), total: int }
     */
    public function on_board( $board_id, $board_type, array $args = [] ) {
        global $wpdb;

        $tasks      = esc_sql( Task::table() );
        $boardables = esc_sql( wedevs_pm_tb_prefix() . 'pm_boardables' );
        $from       = $wpdb->prepare( " FROM {$tasks} t INNER JOIN {$boardables} l ON t.id = l.boardable_id WHERE l.board_id = %d AND l.boardable_type = 'task' AND l.board_type = %s", $board_id, $board_type ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- tables escaped.

        if ( isset( $args['status'] ) ) {
            $from .= $wpdb->prepare( ' AND t.status = %d', $args['status'] );
        }

        $from    .= isset( $args['extra'] ) ? $args['extra'] : '';
        $per_page = isset( $args['per_page'] ) ? (int) $args['per_page'] : 0;
        $total    = $per_page > 0 ? (int) $wpdb->get_var( 'SELECT COUNT(*)' . $from ) : 0; // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared above.
        $order    = empty( $args['orderby'] ) ? '' : ' ORDER BY ' . $args['orderby'];
        $limit    = $per_page > 0 ? $wpdb->prepare( ' LIMIT %d OFFSET %d', $per_page, ( max( 1, (int) ( $args['page'] ?? 1 ) ) - 1 ) * $per_page ) : '';
        $rows     = ( $per_page > 0 && ! $total ) ? [] : $wpdb->get_results( 'SELECT t.*, l.order AS pivot_order' . $from . $order . $limit, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared above, order from code.
        $items    = [];
        $orders   = [];

        foreach ( (array) $rows as $row ) {
            $orders[ (int) $row['id'] ] = (int) $row['pivot_order'];
            unset( $row['pivot_order'] );
            $items[] = new Task( $row );
        }

        return [ 'items' => $items, 'orders' => $orders, 'total' => $per_page > 0 ? $total : count( $items ) ];
    }

    /**
     * Task counts of a list, as its tasks relation counted them.
     *
     * @param int    $list_id List id.
     * @param string $extra   Prepared condition on t. (" AND ..."), or ''.
     *
     * @return array { total, complete, incomplete }
     */
    public function list_counts( $list_id, $extra = '' ) {
        global $wpdb;

        $tasks      = esc_sql( Task::table() );
        $boardables = esc_sql( wedevs_pm_tb_prefix() . 'pm_boardables' );
        $row        = $wpdb->get_row( $wpdb->prepare( "SELECT COUNT(*) AS total, SUM( CASE WHEN t.status = 1 THEN 1 ELSE 0 END ) AS complete, SUM( CASE WHEN t.status = 0 THEN 1 ELSE 0 END ) AS incomplete FROM {$tasks} t INNER JOIN {$boardables} l ON t.id = l.boardable_id WHERE l.board_id = %d AND l.boardable_type = 'task' AND l.board_type = 'task_list'", $list_id ) . $extra ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- tables escaped, extra prepared by the caller.

        return [
            'total'      => (int) ( $row->total ?? 0 ),
            'complete'   => (int) ( $row->complete ?? 0 ),
            'incomplete' => (int) ( $row->incomplete ?? 0 ),
        ];
    }

    /**
     * list_counts() of many lists in one grouped query.
     *
     * @param int[]  $list_ids List ids.
     * @param string $extra    Prepared condition on t. (" AND ..."), or ''.
     *
     * @return array List id => { total, complete, incomplete }; lists without tasks are left out.
     */
    public function list_counts_of( array $list_ids, $extra = '' ) {
        global $wpdb;

        $list_ids = array_values( array_unique( array_filter( array_map( 'absint', $list_ids ) ) ) );

        if ( ! $list_ids ) {
            return [];
        }

        $tasks      = esc_sql( Task::table() );
        $boardables = esc_sql( wedevs_pm_tb_prefix() . 'pm_boardables' );
        $counts     = [];
        $rows       = $wpdb->get_results( "SELECT l.board_id, COUNT(*) AS total, SUM( CASE WHEN t.status = 1 THEN 1 ELSE 0 END ) AS complete, SUM( CASE WHEN t.status = 0 THEN 1 ELSE 0 END ) AS incomplete FROM {$tasks} t INNER JOIN {$boardables} l ON t.id = l.boardable_id WHERE l.board_id IN (" . implode( ',', $list_ids ) . ") AND l.boardable_type = 'task' AND l.board_type = 'task_list'" . $extra . ' GROUP BY l.board_id' ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- tables escaped, absint ids, extra prepared by the caller.

        foreach ( (array) $rows as $row ) {
            $counts[ (int) $row->board_id ] = [
                'total'      => (int) $row->total,
                'complete'   => (int) $row->complete,
                'incomplete' => (int) $row->incomplete,
            ];
        }

        return $counts;
    }

    /**
     * Tasks with their comment count (total_comment), in the order the list
     * screens read them: by link order, highest first.
     *
     * @param int[] $task_ids Task ids.
     *
     * @return Task[]
     */
    public function with_comment_count( array $task_ids ) {
        global $wpdb;

        $task_ids   = array_values( array_filter( array_map( 'absint', $task_ids ) ) );
        $task_ids   = $task_ids ? $task_ids : [ 0 ];
        $tasks      = esc_sql( Task::table() );
        $boardables = esc_sql( wedevs_pm_tb_prefix() . 'pm_boardables' );
        $comments   = esc_sql( wedevs_pm_tb_prefix() . 'pm_comments' );
        $assignees  = esc_sql( wedevs_pm_tb_prefix() . 'pm_assignees' );

        // The joins and grouping are the old query's, so tasks on several boards sort the same.
        $rows = $wpdb->get_results( "SELECT {$tasks}.*, count(DISTINCT {$comments}.id) as total_comment FROM {$tasks} LEFT JOIN {$boardables} ON {$tasks}.id = {$boardables}.boardable_id LEFT JOIN {$comments} ON {$tasks}.id = {$comments}.commentable_id AND {$comments}.commentable_type = 'task' LEFT JOIN {$assignees} ON {$tasks}.id = {$assignees}.task_id WHERE {$tasks}.id IN (" . implode( ',', $task_ids ) . ") GROUP BY {$tasks}.id ORDER BY {$boardables}.`order` DESC", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- tables escaped, absint ids.

        return array_map( function ( $row ) {
            return new Task( $row );
        }, (array) $rows );
    }

    /**
     * Assignee rows of a task joined to their users, as the task's user
     * relation read them (a missing user drops out).
     *
     * @param int $task_id Task id.
     *
     * @return object[] Rows with ID, completed_at, assigned_at, started_at, status.
     */
    public function assigned_users( $task_id ) {
        global $wpdb;

        $assignees = esc_sql( wedevs_pm_tb_prefix() . 'pm_assignees' );

        return (array) $wpdb->get_results( $wpdb->prepare( "SELECT u.ID, a.completed_at, a.assigned_at, a.started_at, a.status FROM {$wpdb->users} u INNER JOIN {$assignees} a ON u.ID = a.assigned_to WHERE a.task_id = %d", $task_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- tables escaped.
    }

    /**
     * assigned_users() of many tasks in one query.
     *
     * @param int[] $task_ids Task ids.
     *
     * @return array Task id => rows; tasks without assignees are left out.
     */
    public function assigned_users_of( array $task_ids ) {
        global $wpdb;

        $task_ids = array_values( array_unique( array_filter( array_map( 'absint', $task_ids ) ) ) );

        if ( ! $task_ids ) {
            return [];
        }

        $assignees = esc_sql( wedevs_pm_tb_prefix() . 'pm_assignees' );
        $users     = [];
        // By assignment row, the order the single-task query reads them in (task_id index).
        $rows      = $wpdb->get_results( "SELECT a.task_id, u.ID, a.completed_at, a.assigned_at, a.started_at, a.status FROM {$wpdb->users} u INNER JOIN {$assignees} a ON u.ID = a.assigned_to WHERE a.task_id IN (" . implode( ',', $task_ids ) . ') ORDER BY a.id' ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- tables escaped, absint ids.

        foreach ( (array) $rows as $row ) {
            $task_id = (int) $row->task_id;

            unset( $row->task_id );
            $users[ $task_id ][] = $row;
        }

        return $users;
    }

    /**
     * Type rows of many tasks, as Task_Controller::task_type() reads one.
     *
     * @param int[] $task_ids Task ids.
     *
     * @return object[] Task id => row; tasks without a type are left out.
     */
    public function types_of( array $task_ids ) {
        global $wpdb;

        $task_ids = array_values( array_unique( array_filter( array_map( 'absint', $task_ids ) ) ) );

        if ( ! $task_ids ) {
            return [];
        }

        $tb_task_types     = esc_sql( wedevs_pm_tb_prefix() . 'pm_task_types' );
        $tb_task_type_task = esc_sql( wedevs_pm_tb_prefix() . 'pm_task_type_task' );
        $tb_tasks          = esc_sql( wedevs_pm_tb_prefix() . 'pm_tasks' );
        $types             = [];
        $rows              = $wpdb->get_results(
            "SELECT DISTINCT typ.id as type_id, typ.title, typ.description, tk.id as task_id
            FROM {$tb_task_types} as typ
            LEFT JOIN {$tb_task_type_task} as typt ON typ.id = typt.type_id
            LEFT JOIN {$tb_tasks} as tk ON tk.id = typt.task_id
            WHERE tk.id IN (" . implode( ',', $task_ids ) . ')' // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- tables escaped, absint ids.
        );

        foreach ( (array) $rows as $row ) {
            if ( ! isset( $types[ (int) $row->task_id ] ) ) {
                $types[ (int) $row->task_id ] = $row;
            }
        }

        return $types;
    }

    /**
     * Tasks a user is assigned to, one per assignment row, as the user's
     * tasks relation read them.
     *
     * @param int    $user_id User id.
     * @param string $extra   Prepared conditions on t. (" AND ...").
     *
     * @return Task[]
     */
    public function assigned_to( $user_id, $extra = '' ) {
        global $wpdb;

        $tasks     = esc_sql( Task::table() );
        $assignees = esc_sql( wedevs_pm_tb_prefix() . 'pm_assignees' );
        $rows      = $wpdb->get_results( $wpdb->prepare( "SELECT t.* FROM {$tasks} t INNER JOIN {$assignees} a ON t.id = a.task_id WHERE a.assigned_to = %d", $user_id ) . $extra ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- tables escaped, extra prepared from code.

        return array_map( function ( $row ) {
            return new Task( $row );
        }, (array) $rows );
    }

    /**
     * Condition for assigned_to(): tasks linked to any board.
     *
     * @return string
     */
    public static function on_board_sql() {
        $boards     = esc_sql( wedevs_pm_tb_prefix() . 'pm_boards' );
        $boardables = esc_sql( wedevs_pm_tb_prefix() . 'pm_boardables' );

        return " AND EXISTS ( SELECT 1 FROM {$boards} b INNER JOIN {$boardables} l ON b.id = l.board_id WHERE t.id = l.boardable_id AND l.boardable_type = 'task' )";
    }

    /**
     * Condition for assigned_to(): tasks of these projects (none for an empty list).
     *
     * @param array $project_ids Project ids.
     *
     * @return string
     */
    public static function in_projects_sql( array $project_ids ) {
        $project_ids = array_map( 'absint', $project_ids );

        return $project_ids ? ' AND t.project_id IN (' . implode( ',', $project_ids ) . ')' : ' AND 0 = 1';
    }

    /**
     * Condition for assigned_to(): tasks without a privacy flag of their own
     * or of a list they are in.
     *
     * @return string
     */
    public static function not_private_sql() {
        $boards     = esc_sql( wedevs_pm_tb_prefix() . 'pm_boards' );
        $boardables = esc_sql( wedevs_pm_tb_prefix() . 'pm_boardables' );
        $meta       = esc_sql( wedevs_pm_tb_prefix() . 'pm_meta' );

        return " AND NOT EXISTS ( SELECT 1 FROM {$meta} m WHERE t.id = m.entity_id AND m.entity_type = 'task' AND m.meta_key = 'privacy' AND m.meta_value != '0' )"
            . " AND NOT EXISTS ( SELECT 1 FROM {$boards} b INNER JOIN {$boardables} l ON b.id = l.board_id WHERE t.id = l.boardable_id AND l.board_type = 'task_list' AND l.boardable_type = 'task' AND b.type = 'task_list' AND EXISTS ( SELECT 1 FROM {$meta} lm WHERE b.id = lm.entity_id AND lm.entity_type = 'task_list' AND lm.meta_key = 'privacy' AND lm.meta_value != '0' ) )";
    }

    /**
     * Condition for assigned_to(): private tasks (and tasks of private lists)
     * the current user may not see stay out, unless they made the task or are
     * assigned to it, as the task queries hide them.
     *
     * @param string $alias Tasks table name or alias in the query, from code.
     *
     * @return string
     */
    public static function visible_sql( $alias = 't' ) {
        global $wpdb;

        $assignees = esc_sql( wedevs_pm_tb_prefix() . 'pm_assignees' );
        $user_id   = get_current_user_id();

        return Privacy::where_visible( 'task', "{$alias}.id", $wpdb->prepare( "{$alias}.created_by = %d OR {$alias}.id IN ( SELECT task_id FROM {$assignees} WHERE assigned_to = %d )", $user_id, $user_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table escaped, alias from code.
    }
}
