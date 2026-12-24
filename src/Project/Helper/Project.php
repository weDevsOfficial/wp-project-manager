<?php
namespace WeDevs\PM\Project\Helper;

use WP_REST_Request;
use WeDevs\PM\Task_List\Helper\Task_List;
use WeDevs\PM\User\Helper\Avatar;
use WeDevs\PM\User\Helper\User_Response;
use WeDevs\PM\Common\Prefetch;
use WeDevs\PM\Common\Privacy;
use WeDevs\PM\Common\DataStore\Meta_Store;

class Project {

	private static $_instance;
	private $tb_project;
	private $tb_list;
	private $tb_task;
	private $tb_projectuser;
	private $tb_project_user;
	private $tb_task_user;
	private $tb_categories;
	private $tb_category_project;
	private $query_params;
	private $join;
	private $where;
	private $limit;
	private $orderby;
	private $with = ['role_capabilities', 'meta'];
	private $projects;
	private $project_ids;
	private $is_single_query = false;
	private $found_rows;
	


	/**
	 * Class instance
	 *
	 * @return self
	 */
	public static function getInstance() {
        return new self();
    }

    /**
     * Class constructor
     */
    public function __construct() {
    	$this->set_table_name();
    }

    /**
     * AJAX Get projects
     *
     * @param  WP_REST_Request $request
     *
     * @return void
     */
	public static function get_projects( WP_REST_Request $request ) {
		$self     = self::getInstance();
		$projects = self::get_results( $request->get_params() );

		wp_send_json( $projects );
	}

	/**
	 * Get projects
	 *
	 * @param  array $params
	 *
	 * @return array
	 */
	public static function get_results( $params ) {

		$self = self::getInstance();
		$self->query_params = $params;

		$self->join()
			->where()
			->limit()
			->orderby()
			->get()
			->with()
			->meta();

		$response = $self->format_projects( $self->projects );
		
		if( wedevs_pm_is_single_query( $params ) ) {
			$project = empty( $response['data'][0] ) ? [] : $response['data'][0];
			return ['data' => $project];
		}

		return $response;
	}

	/**
	 * Format projects data
	 *
	 * @param array $projects
	 *
	 * @return array
	 */
	public function format_projects( $projects ) {
		$response = [
			'data' => [],
			'meta' => []
		];

		// The inbox list of every project is read in one query.
		$projects = Prefetch::run( function () use ( $projects ) {
			Prefetch::want( 'project.inbox', wp_list_pluck( (array) $projects, 'id' ) );

			foreach ( $projects as $key => $project ) {
				$projects[$key] = $this->fromat_project( $project );
			}

			return $projects;
		} );

		$response['data']  = $projects;
		$response ['meta'] = $this->set_projects_meta();

		return $response;




		// if ( ! is_array( $projects ) ) {
		// 	$response['data'] = $this->fromat_project( $projects );

		// 	return $response;
		// }

		// foreach ( $projects as $key => $project ) {
		// 	$projects[$key] = $this->fromat_project( $project );
		// }


		// $response['data']  = $projects;
		// $response['meta'] = $this->set_projects_meta();

		// return $response;
	}

	/**
	 * Set meta data
	 */
	private function set_projects_meta() {

		$t_incomplete     = $this->count_project_by_type(0);
		$t_complete       = $this->count_project_by_type(1);
		$t_pending        = $this->count_project_by_type(2);
		$t_archived       = $this->count_project_by_type(3);
		$pagination_total = $this->get_pagination_total( $t_incomplete, $t_complete, $t_pending, $t_archived );

		return [
			'total_projects'   => $this->found_rows,
			'total_page'       => ceil( $this->found_rows/$this->get_per_page() ),
			'total_incomplete' => $t_incomplete,
			'total_complete'   => $t_complete,
			'total_pending'    => $t_pending,
			'total_archived'   => $t_archived,
			'total_favourite'  => $this->favourite_project_count(),
			'pagination'    => [
				"total"       => $pagination_total,
				"per_page"    => $this->get_per_page(),
				"total_pages" => ceil( $this->found_rows/$this->get_per_page() ),
			]
		];
	}

	private function get_pagination_total( $incomplete, $complete, $pending, $archived ) {
		$status = isset( $this->query_params['status'] ) ? $this->query_params['status'] : false;

		if ( ! $status ) {
			return (int) $incomplete + (int) $complete + (int) $pending + (int) $archived;
		}

		if ( $status == 'incomplete' ) {
			return (int) $incomplete;
		}

		if ( $status == 'complete' ) {
			return (int) $complete;
		}

		if ( $status == 'pending' ) {
			return (int) $pending;
		}

		if ( $status == 'archived' ) {
			return (int) $archived;
		}

		return 0;
	}

	private function count_project_by_type( $type) {
		global $wpdb;
		$tb_projects = esc_sql(wedevs_pm_tb_prefix() . 'pm_projects');

		$incomplete_project_count = $wpdb->get_var( $wpdb->prepare( 
			"SELECT DISTINCT COUNT(id) FROM {$tb_projects} WHERE status = %d", 
			$type 
		) . $this->visible_projects_sql( "{$tb_projects}.id" ) );

		return $incomplete_project_count;
	}

	private function favourite_project_count() {
		global $wpdb;
		$tb_projects = esc_sql(wedevs_pm_tb_prefix() . 'pm_projects');
		$tb_meta     = esc_sql(wedevs_pm_tb_prefix() . 'pm_meta');
		$current_user_id = get_current_user_id();


		$favourite_project_count = $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT($tb_projects.id) as favourite_project 
			FROM  $tb_projects
			LEFT JOIN $tb_meta ON $tb_meta.project_id = $tb_projects.id
			WHERE $tb_meta.meta_key = %s 
			AND $tb_meta.entity_id = %d
			AND $tb_meta.meta_value is not null", 'favourite_project', $current_user_id ) . $this->visible_projects_sql( "{$tb_projects}.id" ) );

		return $favourite_project_count;

	}

