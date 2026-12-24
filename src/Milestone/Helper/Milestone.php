<?php
namespace WeDevs\PM\Milestone\Helper;

use WeDevs\PM\Common\Privacy;
use WeDevs\PM\Task_List\Helper\Task_List;
use WeDevs\PM\Discussion_Board\Helper\Discussion_Board;

use WP_REST_Request;
// data: {
// 	with: '',
// 	per_page: '10',
// 	select: 'id, title',
// 	id: [1,2],
// 	title: 'Rocket', 'test'
// 	page: 1,
//  orderby: [title=>'asc', 'id'=>desc]
//  milestone_meta: 'total_task_milestones,total_tasks,total_complete_tasks,total_incomplete_tasks,total_discussion_boards,total_milestones,total_comments,total_files,total_activities'
// },

class Milestone {
	private static $_instance;
	private $query_params;
	private $select;
	private $join;
	private $where;
	private $limit;
	private $orderby;
	private $with;
	private $milestones;
	private $milestone_ids;
	private $found_rows;
	private $tb_milestone;
	private $tb_project;
	private $is_single_query = false;

	public static function getInstance() {
        return new self();
    }

    function __construct() {
    	$this->set_table_name();
    }

    public static function get_task_milestones( WP_REST_Request $request ) {
		$milestones = self::get_results( $request->get_params() );

		wp_send_json( $milestones );
	}

	public static function get_results( $params = [] ) {
		$self = self::getInstance();
		$self->query_params = $params;

		$self->join()
			->where()
			->limit()
			->orderby()
			->get()
			->with()
			->meta();

		$response = $self->format_milestones( $self->milestones );
		
		if ( wedevs_pm_is_single_query( $params ) ) {
			return ['data' => $response['data'][0] ?? null] ;
		}

		return $response;
	}

	/**
	 * Format TaskMilestone data
	 *
	 * @param array $milestones
	 *
	 * @return array
	 */
	public function format_milestones( $milestones ) {
		$response = [
			'data' => [],
			'meta' => []
		];

		// if ( ! is_array( $milestones ) ) {
		// 	$response['data'] = $this->fromat_milestone( $milestones );

		// 	return $response;
		// }

		foreach ( $milestones as $key => $milestone ) {
			$milestones[$key] = $this->fromat_milestone( $milestone );
		}

		$response['data']  = $milestones;
		$response ['meta'] = $this->set_milestones_meta();

		return $response;
	}

	/**
	 * Set meta data
	 */
	private function set_milestones_meta() {
		return [
			'pagination' => [
				'total'   => $this->found_rows,
				'per_page'  => ceil( $this->found_rows/$this->get_per_page() )
			]
		];
	}

	public function fromat_milestone( $milestone ) {
		
		$items =  [
            'id'           => (int) $milestone->id,
            'title'        => html_entity_decode( (string) $milestone->title, ENT_QUOTES, 'UTF-8' ),
            'description'  => $milestone->description,
            'order'        => (int) $milestone->order,
            'achieve_date' => wedevs_pm_format_date( $milestone->achieve_date ),
            'achieved_at'  => wedevs_pm_format_date( $milestone->updated_at ),
            'status'       => $milestone->status,
            'created_at'   => wedevs_pm_format_date( $milestone->created_at ),
            'meta'         => $milestone->meta
        ];

        //$items = apply_filters( 'wedevs_pm_milestone_transform', $items, $milestone );

		// $select_items = empty( $this->query_params['select'] ) ? null : $this->query_params['select'];

		// if ( ! is_array( $select_items ) && !is_null( $select_items ) ) {
		// 	$select_items = str_replace( ' ', '', $select_items );
		// 	$select_items = explode( ',', $select_items );
		// }

		// if ( empty( $select_items ) ) {
		// 	$items = $this->item_with( $items,$milestone );
		// 	$items = $this->item_meta( $items,$milestone );
		// 	return $items;
		// }

		// foreach ( $items as $item_key => $item ) {
		// 	if ( ! in_array( $item_key, $select_items ) ) {
		// 		unset( $items[$item_key] );
		// 	}
		// }

		$items = $this->item_with( $items, $milestone );
		//$items = $this->item_meta( $items, $milestone );

		return apply_filters( 'wedevs_pm_milestone_transform', $items, $milestone );
	}

