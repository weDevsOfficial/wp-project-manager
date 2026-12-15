<?php

namespace WeDevs\PM\Search\Controllers;

use WP_REST_Request;
use WeDevs\PM\Common\Traits\Transformer_Manager;
use WeDevs\PM\User\DataStore\User_Role_Store;
use WeDevs\PM\Common\Traits\Request_Filter;
use WeDevs\PM\Project\DataStore\Project_Store;
use WeDevs\PM\Task\Models\Task;
use WeDevs\PM\Task\DataStore\Task_Store;
use WeDevs\PM\Common\DataStore\Board_Store;
use WeDevs\PM\Common\Privacy;
use WeDevs\PM\REST\RestController;

class Search_Controller extends RestController {
	use Transformer_Manager, Request_Filter;

    /**
     * Register this controller's REST routes (pm/v2).
     *
     * @return void
     */
    public function register_routes() {
        $this->route( 'GET', 'search', 'search', [ \WeDevs\PM\Core\Permissions\Authentic::class ] );
        $this->route( 'GET', 'admin-topbar-search', 'searchTopBar', [ \WeDevs\PM\Core\Permissions\Authentic::class ] );
    }


	public function search( WP_REST_Request $request ) {
		$string     = sanitize_text_field( $request->get_param( 'query' ) );
    	$project_id = intval( $request->get_param( 'project_id' ) );
		$model      = $request->get_param( 'model' ); //[milestone, discussion_board, task_list, task]
		$model 		= empty( $model ) ? '' : $model;

		if ( empty( trim( $string ) ) ) {
			return $this->get_default_result();
		}

    	if ( $project_id || !empty( $model ) ) {
    		// A supplied project_id must be one the caller can access.
    		if ( $project_id && ! wedevs_pm_user_can( 'view_project', $project_id ) ) {
    			return new \WP_Error( 'pm_search', __( 'You have no permission.', 'wedevs-project-manager' ), [ 'status' => 403 ] );
    		}
    		return $this->get_result_for_project( $string, $project_id, $model );
    	}
    	return $this->get_all_result( $string );
	}

    public function searchTopBar( WP_REST_Request $request ) {
        $string = sanitize_text_field( $request->get_param( 'query' ) );

        if ( empty( trim( $string ) ) ) {
            return $this->get_default_result();
        }

        return $this->get_all_result( $string );
    }

	public function get_result_for_project ( $string, $project_id, $model ) {
		if ( ! $string ) {
			return [];
		}
		$items = [];

		if ( 'tasks' === $model ) {
			$items = array_merge( $items, $this->search_in_tasks( $string, $project_id ) );
		} else if ( 'milestone'=== $model  ) {
			$items = array_merge($items, $this->search_in_broad( $string, $project_id, ['milestone'] ) );
		} else if ( 'discussion_board' === $model ) {
			$items = array_merge( $items, $this->search_in_broad( $string, $project_id, ['discussion_board'] ) );
		} else if ( 'task_list'=== $model  ) {
			$items = array_merge( $items, $this->search_in_broad( $string, $project_id, ['task_list'] ) );
		} elseif ( 'project' === $model ) {
			$items = array_merge( $items, $this->search_in_project( $string ) );
		}

        return $items;

	}

    public function get_all_result( $string, $project_id = false ) {
		if ( ! $string ) {
			return [];
		}
		$items = [];

		$items = array_merge( $items, $this->search_in_project( $string, $project_id ) );

		$items = array_merge( $items, $this->search_in_tasks( $string, $project_id ));

		$items = array_merge( $items, $this->search_in_broad( $string, $project_id ));

        if ( empty( $items ) ) {
            $items = [ [ "no_result" => __( "No results found.", 'wedevs-project-manager' ) ]];
		}

        return $items;
	}

	function search_in_project ( $string, $user_id = false ) {
		global $wpdb;

		$user_id = empty($user_id) ? get_current_user_id() : $user_id;
		$extra   = $wpdb->prepare( ' AND title LIKE %s', '%' . $wpdb->esc_like( $string ) . '%' );

		// user is assigneed in project
		if ( !wedevs_pm_has_manage_capability( $user_id ) ){
			$extra .= ' AND ' . Project_Store::member_sql( $user_id );
		}

		$projects = ( new Project_Store() )->query( [ 'extra' => $extra, 'orderby' => 'created_at', 'order' => 'DESC' ] );

		return $this->format_items( $projects, 'project' );

	}