	/**
	 * Condition that keeps the projects the current user can see, as where_users() does for the list.
	 *
	 * @param string $id_col Project id column.
	 *
	 * @return string " AND ..." or '' for admins.
	 */
	private function visible_projects_sql( $id_col ) {
		global $wpdb;

		if ( wedevs_pm_has_admin_capability( get_current_user_id() ) ) {
			return '';
		}

		return $wpdb->prepare( " AND {$id_col} IN ( SELECT project_id FROM {$this->tb_project_user} WHERE user_id = %d )", get_current_user_id() ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- column and table from code.
	}

	/**
	 * Format project data
	 *
	 * @param  Object $project
	 *
	 * @return array
	 */
	public function fromat_project( $project ) {
		$listmeta = Prefetch::get( 'project.inbox', $project->id, function ( $ids ) {
			return ( new Meta_Store() )->of_projects( 'task_list', 'list-inbox', $ids );
		} );

        if( $listmeta ) {
            $listmeta = $listmeta->meta_value;
        } else {
            $listmeta = 0;
		}

		$items = [
            'id'      	      	  => (int) $project->id,
            'project_id'      	  => (int) $project->id, //need for calendar task create form
			'title'   	  		  => isset( $project->title ) ? html_entity_decode( (string) $project->title, ENT_QUOTES, 'UTF-8' ) : '',
			'description' 		  => isset( $project->description ) ? [ 'html' => wedevs_pm_get_content( $project->description ), 'content' => $project->description ] : '',
			'status'	  		  => isset( $project->status ) ? $project->status : null,
			'budget'	  		  => isset( $project->budget ) ? $project->budget : null,
			'pay_rate'	  		  => isset( $project->pay_rate ) ? $project->pay_rate : null,
			'est_completion_date' => isset( $project->est_completion_date ) ? wedevs_pm_format_date( $project->est_completion_date ) : null,
			'order'				  => isset( $project->order ) ? $project->order : null,
			'projectable_type'	  => isset( $project->projectable_type ) ? $project->projectable_type : null,
			'favourite'	  		  => isset( $project->favourite ) ? $project->favourite : false,
			'created_at'		  => isset( $project->created_at ) ? wedevs_pm_format_date( $project->created_at ) : null,
			'updated_at'		  => isset( $project->updated_at ) ? wedevs_pm_format_date( $project->updated_at ) : null,
			'created_by'		  => isset( $project->created_by ) ? (int) $project->created_by : false,
			'list_inbox'		  => $listmeta,
        ];


        $items = $this->item_with( $items, $project );
        //$items = $this->item_meta( $items, $project );

        return apply_filters( 'wedevs_pm_project_transform', $items, $project );


		// $select_items = empty( $this->query_params['select'] ) ? null : $this->query_params['select'];

		// if ( ! is_array( $select_items ) && !is_null( $select_items ) ) {
		// 	$select_items = str_replace( ' ', '', $select_items );
		// 	$select_items = explode( ',', $select_items );
		// }

		// if ( empty( $select_items ) ) {
		// 	$this->item_with($items,$project);
		// 	$items = $this->item_meta( $items,$project );
			
		// 	return $items;
		// }

		// foreach ( $items as $item_key => $item ) {
		// 	if ( ! in_array( $item_key, $select_items ) ) {
		// 		unset( $items[$item_key] );
		// 	}
		// }

		// $this->item_with( $items,$project );
		// $items = $this->item_meta( $items,$project );
		
		// return $items;

	}


	private function item_with( &$items, $project ) {
		$with = empty( $this->query_params['with'] ) ? [] : $this->query_params['with'];

        if ( ! is_array( $with ) ) {
            $with = explode( ',', str_replace(' ', '', $with ) );
        }

        $with = array_merge( $this->with, $with );

        $project_with_items =  array_intersect_key( (array) $project, array_flip( $with ) );

        $items = array_merge( $items, $project_with_items );

        return $items;
	}

	// private function item_meta( $items, $project ) {
	// 	$meta = empty( $this->query_params['project_meta'] ) ? false : $this->query_params['project_meta'];

	// 	if ( ! $meta ) {
	// 		return $items;
	// 	}

	// 	$items['meta'] = empty( $project->meta ) ? ['data' => []] : ['data' => $project->meta];

	// 	return $items;
	// }


	/**
	 * Join others table information
	 *
	 * @return self
	 */
	private function with() {
		$this->include_assignees()
			->include_categories()
			->role_capabilities();

		$this->projects = apply_filters( 'wedevs_pm_project_with',$this->projects, $this->project_ids, $this->query_params );

		return $this;
	}

	private function meta() {
		// $meta = empty( $this->query_params['project_meta'] ) ? false : $this->query_params['project_meta'];
		
		// if ( ! $meta ) {
		// 	return $this;
		// }

		// if ( $meta && !is_array( $meta ) && $meta != 'all' ) {
		// 	$meta = explode( ',', $meta );
		// }

		// if ( $meta == 'all' ) {
		$this->project_task_list_count();
		$this->project_task_count();
		$this->project_subtask_count();
		$this->project_task_complete();
		$this->project_incomplete_tasks();
		$this->project_discussion_board_count();
		$this->project_milestones_count();
		$this->project_comments_count();
		$this->project_files_count();
		$this->project_activities_count();
		$this->get_meta_tb_data();
		$this->set_project_favourite_status();

		return $this;
		//}

		// if ( in_array( 'total_task_lists', $meta ) ) {
		// 	$this->project_task_list_count();
		// }

		// if ( in_array( 'total_tasks', $meta ) ) {
		// 	$this->project_task_count();
		// }

		// if ( in_array( 'total_complete_tasks', $meta ) ) {
		// 	$this->project_task_complete();
		// }

		// if ( in_array( 'total_incomplete_tasks', $meta ) ) {
		// 	$this->project_incomplete_tasks();
		// }

		// if ( in_array( 'total_discussion_boards', $meta ) ) {
		// 	$this->project_discussion_board_count();
		// }

		// if ( in_array( 'total_milestones', $meta ) ) {
		// 	$this->project_milestones_count();
		// }

		// if ( in_array( 'total_comments', $meta ) ) {
		// 	$this->project_comments_count();
		// }

		// if ( in_array('total_files', $meta ) ) {
		// 	$this->project_files_count();
		// }

		// if ( in_array('total_activities', $meta) ) {
		// 	$this->project_activities_count();
		// }

		//if ( in_array('favourite', $meta) ) {
			//$this->get_meta_tb_data();
		//}

		//return $this;
	}

	private function set_project_favourite_status() {
		
		if ( empty( $this->project_ids ) ) {
			return $this;
		}

		global $wpdb;

		$metas           = [];
		$tb_meta         = esc_sql( $wpdb->prefix . 'pm_meta' );
		$current_user_id = get_current_user_id();
		$project_ids_safe = array_map( 'absint', $this->project_ids );
		$project_placeholders = implode( ', ', array_fill( 0, count( $project_ids_safe ), '%d' ) );
		$query_data      = array_merge( $project_ids_safe, array( 'project', 'favourite_project', $current_user_id ) );
		
		$results = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT DISTINCT meta_key, meta_value, project_id
				FROM {$tb_meta}
				WHERE project_id IN ({$project_placeholders})  
					AND entity_type = %s
					AND meta_key = %s
					AND entity_id = %d",
				$query_data
			)
		);
		