	private function item_with( $items, $milestone ) {
        $with = empty( $this->query_params['with'] ) ? [] : $this->query_params['with'];

        if ( ! is_array( $with ) ) {
            $with = explode( ',', str_replace(' ', '', $with ) );
        }
        
        $milestone_with_items =  array_intersect_key( (array) $milestone, array_flip( $with ) );

        $items = array_merge( $items, $milestone_with_items );

        return $items;
    }


	private function with() {
		$this->achieve_date()
			->discussion_boards()
			->task_lists();

		$this->milestones = apply_filters( 'wedevs_pm_milestone_with',$this->milestones, $this->milestone_ids, $this->query_params );

		return $this;
	}

	private function discussion_boards() {
		global $wpdb;

		if ( empty( $this->milestone_ids ) ) {
			return $this;
		}

		$with = empty( $this->query_params['with'] ) ? [] : $this->query_params['with'];
		
		if ( ! is_array( $with ) ) {
			$with = explode( ',', str_replace(' ', '', $with ) );
		}

		if ( ! in_array( 'discussion_boards', $with ) || empty( $this->milestone_ids ) ) {
			return $this;
		}

		$tb_milestones    = esc_sql( wedevs_pm_tb_prefix() . 'pm_boardables' );
		$milestone_ids_safe = array_map( 'absint', $this->milestone_ids );
		$milestone_placeholders = implode( ', ', array_fill( 0, count( $milestone_ids_safe ), '%d' ) );
		$query_data       = array_merge( $milestone_ids_safe, array( 'milestone', 'discussion_board' ) );

		$results = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT DISTINCT bor.boardable_id as discussion_board_id,
				bor.board_id as milestone_id
				FROM {$tb_milestones} as bor
				where bor.board_id IN ({$milestone_placeholders})
				AND bor.board_type=%s
				AND bor.boardable_type=%s",
				$query_data
			)
		);
		$discussion_board_ids = wp_list_pluck( $results, 'discussion_board_id' );
		
		$discussion_boards = Discussion_Board::get_results([
			'id' => $discussion_board_ids
		]);
	

        $key_discussion_boards = [];
        $discussion_boards['data'] = $discussion_boards['data'];

        foreach ( $discussion_boards['data'] as $key => $discussion_board ) {
            $key_discussion_boards[$discussion_board['id']] = $discussion_board;
        }

        foreach ( $results as $key => $result ) {
            $discussion_boards[$result->milestone_id][] = $key_discussion_boards[$result->discussion_board_id];
        }

        foreach ( $this->milestones as $key => $milestone ) {
            $milestone->discussion_boards['data'] = empty( $discussion_boards[$milestone->id] ) ? [] : $discussion_boards[$milestone->id];
        }
        
        return $this;
	}

	private function task_lists() {
		global $wpdb;

		if ( empty( $this->milestone_ids ) ) {
			return $this;
		}

		$with = empty( $this->query_params['with'] ) ? [] : $this->query_params['with'];
		
		if ( ! is_array( $with ) ) {
			$with = explode( ',', str_replace(' ', '', $with ) );
		}

		if ( ! in_array( 'task_lists', $with ) || empty( $this->milestone_ids ) ) {
			return $this;
		}

		$tb_milestones    = esc_sql( wedevs_pm_tb_prefix() . 'pm_boardables' );
		$milestone_ids_safe = array_map( 'absint', $this->milestone_ids );
		$milestone_placeholders = implode( ', ', array_fill( 0, count( $milestone_ids_safe ), '%d' ) );
		$query_data       = array_merge( $milestone_ids_safe, array( 'milestone', 'task_list' ) );

		$results = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT DISTINCT bor.boardable_id as list_id,
				bor.board_id as milestone_id
				FROM {$tb_milestones} as bor
				where bor.board_id IN ({$milestone_placeholders})
				AND bor.board_type=%s
				AND bor.boardable_type=%s",
				$query_data
			)
		);
		$list_ids = wp_list_pluck( $results, 'list_id' );
		
		$lists = Task_List::get_results([
			'id' => $list_ids
		]);
	

        $key_lists = [];

        foreach ( $lists['data'] as $key => $list ) {
            $key_lists[$list['id']] = $list;
        }

        foreach ( $results as $key => $result ) {
            $lists[$result->milestone_id][] = $key_lists[$result->list_id];
        }

        foreach ( $this->milestones as $key => $milestone ) {
            $milestone->task_lists['data'] = empty( $lists[$milestone->id] ) ? [] : $lists[$milestone->id];
        }
        
        return $this;
	}

	private function achieve_date() {
		global $wpdb;

		// Every other include guards this; without it an empty result set
		// reached array_map() with null and emitted `entity_id IN ()`.
		if ( empty( $this->milestone_ids ) ) {
			return $this;
		}

		$tb_meta          = esc_sql( wedevs_pm_tb_prefix() . 'pm_meta' );
		$milestone_ids_safe = array_map( 'absint', $this->milestone_ids );
		$milestone_placeholders = implode( ', ', array_fill( 0, count( $milestone_ids_safe ), '%d' ) );
		$query_data       = array_merge( $milestone_ids_safe, array( 'achieve_date' ) );

		$results = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT DISTINCT mt.meta_value as achieve_date, mt.entity_id as milestone_id
				FROM {$tb_meta} as mt
				where mt.entity_id IN ({$milestone_placeholders})
				AND mt.meta_key=%s",
				$query_data
			)
		);
		$metas   = [];

		foreach ( $results as $key => $result ) {
			$milestone_id = $result->milestone_id;
			unset( $result->milestone_id );
			$metas[$milestone_id] = $result;
		}
		
		foreach ( $this->milestones as $key => $milestone ) {
			$milestone->achieve_date = empty( $metas[$milestone->id] ) ? '' : $metas[$milestone->id]->achieve_date; 
		}

		return $this;
	}

	private function meta() {
		$this->get_pm_meta_table_value()
			->total_task_list()
			->total_discussion_board();
		

		return $this;
	}

	private function total_task_list() {
		global $wpdb;
		
		if ( empty( $this->milestone_ids ) ) {
			return $this;
		}

		$metas            = [];
		$tb_milestones    = esc_sql( wedevs_pm_tb_prefix() . 'pm_boardables' );
		$milestone_ids_safe = array_map( 'absint', $this->milestone_ids );
		$milestone_placeholders = implode( ', ', array_fill( 0, count( $milestone_ids_safe ), '%d' ) );
		$query_data       = array_merge( $milestone_ids_safe, array( 'milestone', 'task_list' ) );

		$results = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT DISTINCT count(bor.boardable_id) as total_task_list,
				bor.board_id as milestone_id
				FROM {$tb_milestones} as bor
				where bor.board_id IN ({$milestone_placeholders})
				AND bor.board_type=%s
				AND bor.boardable_type=%s
				group by bor.boardable_id",
				$query_data
			)
		);
		
		foreach ( $results as $key => $result ) {
			$milestone_id = $result->milestone_id;
			unset($result->milestone_id);
			$metas[$milestone_id] = $result->total_task_list;
		}

		foreach ( $this->milestones as $key => $milestone ) {
			$milestone->meta['total_task_list'] = empty( $metas[$milestone->id] ) ? 0 : (int) $metas[$milestone->id];
		}
		
		return $this;
	}

	private function total_discussion_board() {

		global $wpdb;
		
		if ( empty( $this->milestone_ids ) ) {
			return $this;
		}

		$metas            = [];
		$tb_milestones    = esc_sql( wedevs_pm_tb_prefix() . 'pm_boardables' );
		$milestone_ids_safe = array_map( 'absint', $this->milestone_ids );
		$milestone_placeholders = implode( ', ', array_fill( 0, count( $milestone_ids_safe ), '%d' ) );
		$query_data       = array_merge( $milestone_ids_safe, array( 'milestone', 'discussion_board' ) );

		$results = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT DISTINCT count(bor.boardable_id) as total_discussion_board,
				bor.board_id as milestone_id
				FROM {$tb_milestones} as bor
				where bor.board_id IN ({$milestone_placeholders})
				AND bor.board_type=%s
				AND bor.boardable_type=%s
				group by bor.boardable_id",
				$query_data
			)
		);
		
		foreach ( $results as $key => $result ) {
			$milestone_id = $result->milestone_id;
			unset($result->milestone_id);
			$metas[$milestone_id] = $result->total_discussion_board;
		}

		foreach ( $this->milestones as $key => $milestone ) {
			$milestone->meta['total_discussion_board'] = empty( $metas[$milestone->id] ) ? 0 : (int) $metas[$milestone->id];
		}
		
		return $this;
	}

	private function get_pm_meta_table_value() {
		if ( empty( $this->milestone_ids ) ) {
			return $this;
		}
        
		global $wpdb;

		$metas            = [];
		$tb_projects      = esc_sql( wedevs_pm_tb_prefix() . 'pm_projects' );
		$tb_meta          = esc_sql( wedevs_pm_tb_prefix() . 'pm_meta' );
		$milestone_ids_safe = array_map( 'absint', $this->milestone_ids );
		$milestone_placeholders = implode( ', ', array_fill( 0, count( $milestone_ids_safe ), '%d' ) );
		$query_data       = array_merge( $milestone_ids_safe, array( 'milestone' ) );

		$results = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT DISTINCT {$tb_meta}.meta_key, {$tb_meta}.meta_value, {$tb_meta}.entity_id
				FROM {$tb_meta}
				WHERE {$tb_meta}.entity_id IN ({$milestone_placeholders})
				AND {$tb_meta}.entity_type = %s",
				$query_data
			)
		);

        foreach ( $results as $key => $result ) {
            $milestone_id = $result->entity_id;
            unset( $result->entity_id );
            $metas[$milestone_id][] = $result;
        }
        
        foreach ( $this->milestones as $key => $milestone ) {
            $filter_metas = empty( $metas[$milestone->id] ) ? [] : $metas[$milestone->id];

            foreach ( $filter_metas as $key => $filter_meta ) {
                $milestone->meta[$filter_meta->meta_key] = $filter_meta->meta_value;
            }
        }
        
        return $this;
    }

	private function join() {
		return $this;
	}

	private function where() {

		$this->where_id()
			->where_project_id()
			->where_title();

		$this->where .= Privacy::where_visible( 'milestone', "{$this->tb_milestone}.id" );

		return $this;
	}

	/**
	 * Filter milestone by ID
	 *
	 * @return self object
	 */
	private function where_id() {
		$id = isset( $this->query_params['id'] ) ? $this->query_params['id'] : false; 

		if ( empty( $id ) ) {
			return $this;
		}

		global $wpdb;
		$format     = wedevs_pm_get_prepare_format( $id );
		$format_ids = wedevs_pm_get_prepare_data( $id );

		// A filter that resolves to no ids produced `id IN ()`, which is a
		// SQL syntax error rather than an empty result.
		if ( empty( $format_ids ) ) {
			$this->where .= ' AND 1=0';

			return $this;
		}

		$this->where .= $wpdb->prepare( " AND {$this->tb_milestone}.id IN ($format)", $format_ids );

		if ( count( $format_ids ) == 1 ) {
			$this->is_single_query = true;
		}
		
		return $this;
	}

	/**
	 * Filter task by title
	 *
	 * @return self object
	 */
	private function where_title() {
		global $wpdb;
		$title = isset( $this->query_params['title'] ) ? $this->query_params['title'] : false;

		if ( empty( $title ) ) {
			return $this;
		}

		// $this->where .= " AND {$this->tb_milestone}.title LIKE '%$title%'";
		$this->where .= $wpdb->prepare( " AND {$this->tb_milestone}.title LIKE %s", '%' . $wpdb->esc_like( $title ) . '%' );

		return $this;
	}

	private function where_project_id() {
		global $wpdb;
		$id = isset( $this->query_params['project_id'] ) ? $this->query_params['project_id'] : false;

		if ( empty( $id ) ) {
			return $this;
		}

		if ( is_array( $id ) ) {
			//$query_id = implode( ',', $id );
			//$this->where .= " AND {$this->tb_milestone}.project_id IN ($query_id)";
			$query_format = wedevs_pm_get_prepare_format( $id );
			$this->where .= $wpdb->prepare( " AND {$this->tb_milestone}.project_id IN ($query_format)", $id );
		}

		if ( !is_array( $id ) ) {
		//	$this->where .= " AND {$this->tb_milestone}.project_id = $id";
			$this->where .= $wpdb->prepare( " AND {$this->tb_milestone}.project_id IN (%d)", $id );
		}

		return $this;
	}

	private function limit() {
		global $wpdb;
		$per_page = isset( $this->query_params['per_page'] ) ? $this->query_params['per_page'] : false;

		if ( $per_page === false || $per_page == '-1' ) {
			return $this;
		}

		// $this->limit = " LIMIT {$this->get_offset()},{$this->get_per_page()}";
		$this->limit = $wpdb->prepare( " LIMIT %d,%d", $this->get_offset(), $this->get_per_page() );

		return $this;
	}

	private function orderby() {
        global $wpdb;

		$tb_pj    = $wpdb->prefix . 'pm_boards';
		$odr_prms = isset( $this->query_params['orderby'] ) ? $this->query_params['orderby'] : false;

        if ( $odr_prms === false && !is_array( $odr_prms ) ) {
            return $this;
        }

		// Whitelist of allowed columns for ordering
		$allowed_columns = array(
			'id',
			'title',
			'description',
			'type',
			'project_id',
			'order',
			'created_at',
			'updated_at',
			'achieve_date'
		);

		$orders = [];

        $odr_prms = str_replace( ' ', '', $odr_prms );
        $odr_prms = explode( ',', $odr_prms );

        foreach ( $odr_prms as $key => $orderStr ) {
			$orderStr         = str_replace( ' ', '', $orderStr );
			$orderStr         = explode( ':', $orderStr );
			$orderby          = $orderStr[0];
			$order            = empty($orderStr[1]) ? 'asc' : strtolower($orderStr[1]);

			// Validate column name against whitelist
			if (! in_array($orderby, $allowed_columns, true)) {
				continue;
			}

			// Validate order direction
			if (! in_array($order, array('asc', 'desc'), true)) {
				$order = 'asc';
			}

			$orders[$orderby] = $order;
        }

        $order = [];

        foreach ( $orders as $key => $value ) {
			$order[] =  $tb_pj . '.' . esc_sql($key) . ' ' . esc_sql($value);
        }

        // No allowed column given: keep the default order, not an empty ORDER BY.
        if ( ! $order ) {
            return $this;
        }

        $this->orderby = "ORDER BY " . implode( ', ', $order);

        return $this;
    }

	private function get_offset() {
		$page = isset( $this->query_params['page'] ) ? $this->query_params['page'] : false;

		$page   = empty( $page ) ? 1 : absint( $page );
		$limit  = $this->get_per_page();
		$offset = ( $page - 1 ) * $limit;

		return $offset;
	}

	private function get_per_page() {

		$per_page = isset( $this->query_params['per_page'] ) ? $this->query_params['per_page'] : false;

		if ( ! empty( $per_page ) && intval( $per_page ) ) {
			return intval( $per_page );
		}

		return 10;
	}

	private function get() {
		global $wpdb;
		$id = isset( $this->query_params['id'] ) ? $this->query_params['id'] : false;

		// Ensure these are strings to avoid null/undefined issues
		$join = is_string($this->join) ? $this->join : '';
		$where = is_string($this->where) ? $this->where : '';
		$orderby = is_string($this->orderby) ? $this->orderby : '';
		$limit = is_string($this->limit) ? $this->limit : '';

		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- $join is built safely via join() method using wpdb::prepare() and apply_filters()
		$results = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT SQL_CALC_FOUND_ROWS DISTINCT %i.*
				FROM %i
				{$join}
				WHERE %d=%d {$where} AND %i.type=%s
				{$orderby} {$limit}",
				$this->tb_milestone,
				$this->tb_milestone,
				1,
				1,
				$this->tb_milestone,
				'milestone'
			)
		);

		$this->found_rows = $wpdb->get_var( "SELECT FOUND_ROWS()" );
		$this->milestones = $results;

		if ( ! empty( $results ) && is_array( $results ) ) {
			$this->milestone_ids = wp_list_pluck( $results, 'id' );
		}

		if ( ! empty( $results ) && !is_array( $results ) ) {
			$this->milestone_ids = [$results->id];
		}

		return $this;
	}

	private function set_table_name() {
		$this->tb_project   = esc_sql( wedevs_pm_tb_prefix() . 'pm_projects' );
		$this->tb_milestone = esc_sql( wedevs_pm_tb_prefix() . 'pm_boards' );
	}
}
