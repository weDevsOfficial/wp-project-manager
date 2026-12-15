<?php

namespace WeDevs\PM\Task_List\DataStore;

use WeDevs\PM\Task_List\Models\Task_List;
use WeDevs\PM\Core\Abstracts\Base_Model;
use WeDevs\PM\Core\Abstracts\Base_Store;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Task list persistence: pm_boards rows of type task_list.
 */
class Task_List_Store extends Base_Store {

    /**
     * @var string
     */
    protected $model = Task_List::class;

    /**
     * @var array
     */
    protected $scope = [ 'type' => 'task_list' ];

    /**
     * @param array $data   Column values; a status name is stored as its value.
     * @param bool  $events See Base_Store::create_item().
     *
     * @return Task_List|null
     */
    public function create_item( array $data, $events = true ) {
        return parent::create_item( self::normalize( $data ), $events );
    }

    /**
     * @param Base_Model $item Stored list.
     * @param array      $data New column values; a status name is stored as its value.
     *
     * @return Task_List
     */
    public function update_item( Base_Model $item, array $data ) {
        return parent::update_item( $item, self::normalize( $data ) );
    }

    /**
     * Status as the ORM's mutator stored it: a name becomes its value, a value stays.
     *
     * @param array $data Column values.
     *
     * @return array
     */
    public static function normalize( array $data ) {
        if ( isset( $data['status'] ) ) {
            $value          = is_scalar( $data['status'] ) ? strtolower( (string) $data['status'] ) : '';
            $data['status'] = array_key_exists( $value, Task_List::$status ) ? $value : array_search( $value, Task_List::$status ); // phpcs:ignore WordPress.PHP.StrictInArray.MissingTrueStrict -- loose, as the mutator matched.
        }

        return $data;
    }

    /**
     * Highest list order in a project, leaving out the pinned orders.
     *
     * @param int $project_id Project id.
     *
     * @return int|null
     */
    public function latest_order( $project_id ) {
        global $wpdb;

        $table = esc_sql( Task_List::table() );
        $order = $wpdb->get_var( $wpdb->prepare( "SELECT MAX(`order`) FROM {$table} WHERE type = 'task_list' AND project_id = %d AND `order` NOT IN ( '99999999', '999999' )", $project_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table escaped.

        return null === $order ? null : (int) $order;
    }

    /**
     * Lists of a project for the lists screen, joined as the old query was
     * so lists with the same order keep their place.
     *
     * @param int    $project_id Project id.
     * @param string $extra      Prepared condition on b. (" AND ..."), or ''.
     * @param int    $per_page   Page size, 0 or less for all.
     * @param int    $page       1-based page.
     *
     * @return array { items: Task_List[], total: int }
     */
    public function project_page( $project_id, $extra, $per_page, $page ) {
        global $wpdb;

        $boards     = esc_sql( Task_List::table() );
        $boardables = esc_sql( wedevs_pm_tb_prefix() . 'pm_boardables' );
        $meta       = esc_sql( wedevs_pm_tb_prefix() . 'pm_meta' );
        $from       = $wpdb->prepare( " FROM {$boards} b LEFT JOIN {$boardables} ba ON b.id = ba.board_id LEFT JOIN {$meta} m ON b.id = m.entity_id AND ( m.entity_type = 'task_list' OR m.entity_type IS NULL ) WHERE b.type = 'task_list' AND b.project_id = %d", $project_id ) . $extra . ' GROUP BY b.id'; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- tables escaped, extra prepared by the caller.
        $total      = (int) $wpdb->get_var( "SELECT COUNT(*) FROM ( SELECT b.id{$from} ) AS lists" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- prepared above.

        if ( ! $total ) {
            return [ 'items' => [], 'total' => 0 ];
        }

        $limit = $per_page > 0 ? $wpdb->prepare( ' LIMIT %d OFFSET %d', $per_page, ( max( 1, (int) $page ) - 1 ) * $per_page ) : '';
        $rows  = $wpdb->get_results( "SELECT b.*{$from} ORDER BY b.`order` DESC{$limit}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- prepared above.

        return [
            'items' => array_map( function ( $row ) {
                return new Task_List( $row );
            }, (array) $rows ),
            'total' => $total,
        ];
    }

    /**
     * User ids linked to a list, joined to the users table as its assignees
     * relation read them.
     *
     * @param int $list_id List id.
     *
     * @return int[]
     */
    public function user_ids( $list_id ) {
        global $wpdb;

        $boardables = esc_sql( wedevs_pm_tb_prefix() . 'pm_boardables' );

        return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT u.ID FROM {$wpdb->users} u INNER JOIN {$boardables} l ON u.ID = l.boardable_id WHERE l.board_id = %d AND l.board_type = 'task_list' AND l.boardable_type = 'user'", $list_id ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- tables escaped.
    }

    /**
     * user_ids() of many lists in one query.
     *
     * @param int[] $list_ids List ids.
     *
     * @return array List id => user ids; lists without users are left out.
     */
    public function user_ids_of( array $list_ids ) {
        global $wpdb;

        $list_ids = array_values( array_unique( array_filter( array_map( 'absint', $list_ids ) ) ) );

        if ( ! $list_ids ) {
            return [];
        }

        $boardables = esc_sql( wedevs_pm_tb_prefix() . 'pm_boardables' );
        $users      = [];
        $rows       = $wpdb->get_results( "SELECT l.board_id, u.ID FROM {$wpdb->users} u INNER JOIN {$boardables} l ON u.ID = l.boardable_id WHERE l.board_id IN (" . implode( ',', $list_ids ) . ") AND l.board_type = 'task_list' AND l.boardable_type = 'user' ORDER BY l.id" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- tables escaped, absint ids.

        foreach ( (array) $rows as $row ) {
            $users[ (int) $row->board_id ][] = (int) $row->ID;
        }

        return $users;
    }

    /**
     * Lists by id, for read() of many.
     *
     * @param int[] $list_ids List ids.
     *
     * @return Task_List[] Id => list; missing ids are left out.
     */
    public function read_many( array $list_ids ) {
        $list_ids = array_values( array_unique( array_filter( array_map( 'absint', $list_ids ) ) ) );
        $lists    = [];

        foreach ( $list_ids ? $this->query( [ 'where' => [ 'id' => $list_ids ] ] ) : [] as $list ) {
            $lists[ $list->get_id() ] = $list;
        }

        return $lists;
    }
}