	/**
	 * Search i tasks
	 *
	 * @param $string Query string
	 * @param $project_id
	 *
	 * @return Array result items
	 */
	function search_in_tasks (  $string, $project_id = false ) {

		global $wpdb;

		// Private tasks, and tasks of private lists, the user may not see are left out (both privacy flags).
		$where = [];
		$extra = $wpdb->prepare( ' AND title LIKE %s', '%' . $wpdb->esc_like( $string ) . '%' )
			. Privacy::where_visible( 'task', esc_sql( wedevs_pm_tb_prefix() . 'pm_tasks' ) . '.id' );

		if ( $project_id ) {
			$where['project_id'] = $project_id;
		} elseif ( ! wedevs_pm_has_manage_capability() ) {
			$where['project_id'] = array_values( (array) $this->user_in_projects() );
		}

		$tasks = ( new Task_Store() )->query( [ 'where' => $where, 'extra' => $extra, 'orderby' => 'created_at', 'order' => 'DESC' ] );

		return $this->format_items( $tasks, 'task', $this->first_lists( $tasks ) );
	}

	/**
	 * Search i tasks
	 *
	 * @param $string Query string
	 * @param $project_id
	 * @param $type [  ]
	 *
	 * @return Array result items
	 */

	function search_in_broad ($string,  $project_id = false, $type = [] ) {

		global $wpdb;

		$where  = [];
		$boards = esc_sql( wedevs_pm_tb_prefix() . 'pm_boards' );
		$extra  = $wpdb->prepare( ' AND title LIKE %s', '%' . $wpdb->esc_like( $string ) . '%' );

		// Private boards the user may not see are left out (both privacy flags).
		foreach ( $type ? (array) $type : [ 'milestone', 'discussion_board', 'task_list' ] as $board_type ) {
			$extra .= Privacy::where_visible( $board_type, "{$boards}.id" );
		}

		if ( $project_id ) {
			$where['project_id'] = $project_id;
		} elseif ( ! wedevs_pm_has_manage_capability() ) {
			$where['project_id'] = array_values( (array) $this->user_in_projects() );
		}

		if ( ! empty( $type ) ) {
			$where['type'] = array_values( (array) $type );
		}

		return $this->format_items( ( new Board_Store() )->search( $where, $extra ), 'board' );
	}


	/**
	 * Get Results of search
	 *
	 * @param $item search items
	 * @param $type result type
	 *
	 * @return Array
	 */
	private function format_items( $items, $type, $lists = [] ) {
    	$items_array = [];

    	foreach ( $items as $item ) {
    		$result = [];
    		$result['type']  = $type;

    		if ( $type !== 'project' ) {
    			$result['project_id'] = $item->project_id;
    			$project_id =  $item->project_id;
    		} else {
    			$project_id = $item->id;
    		}


    		if ( $type == 'task' ) {
    			$result['task_list_id'] = isset( $lists[ $item->id ] ) ? $lists[ $item->id ] : null;

    			if ( $item->parent_id !== "0" ) {
	    			$result['type'] = 'subtask';
	    			$result['parent_id'] = $item->parent_id;
	    		}
    		}

    		if ( $type == 'board' ) {
    			// Private boards are already left out by Privacy::where_visible().
    			$result['type'] = $item->type;
    		}

			$result['title'] = html_entity_decode( $item->title, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			$result['id']    = $item->id;

    		$items_array[] = $result;
    	}

    	return $items_array;
	}

	/**
	 * Id of the first task list of each task, as the eager-loaded task_lists read them.
	 *
	 * @param Task[] $tasks Tasks.
	 *
	 * @return array Task id => list id.
	 */
	private function first_lists( array $tasks ) {
		global $wpdb;

		if ( ! $tasks ) {
			return [];
		}

		$ids        = array_map( function ( Task $task ) {
			return $task->get_id();
		}, $tasks );
		$boards     = esc_sql( wedevs_pm_tb_prefix() . 'pm_boards' );
		$boardables = esc_sql( wedevs_pm_tb_prefix() . 'pm_boardables' );
		$lists      = [];

		foreach ( (array) $wpdb->get_results( "SELECT b.id, l.boardable_id FROM {$boards} b INNER JOIN {$boardables} l ON b.id = l.board_id WHERE l.boardable_id IN (" . implode( ',', $ids ) . ") AND l.board_type = 'task_list' AND l.boardable_type = 'task' AND b.type = 'task_list'" ) as $row ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- tables escaped, ids are ints.
			if ( ! isset( $lists[ (int) $row->boardable_id ] ) ) {
				$lists[ (int) $row->boardable_id ] = (int) $row->id;
			}
		}

		return $lists;
	}

	function user_in_projects ( $user_id = false ) {
		$user_id = empty( $user_id ) ? get_current_user_id() : $user_id;

		return ( new User_Role_Store() )->pluck( 'project_id', [ 'user_id' => $user_id ] );
	}

	function get_default_result() {
		$user_id = get_current_user_id();
		$projects = ( new Project_Store() )->open_favourites_first( $user_id, wedevs_pm_has_manage_capability( $user_id ), 5 );

		return $this->format_items( $projects, 'project' );
	}
}
