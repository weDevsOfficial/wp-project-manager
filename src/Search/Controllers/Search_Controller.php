<?php

namespace WeDevs\PM\Search\Controllers;

use WP_REST_Request;
use League\Fractal\Resource\Item as Item;
use League\Fractal\Resource\Collection as Collection;
use WeDevs\PM\Common\Traits\Transformer_Manager;
use WeDevs\PM\User\Models\User_Role;
use WeDevs\PM\Common\Traits\Request_Filter;
use WeDevs\PM\User\Models\User;
use WeDevs\PM\Project\Models\Project;
use WeDevs\PM\Task\Models\Task;
use WeDevs\PM\Common\DataStore\Board_Store;
use Illuminate\Database\Capsule\Manager as DB;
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

	public function search_by_client( WP_REST_Request $request ) {
        $string = $request->get_param('query');
		$current_user_id = get_current_user_id();
		$projects = [];

		$project_ids = [];

		if ( ! wedevs_pm_has_manage_capability( $current_user_id ) ) {
			$project_ids = $this->user_in_projects( $current_user_id );
		}


        $users = User::with( 'projects' )
                ->where( 'display_name', 'like', '%'.$string.'%' )
                ->orWhere( 'user_login',  'like', '%'.$string.'%' )
                ->orWhere( 'user_nicename',  'like', '%'.$string.'%' )
                ->orWhere( 'user_email', 'like', '%'.$string.'%' )
                ->get();


        $users->map( function( $user ) use ( &$projects, $project_ids ) {
            $user->projects->map( function( $project ) use ( &$projects, $project_ids ) {

				if ( ! empty( $project_ids ) ) {
					if (  in_array( $project->id, $project_ids ) ) {
						$projects[] = $project->toArray();
					}
				} else {
					$projects[] = $project->toArray();
				}
			});

        });

        if ( empty( $projects ) ) {
            $projects = [ [ "no_result" => __( "No results found.", 'wedevs-project-manager' )] ];
        }

        return $projects;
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
		$user_id = empty($user_id) ? get_current_user_id() : $user_id;

		$projects = Project::where( 'title', 'like', '%'. $string.'%')->orderBy( 'created_at', 'DESC' );;

		// user is assigneed in project
		if ( !wedevs_pm_has_manage_capability( $user_id ) ){
    		$projects = $projects->whereHas('assignees', function( $q ) use ( $user_id ) {
				$q->where('user_id', $user_id );
			});
		}

		$projects = $projects->get(['id', 'title', 'description']);


		return $this->format_items( $projects, 'project' );

	}

    function search_project_type ( $string, $type = 0, $user_id = false) {
        $user_id = empty($user_id) ? get_current_user_id() : $user_id;

        $projects = Project::where( 'title', 'like', '%'. $string.'%')
            ->where( 'status', '=', $type);

        // user is assigneed in project
        if ( !wedevs_pm_has_manage_capability( $user_id ) ){
            $projects = $projects->whereHas('assignees', function( $q ) use ( $user_id ) {
                $q->where('user_id', $user_id );
            });
        }

        $projects = $projects->get(['id', 'title', 'description']);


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

		$tasks = Task::with( [
			'metas' =>  function( $q ) {
				$q->where('meta_key', 'privacy')->where('meta_value', 1);
			},
			'task_lists' => function( $q ) {
				$q->select( wedevs_pm_tb_prefix() . 'pm_boards.id' );
			}
		])
		->where( 'title', 'like', '%'. $string.'%')
		->orderBy( 'created_at', 'DESC' );

		if ( $project_id ) {

			$tasks = $tasks->where( 'project_id', $project_id );
			$tasks = $this->tasks_privacy( $tasks, $project_id );

		} else {
			if (! wedevs_pm_has_manage_capability() ) {
				$tasks = $this->remove_private_task( $tasks );
			}
		}

		$tasks = $tasks->get(['id', 'title', 'description', 'parent_id', 'project_id']);

		return $this->format_items( $tasks, 'task' );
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

		$where = [];
		$extra = $wpdb->prepare( ' AND title LIKE %s', '%' . $string . '%' );

		if ( $project_id ) {
			$where['project_id'] = $project_id;
			$extra              .= $this->board_privacy( $type, $project_id );
		} else {
			if (! wedevs_pm_has_manage_capability() ) {

				$project_ids = $this->user_in_projects();

				$where['project_id'] = array_values( (array) $project_ids );
				foreach ( $project_ids as $pid ) {
					$extra .= $this->board_privacy( $type, $pid );
				}
			}
		}

		if ( ! empty( $type ) ) {
			$where['type'] = array_values( (array) $type );
		}

		return $this->format_items( ( new Board_Store() )->search( $where, $extra ), 'board' );
	}


	/**
	 * Prepared condition hiding the boards made private in a project, or ''
	 * when the user may see them.
	 *
	 * @param string[] $board_type Board types searched.
	 * @param int      $project_id Project id.
	 *
	 * @return string
	 */
	function board_privacy ( $board_type, $project_id ) {
		global $wpdb;

		if ( wedevs_pm_is_manager( $project_id ) ) {
			return '';
		}

		if ( in_array( 'milestone', $board_type ) && wedevs_pm_user_can( 'view_private_milestone', $project_id ) ) {
			return '';
		}

		if ( in_array( 'discussion_board', $board_type ) && wedevs_pm_user_can( 'view_private_message', $project_id ) ) {
			return '';
		}

		if ( in_array( 'task_list', $board_type ) && wedevs_pm_user_can( 'view_private_list', $project_id ) ) {
			return '';
		}

		$boards = esc_sql( wedevs_pm_tb_prefix() . 'pm_boards' );
		$meta   = esc_sql( wedevs_pm_tb_prefix() . 'pm_meta' );

		return $wpdb->prepare( " AND NOT EXISTS ( SELECT 1 FROM {$meta} m WHERE m.entity_id = {$boards}.id AND m.entity_type IN ( 'milestone', 'task_list', 'discussion_board' ) AND m.meta_key = 'privacy' AND m.meta_value != '0' AND m.project_id = %s )", $project_id ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- tables escaped.
	}
	/**
	 * Get Results of search
	 *
	 * @param $item search items
	 * @param $type result type
	 *
	 * @return Array
	 */
	private function format_items( $items, $type ) {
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
    			$result['task_list_id'] = isset( $item->task_lists[0] ) ? $item->task_lists[0]->id : null;

    			if ( $item->parent_id !== "0" ) {
	    			$result['type'] = 'subtask';
	    			$result['parent_id'] = $item->parent_id;
	    		}
    		}

    		if ( $type == 'board' ) {
    			if (
    				isset( $item->metas[0] )
    				&&  $item->type == 'milestone'
    				&& !wedevs_pm_user_can( 'view_private_milestone', $item->project_id )
    			) {
    				continue ;
    			}
    			if (
    				isset( $item->metas[0] )
    				&&  $item->type == 'discussion_board'
    				&& !wedevs_pm_user_can( 'view_private_message', $item->project_id )
    			) {
    				continue ;
    			}

    			if (
    				isset( $item->metas[0] )
    				&&  $item->type == 'task_list'
    				&& !wedevs_pm_user_can( 'view_private_list', $item->project_id )
    			) {
    				continue ;
    			}
    			$result['type'] = $item->type;
    		}

			$result['title'] = html_entity_decode( $item->title, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			$result['id']    = $item->id;

    		$items_array[] = $result;
    	}

    	return $items_array;
	}

	/**
	 * Here is a complex situation
	 * you are searching in gloablly not in project,
	 * you Dosen't know have ability to view the project
	 * 		&& have permissions to view tasks (task is private)
	 * 		&& also task list is private
	 */
	function remove_private_task ( $tasks, $user_id = false ) {
		$user_id = empty($user_id) ? get_current_user_id() : $user_id;

		// remove Task from projects where yoiu have not abilit to view
		$project_ids = $this->user_in_projects($user_id);

		$tasks = $tasks->whereIn('project_id', $project_ids );

		foreach ( $project_ids as $pid ) {
			// filter private tasks if not ability
			$tasks = $this->tasks_privacy( $tasks, $pid );
		}

		return $tasks;

	}

	/**
	 * task privacy query for tasks,
	 *
	 * @param $tasks QueryBuilder
	 * @param $project_id initeger
	 *
	 * @return QueryBuilder
	 */
	function tasks_privacy ( $tasks, $project_id ) {

		if ( wedevs_pm_is_manager( $project_id ) ) {
			return $tasks;
		}

		if ( ! wedevs_pm_user_can( 'view_private_task', $project_id ) ) {
			// when tasks are praivate and not ability to view
			$tasks = $tasks->withoutMeta( function ( $query ) use( $project_id ) {
					$query->where( 'meta_key', '=', 'privacy' )
						->where( 'meta_value', '!=', '0' )
						->where( 'project_id', '=', $project_id );

				});
		}

		// When list is private and not avility to view list
		if ( ! wedevs_pm_user_can( 'view_private_list', $project_id )  ) {
			$tasks = $tasks->whereDoesntHave( 'task_lists', function ( $lists ) use ( $project_id ) {
				$lists->hasMeta( function ( $query ) use ( $project_id ) {
					$query->where( 'meta_key', '=', 'privacy' )
						->where( 'meta_value', '!=', '0' )
						->where( 'project_id', '=', $project_id );
				} );
			} );
		}

		return $tasks;
	}

	function user_in_projects ( $user_id = false ) {
		$user_id = empty( $user_id ) ? get_current_user_id() : $user_id;

		$projects_ids =  User_Role::where( 'user_id', $user_id )->get(['project_id'])->toArray();

		return wp_list_pluck( $projects_ids, 'project_id' );
	}

	function get_default_result() {
		$user_id = get_current_user_id();
		$projects = Project::where( 'status', 0 );

		if ( !wedevs_pm_has_manage_capability( $user_id ) ){
    		$projects = $projects->whereHas('assignees', function( $q ) use ( $user_id ) {
    					$q->where('user_id', $user_id );
    				});
    	}

		$projects = $projects->leftJoin( wedevs_pm_tb_prefix() . 'pm_meta', function ( $join ) use( $user_id ) {
			$join->on( wedevs_pm_tb_prefix().'pm_projects.id', '=',  wedevs_pm_tb_prefix().'pm_meta.project_id' )
			->where('meta_key', '=', 'favourite_project')->where('entity_id', '=', $user_id);
		})
		->selectRaw( wedevs_pm_tb_prefix().'pm_projects.*' )
		->groupBy( wedevs_pm_tb_prefix().'pm_projects.id' )
		->orderBy( wedevs_pm_tb_prefix().'pm_meta.meta_value', 'DESC');

		$projects = $projects->orderBy(  wedevs_pm_tb_prefix().'pm_projects.created_at', 'DESC' )->take(5);
		$projects = $projects->get(['id', 'title', 'description']);


		return $this->format_items( $projects, 'project' );
	}
}