		foreach ( $results as $result ) {
			$project_id = $result->project_id;
			unset( $result->project_id );
			$metas[$project_id] = $result;
		}
		
		foreach ( $this->projects as $project ) {
			if ( ! isset( $metas[$project->id] ) ) {
				$project->favourite = false;
				continue;
			}
			$project_meta = $metas[$project->id]; 
			$project->favourite = empty( $project_meta->meta_value ) ? false : true;
		}
		
		return $this;
	}

	private function get_meta_tb_data() {
		
		if ( empty( $this->project_ids ) ) {
			return $this;
		}

		global $wpdb;

		$metas          = [];
		$tb_projects    = esc_sql( wedevs_pm_tb_prefix() . 'pm_projects' );
		$tb_meta        = esc_sql( wedevs_pm_tb_prefix() . 'pm_meta' );
		$project_ids_safe = array_map( 'absint', $this->project_ids );
		$project_placeholders = implode( ', ', array_fill( 0, count( $project_ids_safe ), '%d' ) );
		$query_data     = array_merge( $project_ids_safe, array( 'project' ) );

		$results = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT DISTINCT {$tb_meta}.meta_key, {$tb_meta}.meta_value, {$tb_meta}.project_id, {$tb_meta}.entity_id
				FROM {$tb_meta}
				WHERE {$tb_meta}.project_id IN ({$project_placeholders})  
				AND {$tb_meta}.entity_type = %s",
				$query_data
			)
		);
		
		foreach ( $results as $key => $result ) {
			$project_id = $result->project_id;
			unset( $result->project_id );
			$metas[$project_id][] = $result;
		}

		foreach ( $this->projects as $key => $project ) {
			$filter_metas = empty( $metas[$project->id] ) ? [] : $metas[$project->id];
			foreach ( $filter_metas as $key => $filter_meta ) {
				$project->meta[$filter_meta->meta_key] = $filter_meta->meta_value;
			}
		}
		
		return $this;
	}

	private function project_incomplete_tasks() {

		if ( empty( $this->project_ids ) ) {
			return $this;
		}

		global $wpdb;

		$metas          = [];
		$tb_task        = esc_sql( $wpdb->prefix . 'pm_tasks' );
		$project_ids_safe = array_map( 'absint', $this->project_ids );
		$project_placeholders = implode( ', ', array_fill( 0, count( $project_ids_safe ), '%d' ) );
		$query_data     = array_merge( $project_ids_safe, array( 0 ) );
		$visible        = Privacy::where_visible( 'task', 'id' );

		$results = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT DISTINCT COUNT(id) as task_count, project_id
				FROM {$tb_task}
				WHERE project_id IN ({$project_placeholders})
				AND status = %d
				AND parent_id = 0 {$visible}
				GROUP by project_id",
				$query_data
			)
		);

		foreach ( $results as $result ) {
			$project_id = $result->project_id;
			unset( $result->project_id );
			$metas[$project_id] = $result->task_count;
		}

		foreach ( $this->projects as $project ) {
			$project->meta['data']['total_incomplete_tasks'] = empty( $metas[$project->id] ) ? 0 : $metas[$project->id];
		}

		return $this;
	}

	private function project_task_complete() {
		
		if ( empty( $this->project_ids ) ) {
			return $this;
		}

		global $wpdb;
		$metas          = [];
		$tb_projects    = esc_sql( wedevs_pm_tb_prefix() . 'pm_projects' );
		$tb_task        = esc_sql( wedevs_pm_tb_prefix() . 'pm_tasks' );
		$project_ids_safe = array_map( 'absint', $this->project_ids );
		$project_placeholders = implode( ', ', array_fill( 0, count( $project_ids_safe ), '%d' ) );
		$query_data     = array_merge( $project_ids_safe, array( 1 ) );
		$visible        = Privacy::where_visible( 'task', "{$tb_task}.id" );

		$results = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT DISTINCT COUNT({$tb_task}.id) as task_count, {$tb_task}.project_id
				FROM {$tb_task}
				WHERE {$tb_task}.project_id IN ({$project_placeholders})
				AND {$tb_task}.status = %d
				AND {$tb_task}.parent_id = 0 {$visible}
				GROUP by {$tb_task}.project_id",
				$query_data
			)
		);

		foreach ( $results as $key => $result ) {
			$project_id = $result->project_id;
			unset( $result->project_id );
			$metas[$project_id] = $result->task_count;
		}

		foreach ( $this->projects as $key => $project ) {
			$project->meta['data']['total_complete_tasks'] = empty( $metas[$project->id] ) ? 0 : $metas[$project->id];
		}

		return $this;
	}

	public function get_prepare_format( $ids, $is_string = false ) {

		if ( ! is_array( $ids ) ) {
			if ( strpos( $ids, ',' ) !== false ) {
				$ids = str_replace( ' ', '', $ids );
				$ids = explode( ',', $ids );
			}
		}
		
        // how many entries will we select?
        $how_many = count( $ids );

        // prepare the right amount of placeholders
        // if you're looing for strings, use '%s' instead
        if( $is_string ) {
            $placeholders = array_fill( 0, $how_many, '%s' );
        } else {
            $placeholders = array_fill( 0, $how_many, '%d' );
        }

        // glue together all the placeholders...
        // $format = '%d, %d, %d, %d, %d, [...]'
        $format = implode( ', ', $placeholders );

        return $format;
    }

	private function project_task_count() {
		
		if ( empty( $this->project_ids ) ) {
			return $this;
		}

		global $wpdb;

		$metas          = [];
		$tb_projects    = esc_sql( wedevs_pm_tb_prefix() . 'pm_projects' );
		$tb_task        = esc_sql( wedevs_pm_tb_prefix() . 'pm_tasks' );
		$project_ids_safe = array_map( 'absint', $this->project_ids );
		$project_placeholders = implode( ', ', array_fill( 0, count( $project_ids_safe ), '%d' ) );
		$visible        = Privacy::where_visible( 'task', 'pt.id' );

		$results = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT DISTINCT COUNT(pt.id) as task_count, pt.project_id
				FROM {$tb_task} as pt
				WHERE pt.project_id IN ({$project_placeholders})
				AND pt.parent_id = 0 {$visible}
				GROUP by pt.project_id",
				$project_ids_safe
			)
		);

		foreach ( $results as $key => $result ) {
			$project_id = $result->project_id;
			unset( $result->project_id );
			$metas[$project_id] = $result->task_count;
		}

		foreach ( $this->projects as $key => $project ) {
			$project->meta['data']['total_tasks'] = empty( $metas[$project->id] ) ? 0 : $metas[$project->id];
		}

		return $this;
	}

	private function project_subtask_count() {

		if ( empty( $this->project_ids ) ) {
			return $this;
		}

		global $wpdb;

		$metas          = [];
		$tb_task        = esc_sql( wedevs_pm_tb_prefix() . 'pm_tasks' );
		$project_ids_safe = array_map( 'absint', $this->project_ids );
		$project_placeholders = implode( ', ', array_fill( 0, count( $project_ids_safe ), '%d' ) );
		$visible        = Privacy::where_visible( 'task', 'pt.id' );

		$results = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT COUNT(pt.id) as task_count, pt.project_id
				FROM {$tb_task} as pt
				WHERE pt.project_id IN ({$project_placeholders})
				AND pt.parent_id != 0 {$visible}
				GROUP by pt.project_id",
				$project_ids_safe
			)
		);

		foreach ( $results as $result ) {
			$metas[$result->project_id] = $result->task_count;
		}

		foreach ( $this->projects as $project ) {
			$project->meta['data']['total_subtasks'] = empty( $metas[$project->id] ) ? 0 : $metas[$project->id];
		}

		return $this;
	}

	private function project_task_list_count() {
		
		if ( empty( $this->project_ids ) ) {
			return $this;
		}

		global $wpdb;

		$metas          = [];
		$tb_boards      = wedevs_pm_tb_prefix() . 'pm_boards';
		$query_data     = $this->project_ids;

		// Build IN clause placeholders
		$placeholders = implode(', ', array_fill(0, count($query_data), '%d'));

		array_push( $query_data, 'task_list' );
		array_unshift($query_data, $tb_boards);
		$visible        = Privacy::where_visible( 'task_list', 'pb.id' );

		$results = $wpdb->get_results( $wpdb->prepare( "SELECT DISTINCT COUNT(pb.id) as task_list_count ,  project_id
				FROM %i as pb
				WHERE pb.project_id IN ($placeholders)
				AND pb.type=%s {$visible}
				GROUP BY pb.project_id", $query_data )  );

		foreach ( $results as $key => $result ) {
			$project_id = $result->project_id;
			unset( $result->project_id );
			$metas[$project_id] = $result->task_list_count;
		}

		foreach ( $this->projects as $key => $project ) {
			$project->meta['data']['total_task_lists'] = empty( $metas[$project->id] ) ? 0 : $metas[$project->id];
		}

		return $this;
	}

	private function project_discussion_board_count() {
		
		if ( empty( $this->project_ids ) ) {
			return $this;
		}

		global $wpdb;

		$metas          = [];
		$tb_boards      = wedevs_pm_tb_prefix() . 'pm_boards';
		$query_data     = $this->project_ids;

		// Build IN clause placeholders
		$placeholders = implode(', ', array_fill(0, count($query_data), '%d'));

		array_push( $query_data, 'discussion_board' );
		array_unshift($query_data, $tb_boards);
		$visible        = Privacy::where_visible( 'discussion_board', 'pb.id' );

		$results = $wpdb->get_results( $wpdb->prepare( "SELECT DISTINCT COUNT(pb.id) as discussion_count ,  project_id
				FROM %i as pb
				WHERE pb.project_id IN ($placeholders)
				AND pb.type=%s {$visible}
				GROUP BY pb.project_id",  $query_data ) );

		foreach ( $results as $key => $result ) {
			$project_id = $result->project_id;
			unset( $result->project_id );
			$metas[$project_id] = $result->discussion_count;
		}

		foreach ( $this->projects as $key => $project ) {
			$project->meta['data']['total_discussion_boards'] = empty( $metas[$project->id] ) ? 0 : $metas[$project->id];
		}

		return $this;
	}


	private function project_comments_count() {
		
		if ( empty( $this->project_ids ) ) {
			return $this;
		}

		global $wpdb;

		$metas          = [];
		$tb_projects    = esc_sql( wedevs_pm_tb_prefix() . 'pm_projects' );
		$tb_comments    = esc_sql( wedevs_pm_tb_prefix() . 'pm_comments' );
		$project_ids_safe = array_map( 'absint', $this->project_ids );
		$project_placeholders = implode( ', ', array_fill( 0, count( $project_ids_safe ), '%d' ) );
		$visible        = Privacy::where_comment_visible( 'pcm' );

		$results = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT DISTINCT COUNT(pcm.id) as comment_count , project_id
				FROM {$tb_comments} as pcm
				WHERE pcm.project_id IN ({$project_placeholders}) {$visible}
				GROUP BY pcm.project_id",
				$project_ids_safe
			)
		);

		foreach ( $results as $key => $result ) {
			$project_id = $result->project_id;
			unset( $result->project_id );
			$metas[$project_id] = $result->comment_count;
		}

		foreach ( $this->projects as $key => $project ) {
			$project->meta['data']['total_comments'] = empty( $metas[$project->id] ) ? 0 : $metas[$project->id];
		}

		return $this;
	}

	/**
	 * Project Milestone Count
	 *
	 * @return self
	 */
	private function project_milestones_count() {

		if ( empty( $this->project_ids ) ) {
			return $this;
		}

		global $wpdb;

		$metas          = [];
		$tb_boards      = wedevs_pm_tb_prefix() . 'pm_boards';
		$query_data     = $this->project_ids;

		// Build IN clause placeholders
		$placeholders = implode(', ', array_fill(0, count($query_data), '%d'));

		array_push( $query_data, 'milestone' );
		array_unshift($query_data, $tb_boards);
		$visible        = Privacy::where_visible( 'milestone', 'pb.id' );

		$results = $wpdb->get_results( $wpdb->prepare( "SELECT DISTINCT COUNT(pb.id) as milestones_count ,  project_id
				FROM %i as pb
				WHERE pb.project_id IN ($placeholders)
				AND pb.type=%s {$visible}
				GROUP BY pb.project_id", $query_data ) );

		foreach ( $results as $key => $result ) {
			$project_id = $result->project_id;
			unset( $result->project_id );
			$metas[$project_id] = $result->milestones_count;
		}

		foreach ( $this->projects as $key => $project ) {
			$project->meta['data']['total_milestones'] = empty( $metas[$project->id] ) ? 0 : $metas[$project->id];
		}

		return $this;
	}

	/**
	 *  Project Total Files Count
	 *
	 * @return self object
	 */
	private function project_files_count() {
		
		if ( empty( $this->project_ids ) ) {
			return $this;
		}

		global $wpdb;

		$metas          = [];
		$tb_projects    = esc_sql( wedevs_pm_tb_prefix() . 'pm_projects' );
		$tb_files       = esc_sql( wedevs_pm_tb_prefix() . 'pm_files' );
		$project_ids_safe = array_map( 'absint', $this->project_ids );
		$project_placeholders = implode( ', ', array_fill( 0, count( $project_ids_safe ), '%d' ) );
		$visible        = Privacy::where_visible( 'file', 'pf.id' );

		$results = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT DISTINCT COUNT(pf.id) as file_count , project_id
				FROM {$tb_files} as pf
				WHERE pf.project_id IN ({$project_placeholders}) {$visible}
				GROUP BY pf.project_id",
				$project_ids_safe
			)
		);

		foreach ( $results as $key => $result ) {
			$project_id = $result->project_id;
			unset( $result->project_id );
			$metas[$project_id] = $result->file_count;
		}

		foreach ( $this->projects as $key => $project ) {
			$project->meta['data']['total_files'] = empty( $metas[$project->id] ) ? 0 : $metas[$project->id];
		}

		return $this;
	}

	/**
	 *  Project Total Activities Count
	 *
	 * @return self object
	 */
	private function project_activities_count() {

		if ( empty( $this->project_ids ) ) {
			return $this;
		}

		global $wpdb;

		$metas = [];
		$tb_projects    = esc_sql( wedevs_pm_tb_prefix() . 'pm_projects' );
		$tb_activites   = esc_sql( wedevs_pm_tb_prefix() . 'pm_activities' );
		$project_ids_safe = array_map( 'absint', $this->project_ids );
		$project_placeholders = implode( ', ', array_fill( 0, count( $project_ids_safe ), '%d' ) );
		$visible        = Privacy::where_activity_visible( 'pma' );

		$results = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT DISTINCT COUNT(pma.id) as activity_count , project_id
				FROM {$tb_activites} as pma
				WHERE pma.project_id IN ({$project_placeholders}) {$visible}
				GROUP BY pma.project_id",
				$project_ids_safe
			)
		);


		foreach ( $results as $key => $result ) {
			$project_id = $result->project_id;
			unset( $result->project_id );
			$metas[$project_id] = $result->activity_count;
		}

		foreach ( $this->projects as $key => $project ) {
			$project->meta['data']['total_activities'] = empty( $metas[$project->id] ) ? 0 : $metas[$project->id];
		}

		return $this;
	}

	/**
	 * Set project categories
	 *
	 * @return self object
	 */
	private function include_categories() {
		global $wpdb;
		$with = empty( $this->query_params['with'] ) ? [] : $this->query_params['with'];

		if ( ! is_array( $with ) ) {
			$with = explode( ',', $with );
		}

		$category = [];

		if ( ! in_array( 'categories', $with ) || empty( $this->project_ids ) ) {
			return $this;
		}

		$tb_categories  = esc_sql( wedevs_pm_tb_prefix() . 'pm_categories' );
		$tb_relation    = esc_sql( wedevs_pm_tb_prefix() . 'pm_category_project' );
		$project_ids_safe = array_map( 'absint', $this->project_ids );
		$project_placeholders = implode( ', ', array_fill( 0, count( $project_ids_safe ), '%d' ) );
		$query_data     = array_merge( $project_ids_safe, array( 'project' ) );

		$results = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT cats.id as id, cats.title, cats.description, rel.project_id
				FROM {$tb_categories} as cats
				LEFT JOIN {$tb_relation} as rel ON rel.category_id = cats.id
				where rel.project_id IN ({$project_placeholders}) 
				AND cats.categorible_type=%s",
				$query_data
			)
		);

		foreach ( $results as $key => $result ) {
			$project_id = $result->project_id;
			unset( $result->project_id );
			$category[$project_id] = $result;
		}

		foreach ( $this->projects as $key => $project ) {
			$project->categories['data'] = empty( $category[$project->id] ) ? [] : [$category[$project->id]];
		}

		return $this;
	}

	private function roles( $id ) {
		$roles = [
			1 => [
				'id'          => 1,
				'title'       => 'Manager',
				'slug'        => 'manager',
				'description' => 'Manager is a person who manages the project.'
			],
			2 => [
				'id'          => 2,
				'title'       => 'Co Worker',
				'slug'        => 'co_worker',
				'description' => 'Co-worker is person who works under a project.'
			],
			3 => [
				'id'          => 3,
				'title'       => 'Client',
				'slug'        => 'client',
				'description' => 'Client is a person who provid the project.'
			]
		];

		return isset( $roles[$id] ) ? $roles[$id] : false;
	}

	private function role_capabilities() {
		global $wpdb;

		if ( empty( $this->project_ids ) ) {
			return $this;
		}

		$tb_role_project = esc_sql( wedevs_pm_tb_prefix() . 'pm_role_project' );
		$tb_role_project_capabilities = esc_sql( wedevs_pm_tb_prefix() . 'pm_role_project_capabilities' );
		$project_ids_safe = array_map( 'absint', $this->project_ids );
		$project_placeholders = implode( ', ', array_fill( 0, count( $project_ids_safe ), '%d' ) );

		$results = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT DISTINCT rp.project_id, rp.role_id, rpc.capability_id
				FROM {$tb_role_project_capabilities} as rpc
				LEFT JOIN {$tb_role_project} as rp ON rp.id = rpc.role_project_id
				where rp.project_id IN ({$project_placeholders})",
				$project_ids_safe
			)
		);

		$caps = [];

		foreach ( $results as $key => $result ) {

			$caps[$result->project_id]['co_worker'] = [];
			$caps[$result->project_id]['client'] = [];
			$caps[$result->project_id]['manager'] = [];
		}

		foreach ( $results as $key => $result ) {
			if ( $result->role_id == 1 ) {
				$role_slug = 'manager';
			}

			if ( $result->role_id == 2 ) {
				$role_slug = 'co_worker';
			}

			if ( $result->role_id == 3 ) {
				$role_slug = 'client';
			}

			$cap_slug = wedevs_pm_default_cap( $result->capability_id );

			$caps[$result->project_id][$role_slug][$cap_slug] = true;
		}

		foreach ( $this->projects as $key => $project ) {
			if ( empty( $caps[$project->id] ) ) {
				$caps[$project->id]['manager'] = wedevs_pm_default_manager_caps();
				$caps[$project->id]['co_worker'] = wedevs_pm_default_co_caps();
				$caps[$project->id]['client'] = wedevs_pm_default_client_caps();
			}

			$project->role_capabilities = empty( $caps[$project->id] ) ? [] : $caps[$project->id];
		}

		return $this;
	}

	/**
	 * Set project ssignees
	 *
	 * @return self object
	 */
	private function include_assignees() {
		global $wpdb;
		$with = empty( $this->query_params['with'] ) ? [] : $this->query_params['with'];

		if ( ! is_array( $with ) ) {
			$with = explode( ',', $with );
		}

		$users = [];

		if ( ! in_array( 'assignees', $with ) || empty( $this->project_ids ) ) {
			return $this;
		}

		$tb_assignees   = esc_sql( wedevs_pm_tb_prefix() . 'pm_role_user' );
		$tb_users       = esc_sql( $wpdb->base_prefix . 'users' );
		$tb_user_meta   = esc_sql( $wpdb->base_prefix . 'usermeta' );
		$project_ids_safe = array_map( 'absint', $this->project_ids );
		$project_placeholders = implode( ', ', array_fill( 0, count( $project_ids_safe ), '%d' ) );

		if ( is_multisite() ) {
			$meta_key = wedevs_pm_user_meta_key();
			$query_data = array_merge( $project_ids_safe, array( $meta_key ) );

			$results = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT DISTINCT usr.ID as id, usr.display_name, usr.user_email as email, asin.project_id, asin.role_id
					FROM {$tb_users} as usr
					LEFT JOIN {$tb_assignees} as asin ON usr.ID = asin.user_id
					LEFT JOIN {$tb_user_meta} as umeta ON umeta.user_id = usr.ID
					where asin.project_id IN ({$project_placeholders}) 
					AND umeta.meta_key=%s",
					$query_data
				)
			);
		} else {
			$results = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT DISTINCT usr.ID as id, usr.display_name, usr.user_email as email, asin.project_id, asin.role_id
					FROM {$tb_users} as usr
					LEFT JOIN {$tb_assignees} as asin ON usr.ID = asin.user_id
					where asin.project_id IN ({$project_placeholders})",
					$project_ids_safe
				)
			);
		}
		
		// The users and their meta in two queries, not two per user.
		cache_users( array_values( array_unique( array_map( 'absint', wp_list_pluck( (array) $results, 'id' ) ) ) ) );

		foreach ( $results as $key => $result ) {
			$project_id = $result->project_id;
			unset( $result->project_id );

			$result->avatar_url = Avatar::get_url( $result->id );
			$result->email      = User_Response::visible_email( $result->id, $result->email );
			$result->username   = get_userdata( $result->id )->user_login ?? '';
			$result->github     = get_user_meta( $result->id, 'github', true );
			$result->bitbucket  = get_user_meta( $result->id, 'bitbucket', true );
			$result->roles = [
				'data' => [$this->roles($result->role_id)]
			];

			$users[$project_id][] = $result;
		}
		
		foreach ( $this->projects as $key => $project ) {
			$project->assignees['data'] = empty( $users[$project->id] ) ? [] : $users[$project->id];
		}

		return $this;
	}

	private function join() {
		global $wpdb;
		$current_user_id = get_current_user_id();

		$this->join .= $wpdb->prepare(" 
			LEFT JOIN {$wpdb->prefix}pm_meta 
			ON {$wpdb->prefix}pm_meta.project_id={$wpdb->prefix}pm_projects.id
				AND {$wpdb->prefix}pm_meta.meta_key=%s 
				AND {$wpdb->prefix}pm_meta.entity_id=%d", 
			
			'favourite_project', $current_user_id 
		);
		
		$this->join .= " LEFT JOIN {$wpdb->prefix}pm_role_user ON {$wpdb->prefix}pm_role_user.project_id={$wpdb->prefix}pm_projects.id";
		
		$this->join = apply_filters( 'wedevs_pm_project_join_query', $this->join, $this->query_params );

		return $this;
	}

	/**
	 * Set project where condition
	 *
	 * @return self object
	 */
	private function where() {

		$this->where_id()
			->where_category()
			->where_users()
			->where_title()
			->where_status();
		
		$this->where = apply_filters( 'wedevs_pm_project_where_query', $this->where, $this->query_params );

		return $this;
	}

	/**
	 * Filter project by ID
	 *
	 * @return self object
	 */
	private function where_id() {
		global $wpdb;
		$id = isset( $this->query_params['id'] ) ? $this->query_params['id'] : false;

		if ( empty( $id ) ) {
			return $this;
		}

		if ( is_array( $id ) ) {
			$query_format = wedevs_pm_get_prepare_format( $id );
			$this->where .= $wpdb->prepare( " AND {$this->tb_project}.id IN ($query_format)", $id );
		}

		if ( !is_array( $id ) ) {
			$this->where .= $wpdb->prepare( " AND {$this->tb_project}.id IN (%d)", $id );

			$explode = explode( ',', $id );

			if ( count( $explode ) == 1 ) {
				$this->is_single_query = true;
			}
		}

		return $this;
	}

	/**
	 * Filter porject by status
	 *
	 * @return self object
	 */
	private function where_status() {
		global $wpdb;
		$status = isset( $this->query_params['status'] ) ? $this->query_params['status'] : false;

		if ( empty( $status ) ) {
			return $this;
		}

		if ( $status == 'favourite' ) {
			$current_user_id = get_current_user_id();
			
			$this->where .= $wpdb->prepare( " 
				AND {$wpdb->prefix}pm_meta.entity_id=%d
				AND {$wpdb->prefix}pm_meta.meta_value IS NOT NULL
				AND {$wpdb->prefix}pm_meta.meta_key=%s", 
				$current_user_id, 'favourite_project'
			);
		
		} else {
			$attr = [
				'incomplete' => 0,
				'complete'   => 1,
				'pending'    => 2,
				'archived'   => 3
			];

			if ( gettype( $status ) == 'string' ) {
				$status = $attr[$status];
			}
			$this->where .= $wpdb->prepare( " AND {$this->tb_project}.status=%d", $status );
		}

		return $this;
	}

	/**
	 * Filter project by title
	 *
	 * @return self object
	 */
	private function where_title() {
		global $wpdb;
		$title = isset( $this->query_params['title'] ) ? $this->query_params['title'] : false;

		if ( empty( $title ) ) {
			return $this;
		}

		$this->where .= $wpdb->prepare( " AND {$this->tb_project}.title LIKE %s", '%' . $wpdb->esc_like( $title ) . '%' );

		return $this;
	}

	/**
	 * Filter project by users
	 *
	 * @return self object
	 */
	private function where_users() {
		global $wpdb;
		$inUsers = isset( $this->query_params['inUsers'] ) ? $this->query_params['inUsers'] : false;

		// if ( $inUsers === false ) {
		// 	$inUsers = isset( $this->query_params['users'] ) ? $this->query_params['users'] : false;
		// }

		if ( empty( $inUsers ) ) {
			if ( wedevs_pm_has_admin_capability( get_current_user_id() ) ) {
				return $this;
			}

			$inUsers = get_current_user_id();
		}

		// Non-admins only see projects they belong to; inUsers can narrow that list, never widen it.
		if ( ! wedevs_pm_has_admin_capability( get_current_user_id() ) ) {
			$this->where .= $wpdb->prepare(
				" AND {$this->tb_project}.id IN ( SELECT project_id FROM {$this->tb_project_user} WHERE user_id = %d )",
				get_current_user_id()
			);
		}

		$inUsers = wedevs_pm_get_prepare_data( $inUsers );

		if ( is_array( $inUsers ) ) {
			$query_format = wedevs_pm_get_prepare_format( $inUsers );

			if ( ! empty( trim( $query_format ) ) ) {
				$this->where .= $wpdb->prepare( " AND {$this->tb_project_user}.user_id IN ($query_format)", $inUsers );
			}
		} else {
			$this->where .= $wpdb->prepare( " AND {$this->tb_project_user}.user_id IN (%d)", $inUsers );
		}

		return $this;
	}

	/**
	 * Filter project by category
	 *
	 * @return self object
	 */
	private function where_category() {
		global $wpdb;
		$category = isset( $this->query_params['category'] ) ? $this->query_params['category'] : false;

		if ( empty( $category ) ) {
			return $this;
		}
		
		$this->join  .= " LEFT JOIN {$this->tb_category_project} ON {$this->tb_category_project}.project_id={$this->tb_project}.id";

		if ( is_array( $category ) ) {
			$query_format = wedevs_pm_get_prepare_format( $category );
			$this->where .= $wpdb->prepare( " AND {$this->tb_category_project}.category_id IN ($query_format)", $category );	
		} else {
			$this->where .= $wpdb->prepare( " AND {$this->tb_category_project}.category_id IN (%d)", $category );
		}
		

		return $this;
	}

	/**
	 * Generate project query limit
	 *
	 * @return self object
	 */
	private function limit() {
		global $wpdb;
		$per_page = isset( $this->query_params['per_page'] ) ? $this->query_params['per_page'] : false;

		if ( $per_page === false || $per_page == '-1' ) {
			return $this;
		}

		$this->limit = $wpdb->prepare( " LIMIT %d,%d", $this->get_offset(), $this->get_per_page() );

		return $this;
	}

	private function orderby() {
        global $wpdb;

		$tb_pm_projects    = $wpdb->prefix . 'pm_projects';
		$odr_prms = isset( $this->query_params['orderby'] ) ? $this->query_params['orderby'] : false;

        if ( $odr_prms === false && !is_array( $odr_prms ) ) {
            return $this;
        }

		// Whitelist of allowed columns for ordering
		$allowed_columns = array(
			'id',
			'title',
			'description',
			'status',
			'budget',
			'pay_rate',
			'est_completion_date',
			'color_code',
			'order',
			'created_by',
			'created_at',
			'updated_at'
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
			$order[] = sprintf("%s.%s %s", $tb_pm_projects, esc_sql($key), esc_sql($value));
        }

        // Starred projects stay grouped on top, but the chosen sort applies inside
        // that group too; the star order is only the fallback when no sort is given.
        $this->orderby = ! empty( $order )
            ? "ORDER BY ({$wpdb->prefix}pm_meta.meta_value IS NULL) ASC, " . implode( ', ', $order )
            : "ORDER BY {$wpdb->prefix}pm_meta.meta_value DESC";

        return $this;
    }

	/**
	 * Get offset
	 *
	 * @return int
	 */
	private function get_offset() {
		$page   = isset( $this->query_params['page'] ) ? $this->query_params['page'] : false;
		$page   = empty( $page ) ? 1 : absint( $page );
		$limit  = $this->get_per_page();
		$offset = ( $page - 1 ) * $limit;

		return $offset;
	}

	/**
	 * Get the number for projects per page
	 *
	 * @return int
	 */
	private function get_per_page() {
		$per_page = isset( $this->query_params['per_page'] ) ? $this->query_params['per_page'] : false;

		if ( ! empty( $per_page ) && intval( $per_page ) ) {
			return (int) $per_page;
		}

		$per_page = wedevs_pm_get_setting( 'project_per_page' );

		return empty( $per_page ) ? 10 : (int) $per_page;

		return 10;
	}

	/**
	 * Execute the projects query
	 *
	 * @return self object
	 */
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
				FROM 
					%i
					{$join}
				WHERE %d=%d 
					{$where}
					{$orderby}
					{$limit}",
				$this->tb_project,
				$this->tb_project,
				1,
				1
			)
		);
		
		$this->found_rows = $wpdb->get_var( "SELECT FOUND_ROWS()" );

		$this->projects   = $results;

		if ( ! empty( $results ) && is_array( $results ) ) {
			$this->project_ids = wp_list_pluck( $results, 'id' );
		}

		if ( ! empty( $results ) && !is_array( $results ) ) {
			$this->project_ids = [$results->id];
		}

		return $this;
	}

	/**
	 * Set table name as class object
	 */
	private function set_table_name() {
		$this->tb_project = esc_sql( wedevs_pm_tb_prefix() . 'pm_projects' );
		$this->tb_list    = esc_sql( wedevs_pm_tb_prefix() . 'pm_boards' );
		$this->tb_task    = esc_sql( wedevs_pm_tb_prefix() . 'pm_tasks' );
		$this->tb_project_user     = wedevs_pm_tb_prefix() . 'pm_role_user';
		$this->tb_task_user        = wedevs_pm_tb_prefix() . 'pm_assignees';
		$this->tb_categories       = wedevs_pm_tb_prefix() . 'pm_categories';
		$this->tb_category_project = wedevs_pm_tb_prefix() . 'pm_category_project';
	}
}
