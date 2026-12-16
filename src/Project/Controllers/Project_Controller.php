<?php

namespace WeDevs\PM\Project\Controllers;

use WP_REST_Request;
use WeDevs\PM\Project\Models\Project;
use WeDevs\PM\Project\DataStore\Project_Store;
use WeDevs\PM\Common\Traits\Request_Filter;
use WeDevs\PM\User\DataStore\User_Role_Store;
use WeDevs\PM\User\REST\Users_Controller;
use WeDevs\PM\User\Helper\User_Response;
use WeDevs\PM\Category\DataStore\Category_Store;
use WeDevs\PM\Category\REST\Categories_Controller;
use WeDevs\PM\Comment\DataStore\Comment_Store;
use WeDevs\PM\File\DataStore\File_Store;
use WeDevs\PM\Milestone\DataStore\Milestone_Store;
use WeDevs\PM\Milestone\Controllers\Milestone_Controller;
use WeDevs\PM\Discussion_Board\DataStore\Discussion_Board_Store;
use WeDevs\PM\Discussion_Board\Controllers\Discussion_Board_Controller;
use WeDevs\PM\Task_List\Controllers\Task_List_Controller;
use WeDevs\PM\Task\Controllers\Task_Controller;
use WeDevs\PM\Task\Models\Task;
use WeDevs\PM\Common\Privacy;
use WeDevs\PM\Common\Prefetch;
use WeDevs\PM\Common\DataStore\Meta_Store;
use WeDevs\PM\Common\DataStore\Board_Store;
use WeDevs\PM\Common\DataStore\Boardable_Store;
use WeDevs\PM\Common\DataStore\Assignee_Store;
use WeDevs\PM\Activity\DataStore\Activity_Store;
use WeDevs\PM\Task_List\DataStore\Task_List_Store;
use WeDevs\PM\Task\DataStore\Task_Store;
use WeDevs\PM\Project\Helper\Project_Role_Relation;
use WeDevs\PM\Settings\DataStore\Settings_Store;
use WeDevs\PM\Settings\AI\Api_Key;
use WeDevs\PM\Settings\AI\Config as AI_Config;
use WeDevs\PM\REST\RestController;

class Project_Controller extends RestController {

	use Request_Filter;

    /**
     * Register this controller's REST routes (pm/v2).
     *
     * @return void
     */
    public function register_routes() {
        $this->route( 'GET', 'advanced/projects', 'index', [ \WeDevs\PM\Core\Permissions\Authentic::class ] );
        $this->route( 'GET', 'projects', [ new \WeDevs\PM\Project\Helper\Project(), 'get_projects' ], [ \WeDevs\PM\Core\Permissions\Authentic::class ] );
        $this->route( 'GET', 'projects/{id}', 'show', [ \WeDevs\PM\Core\Permissions\Access_Project::class ] );
        $this->route( 'POST', 'projects', 'store', [ \WeDevs\PM\Core\Permissions\Project_Create_Capability::class ], \WeDevs\PM\Project\Validators\Create_Project::class, \WeDevs\PM\Project\Sanitizers\Project_Sanitizer::class );
        $this->route( 'POST', 'projects/{id}/update', 'update', [ \WeDevs\PM\Core\Permissions\Project_Manage_Capability::class ], \WeDevs\PM\Project\Validators\Update_Project::class, \WeDevs\PM\Project\Sanitizers\Project_Sanitizer::class );
        $this->route( 'POST', 'projects/{id}/favourite', 'favourite_project', [ \WeDevs\PM\Core\Permissions\Access_Project::class ] );
        $this->route( 'POST', 'projects/{id}/delete', 'destroy', [ \WeDevs\PM\Core\Permissions\Project_Manage_Capability::class ], null, \WeDevs\PM\Project\Sanitizers\Delete_Sanitizer::class );
        $this->route( 'POST', 'projects/ai/generate', 'ai_generate', [ \WeDevs\PM\Core\Permissions\Project_Create_Capability::class ] );
    }


	// Token limit constants for AI generation
	const MIN_MAX_TOKENS = 500;
	const MAX_MAX_TOKENS = 16384;
    const MAX_JSON_CONTENT_SIZE = 1000000; // 1MB limit for JSON repair operations
    const TIMEOUT_DURATION = 300;

    public function index( WP_REST_Request $request ) {
		$per_page = intval( $request->get_param( 'per_page' ) );
		$page     = intval( $request->get_param( 'page' ) );
		$status   = sanitize_text_field($request->get_param('status'));
		$category = intval($request->get_param('category'));

		$per_page_from_settings = wedevs_pm_get_setting( 'project_per_page' );
		$per_page_from_settings = $per_page_from_settings ? $per_page_from_settings : 15;

		$per_page = $per_page ? $per_page : $per_page_from_settings;
		$page     = $page ? $page : 1;

		// Opt-in: the Projects page keeps archived projects in their own list.
		// Clients that never send the flag still get every status, as before.
		$exclude_archived = $this->excludes_archived( $request );

		// Search by title (used by React UI search bar)
		$title = sanitize_text_field( $request->get_param( 'title' ) );

		$odr_prms = sanitize_text_field( $request->get_param( 'orderby' ) );
		$order_column = 'created_at';
		$order_dir    = 'DESC';

		if ( ! empty( $odr_prms ) ) {
			$allowed_columns = array( 'id', 'title', 'status', 'created_at', 'updated_at' );
			$parts = explode( ':', $odr_prms );
			$col   = isset( $parts[0] ) ? $parts[0] : '';
			$dir   = isset( $parts[1] ) ? strtoupper( $parts[1] ) : 'DESC';

			if ( in_array( $col, $allowed_columns, true ) ) {
				$order_column = $col;
			}
			if ( in_array( $dir, array( 'ASC', 'DESC' ), true ) ) {
				$order_dir = $dir;
			}
		}

		$user_id  = get_current_user_id();
		$ids      = $this->category_project_ids( $category );
		$all      = wedevs_pm_has_admin_capability( $user_id );
		$store    = new Project_Store();
		$projects = $store->listing( [
			'user_id'          => $user_id,
			'all'              => $all,
			'ids'              => $ids,
			'favourite'        => 'favourite' === $status,
			'status'           => in_array( $status, Project::$status ) ? array_search( $status, Project::$status ) : null, // phpcs:ignore WordPress.PHP.StrictInArray.MissingTrueStrict -- loose, as before.
			'exclude_archived' => $exclude_archived && ( '' === $status || 'favourite' === $status ),
			'title'            => empty( $title ) ? '' : $title,
			'orderby'          => $order_column,
			'order'            => $order_dir,
			// -1 makes the page as long as the list.
			'per_page'         => $per_page,
			'page'             => $page,
		] );

		if ( -1 === intval( $per_page ) ) {
			// An empty list paged by 15, the ORM paginator's default.
			$per_page = $projects['total'] ?: 15;
		}

		$items = self::prepare_projects( $projects['items'] );

		return [
			'data' => $items,
			'meta' => array_merge(
				$this->projects_meta( $store->listing_counts( $user_id, $all, $ids, $exclude_archived ), $exclude_archived ),
				[ 'pagination' => self::pagination( $projects['total'], count( $items ), $per_page, $page ) ]
			),
		];
	}

    /**
     * A project as the project endpoints answer it, with its default includes
     * (creator, updater, categories, assignees, meta, through their filter)
     * and those asked for with ?with= at $scope (overview_graph, task_lists, tasks).
     *
     * @param Project    $item     Project.
     * @param string     $scope    Include path of the project, e.g. 'project.'.
     * @param array|null $defaults Default includes, or null for the usual ones.
     * @param mixed      $my_tasks For My Tasks: the tasks to list (Task[]), or
     *                             true for those the user may see; their
     *                             tasks carry only assignees by default.
     *
     * @return array
     */
    public static function prepare_project( Project $item, $scope = '', $defaults = null, $my_tasks = null ) {
		$listmeta = Prefetch::get( 'project.inbox', $item->get_id(), function ( $ids ) {
			return ( new Meta_Store() )->of_projects( 'task_list', 'list-inbox', $ids );
		} );
		$listmeta = $listmeta ? $listmeta->meta_value : 0;
		// As the model's favourite accessor reads it.
		$favourite = Prefetch::get( 'project.favourite', $item->get_id(), function ( $ids ) {
			return ( new Meta_Store() )->first_of( 'project_id', $ids, [
				'meta_key'    => 'favourite_project', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- pm_meta column.
				'entity_type' => 'project',
				'entity_id'   => get_current_user_id(),
			] );
		} );

		$data = apply_filters( 'wedevs_pm_project_transformer', [
			'id'                  => (int) $item->id,
			'title'               => html_entity_decode( (string) $item->title, ENT_QUOTES, 'UTF-8' ),
			'description'         => [ 'html' => wedevs_pm_get_content( $item->description ), 'content' => $item->description ],
			'status'              => $item->status,
			'budget'              => $item->budget,
			'pay_rate'            => $item->pay_rate,
			'est_completion_date' => wedevs_pm_format_date( $item->est_completion_date ),
			'color_code'          => $item->color_code,
			'order'               => $item->order,
			'projectable_type'    => $item->projectable_type,
			'favourite'           => ! empty( $favourite ) ? (bool) $favourite->meta_value : false,
			'created_at'          => wedevs_pm_format_date( $item->created_at ),
			'updated_at'          => wedevs_pm_format_date( $item->updated_at ),
			'completed_at'        => wedevs_pm_format_date( $item->completed_at ),
			'list_inbox'          => (int) $listmeta,
		], $item );

		$defaults = null === $defaults ? [ 'creator', 'updater', 'categories', 'assignees', 'meta' ] : $defaults;

		foreach ( self::includes( 'wedevs_pm_project_transformer_default_includes', $defaults, [ 'overview_graph', 'task_lists', 'tasks', 'role_capabilities' ], $scope ) as $include ) {
			switch ( $include ) {
				case 'creator':
				case 'updater':
					$data[ $include ] = [ 'data' => Users_Controller::prepare_user( 'creator' === $include ? $item->created_by : $item->updated_by, null, $scope . $include . '.' ) ];
					break;

				case 'categories':
					$data['categories'] = [ 'data' => array_map( function ( $category ) {
						return Categories_Controller::prepare_category( $category );
					}, Prefetch::get( 'project.categories', $item->get_id(), function ( $ids ) {
						return ( new Category_Store() )->for_projects( $ids );
					}, [] ) ) ];
					break;

				case 'assignees':
					$data['assignees'] = [ 'data' => array_map( function ( $user_id ) use ( $item, $scope ) {
						return Users_Controller::prepare_user( $user_id, $item->id, $scope . 'assignees.' );
					}, self::member_ids( $item->get_id() ) ) ];
					break;

				case 'meta':
					$data['meta'] = [ 'data' => self::project_meta( $item ) ];
					break;

				case 'task_lists':
					global $wpdb;

					// Private lists stay out unless the user made them, as in the lists endpoint.
					$extra = Privacy::where_visible( 'task_list', 'id', $wpdb->prepare( 'created_by = %d', get_current_user_id() ) );

					$data['task_lists'] = [ 'data' => Task_List_Controller::prepare_lists( ( new Task_List_Store() )->query( [ 'where' => [ 'project_id' => $item->id ], 'extra' => $extra ] ), $scope . 'task_lists.' ) ];
					break;

				case 'tasks':
					$data['tasks'] = [ 'data' => null === $my_tasks ? self::project_tasks( $item, $scope . 'tasks.' ) : self::my_tasks( $item, $scope . 'tasks.', $my_tasks ) ];
					break;

				case 'overview_graph':
					$data['overview_graph'] = [ 'data' => self::overview_graph( $item ) ];
					break;

				// Opt-in: the per-role settings the server checks, so the UI can hide what a role may not do.
				case 'role_capabilities':
					$data['role_capabilities'] = wedevs_pm_pro_get_project_capabilities( $item->get_id() );
					break;
			}
		}

		return $data;
    }

    /**
     * Item counts of a project, without what the user may not see.
     *
     * @param Project $item Project.
     *
     * @return array
     */
    private static function project_meta( Project $item ) {
		return Prefetch::get( 'project.meta', $item->get_id(), function ( $ids ) {
			return self::project_counts( $ids );
		} );
    }

    /**
     * project_meta() of many projects: one grouped count per kind.
     *
     * @param int[] $ids Project ids.
     *
     * @return array Project id => counts.
     */
    private static function project_counts( array $ids ) {
		$tasks   = new Task_Store();
		// Private lists and tasks the user may not see are not counted.
		$visible = Privacy::where_visible( 'task', 'id' );
		$total   = $tasks->count_by( 'project_id', $ids, [ 'parent_id' => 0 ], $visible );
		$done    = $tasks->count_by( 'project_id', $ids, [ 'parent_id' => 0, 'status' => Task::COMPLETE ], $visible );
		$subs    = $tasks->count_by( 'project_id', $ids, [], ' AND parent_id != 0' . $visible );
		// Private discussions, milestones, files, comments and activities the user may not see are not counted.
		$private = ( new File_Store() )->private_ids_of( $ids );
		$counts  = [
			'total_task_lists'        => ( new Task_List_Store() )->count_by( 'project_id', $ids, [], Privacy::where_visible( 'task_list', 'id' ) ),
			'total_tasks'             => $total,
			'total_complete_tasks'    => $done,
			// The old query added status = 0 to the status = 1 one, so this has always been 0.
			'total_incomplete_tasks'  => [],
			'total_subtasks'          => $subs,
			'total_discussion_boards' => ( new Discussion_Board_Store() )->count_by( 'project_id', $ids, [], Discussion_Board_Controller::privacy_sql() ),
			'total_milestones'        => ( new Milestone_Store() )->count_by( 'project_id', $ids, [], Milestone_Controller::privacy_sql() ),
			'total_comments'          => ( new Comment_Store() )->count_by( 'project_id', $ids, [], " AND commentable_type != 'task_activity'" . Privacy::where_comment_visible( esc_sql( wedevs_pm_tb_prefix() . 'pm_comments' ) ) ),
			'total_files'             => ( new File_Store() )->count_by( 'project_id', $ids, [], $private ? ' AND id NOT IN (' . implode( ',', array_map( 'intval', $private ) ) . ')' : '' ),
			'total_activities'        => ( new Activity_Store() )->count_by( 'project_id', $ids, [], Privacy::where_activity_visible( esc_sql( wedevs_pm_tb_prefix() . 'pm_activities' ) ) ),
		];
		$meta    = [];

		foreach ( $ids as $id ) {
			foreach ( $counts as $key => $by_project ) {
				$meta[ $id ][ $key ] = isset( $by_project[ $id ] ) ? $by_project[ $id ] : 0;
			}
		}

		return $meta;
    }

    /**
     * A project's tasks the user may see, by id (one query for the projects of a page).
     *
     * @param int $project_id Project id.
     *
     * @return Task[]
     */
    private static function visible_tasks( $project_id ) {
		return Prefetch::get( 'project.tasks', $project_id, function ( $ids ) {
			$tasks = [];

			foreach ( ( new Task_Store() )->query( [ 'where' => [ 'project_id' => $ids ], 'extra' => Privacy::where_visible( 'task', 'id' ) ] ) as $task ) {
				$tasks[ (int) $task->project_id ][] = $task;
			}

			return $tasks;
		}, [] );
    }

    /**
     * Members of a project (Project_Store::user_ids()).
     *
     * @param int $project_id Project id.
     *
     * @return int[]
     */
    private static function member_ids( $project_id ) {
		return Prefetch::get( 'project.users', $project_id, function ( $ids ) {
			return ( new Project_Store() )->user_ids_of( $ids );
		}, [] );
    }

    /**
     * Projects as prepare_project() answers them, their inbox, favourite,
     * categories, members and counts read for all of them at once.
     *
     * @param Project[]  $projects Projects.
     * @param string     $scope    Include path of each project.
     * @param array|null $defaults See prepare_project().
     * @param array      $my_tasks For My Tasks: prepare_project()'s $my_tasks of each project, by the keys of $projects.
     *
     * @return array[]
     */
    public static function prepare_projects( array $projects, $scope = '', $defaults = null, array $my_tasks = [] ) {
		return Prefetch::run( function () use ( $projects, $scope, $defaults, $my_tasks ) {
			$ids     = array_map( function ( Project $project ) {
				return $project->get_id();
			}, $projects );
			$members = [];
			$users   = [];

			foreach ( [ 'project.inbox', 'project.favourite', 'project.categories', 'project.users', 'project.meta' ] as $group ) {
				Prefetch::want( $group, $ids );
			}

			/**
			 * Lets add-ons queue the page's project ids for their own Prefetch
			 * groups read in wedevs_pm_project_transformer.
			 *
			 * @param int[] $ids Project ids.
			 */
			do_action( 'wedevs_pm_prefetch_projects', $ids );

			foreach ( $projects as $project ) {
				array_push( $users, $project->created_by, $project->updated_by );
				$members[ $project->get_id() ] = self::member_ids( $project->get_id() );
			}

			User_Response::prime( $users );
			User_Response::prime_members( $members );

			if ( $my_tasks ) {
				$tasks = [];

				foreach ( $my_tasks as $key => $item ) {
					if ( true === $item ) {
						Prefetch::want( 'project.tasks', [ $projects[ $key ]->get_id() ] );
					}
				}

				foreach ( $my_tasks as $key => $item ) {
					$tasks = array_merge( $tasks, is_array( $item ) ? $item : self::visible_tasks( $projects[ $key ]->get_id() ) );
				}

				// The tasks of every project are then read together.
				Task_Controller::want_tasks( $tasks );
			}

			$data = [];

			foreach ( $projects as $key => $project ) {
				$data[] = self::prepare_project( $project, $scope, $defaults, isset( $my_tasks[ $key ] ) ? $my_tasks[ $key ] : null );
			}

			return $data;
		} );
    }

    /**
     * The project's tasks the user may see.
     *
     * @param Project $item  Project.
     * @param string  $scope Include path of the tasks.
     *
     * @return array
     */
    private static function project_tasks( Project $item, $scope ) {
		// Private tasks and tasks of private lists stay out, as in the tasks endpoint.
		return Task_Controller::prepare_tasks( ( new Task_Store() )->query( [ 'where' => [ 'project_id' => $item->id ], 'extra' => Privacy::where_visible( 'task', 'id' ) ] ), $scope );
    }

    /**
     * A project's tasks on My Tasks: only their assignees include by default
     * (the filter still runs on it).
     *
     * @param Project    $item  Project.
     * @param string     $scope Include path of the tasks.
     * @param Task[]|true $tasks Tasks, or true for those the user may see.
     *
     * @return array
     */
    private static function my_tasks( Project $item, $scope, $tasks ) {
		$tasks    = is_array( $tasks ) ? $tasks : self::visible_tasks( $item->get_id() );
		$defaults = function () {
			return [ 'assignees' ];
		};

		add_filter( 'wedevs_pm_task_transformer_default_includes', $defaults, PHP_INT_MIN );
		$data = Task_Controller::prepare_tasks( $tasks, $scope );
		remove_filter( 'wedevs_pm_task_transformer_default_includes', $defaults, PHP_INT_MIN );

		return $data;
    }

    /**
     * New tasks and activities of a project per day over the last month.
     *
     * @param Project $item Project.
     *
     * @return array
     */
    private static function overview_graph( Project $item ) {
		global $wpdb;

		$today     = gmdate( 'Y-m-d', strtotime( current_time( 'mysql' ) ) );
		$first_day = gmdate( 'Y-m-d', strtotime( '-1 month' ) );
		$since     = $wpdb->prepare( ' AND created_at >= %s', $first_day );
		$per_day   = function ( array $rows ) {
			$counts = [];

			foreach ( $rows as $row ) {
				$day            = gmdate( 'Y-m-d', strtotime( $row->created_at ) );
				$counts[ $day ] = isset( $counts[ $day ] ) ? $counts[ $day ] + 1 : 1;
			}

			return $counts;
		};
		$tasks      = $per_day( ( new Task_Store() )->query( [ 'where' => [ 'project_id' => $item->id ], 'extra' => $since ] ) );
		$activities = $per_day( ( new Activity_Store() )->query( [ 'where' => [ 'project_id' => $item->id ], 'extra' => $since ] ) );
		$graph_data = [];

		for ( $dt = $first_day; $dt <= $today; $dt = gmdate( 'Y-m-d', strtotime( $dt . '+1 day' ) ) ) {
			$graph_data[] = [
				'date_time'  => wedevs_pm_format_date( $dt ),
				'tasks'      => empty( $tasks[ $dt ] ) ? 0 : $tasks[ $dt ],
				'activities' => empty( $activities[ $dt ] ) ? 0 : $activities[ $dt ],
			];
		}

		return $graph_data;
    }

    /**
     * Whether the request asked to leave archived projects out of the listing.
     */
    private function excludes_archived( WP_REST_Request $request ) {
		$flag = $request->get_param( 'exclude_archived' );
		return ! empty( $flag ) && 'false' !== $flag;
    }

    private function projects_meta( array $counts, $exclude_archived = false ) {
		$total_projects = $counts['total'];

		// "All" on the Projects page no longer holds archived projects.
		if ( $exclude_archived ) {
			$total_projects -= $counts[ Project::ARCHIVED ];
		}

		$meta  = [
			'total_projects'   => $total_projects,
			'total_incomplete' => $counts[ Project::INCOMPLETE ],
			'total_complete'   => $counts[ Project::COMPLETE ],
			'total_pending'    => $counts[ Project::PENDING ],
			'total_archived'   => $counts[ Project::ARCHIVED ],
			'total_favourite'  => $counts['favourite'],
		];

		return $meta;
    }

    /**
     * The projects of a project category, or null for no (or another kind of) category.
     *
     * @param int $category Category id.
     *
     * @return int[]|null
     */
    private function category_project_ids( $category ) {
		$category = $category ? ( new Category_Store() )->read( $category ) : null;

		return $category && 'project' === $category->categorible_type ? ( new Category_Store() )->project_ids( $category->get_id() ) : null;
    }

	public function show( WP_REST_Request $request ) {
		$id 	  = intval( $this->url_param( $request, 'id' ) );
		$user_id  = get_current_user_id();
		$project  = ( new Project_Store() )->read( $id );

		if ( !$project  ) {
			return new \WP_Error( 'project', __( 'No projects found.', 'wedevs-project-manager' ), array( 'status'=> 404 ) );
		}

        $projectId_git_bit_hash = get_option('projectId_git_bit_hash_'.$project->id);
        $git_bit                = wedevs_pm_get_setting( 'git_bit', $project->id );

        // Old tokens were sha1( time . id ), derivable from created_at: replace one unless a live integration uses it.
        if ( ! $projectId_git_bit_hash || ( preg_match( '/^[0-9a-f]{40}$/', $projectId_git_bit_hash ) && ! ( is_array( $git_bit ) && isset( $git_bit['status'] ) && 'enable' === $git_bit['status'] ) ) ) {
            update_option( 'projectId_git_bit_hash_' . $project->id, wp_generate_password( 40, false ) );
        }

		$list_view = wedevs_pm_get_meta( $user_id, $id, 'list_view', 'list_view_type' );

		return [
			'data' => self::prepare_project( $project ),
			'meta' => [
				'list_view_type' => $list_view ? $list_view->to_array() : null
			],
		];
	}

	public function create_project(  $data ) {
		$project = ( new Project_Store() )->create_item( $data );
		add_option( 'projectId_git_bit_hash_' . $project->id, wp_generate_password( 40, false ) );
		// Establishing relationships
		$category_ids = isset( $data[ 'categories' ] ) ? $data[ 'categories' ]  : [];
		if ( $category_ids ) {
			( new Category_Store() )->sync( $project->id, (array) $category_ids );
		}

		$assignees = isset( $data[ 'assignees' ] ) ? $data['assignees'] : [];
		$assignees[] = [
			'user_id' => wp_get_current_user()->ID,
			'role_id' => 1, // 1 for manager
		];
		//craeate list inbox when create project
		$this->create_list_inbox($project->id);

		if ( is_array( $assignees ) ) {
			$this->assign_users( $project, $assignees );
		}
		do_action( 'wedevs_pm_project_new', $project, $data );
		$response = [
			'data'    => self::prepare_project( $project ),
			'message' => __( 'A new project has been created successfully.', 'wedevs-project-manager' ),
		];
		do_action( 'wedevs_cpm_project_new', $project->id, $project->toArray(), $data ); // will deprecated
		do_action( 'wedevs_pm_after_new_project', $response, $data );

		( new Project_Role_Relation )->set_relation_after_create_project( $response['data'] );

        return $response;
	}

	public function store( WP_REST_Request $request ) {
		// Extraction of no empty inputs and create project
		$data    = $this->extract_non_empty_values( $request );
		$project = ( new Project_Store() )->create_item( $data );
		add_option( 'projectId_git_bit_hash_' . $project->id, wp_generate_password( 40, false ) );
		// Establishing relationships
		$category_ids = map_deep( $request->get_param( 'categories' ), 'intval' );

		if ( $category_ids ) {
			( new Category_Store() )->sync( $project->id, (array) $category_ids );
		}

		$assignees = wedevs_pm_validate_assignee( $request->get_param( 'assignees' ) );

		$assignees[] = [
			'user_id' => wp_get_current_user()->ID,
			'role_id' => 1, // 1 for manager
		];
		//craeate list inbox when create project
		$this->create_list_inbox($project->id);
		if ( is_array( $assignees ) ) {
			$this->assign_users( $project, $assignees );
		}
		do_action( 'wedevs_pm_project_new', $project, $request->get_params());
		$response = [
			'data'    => self::prepare_project( $project ),
			'message' => __( 'A new project has been created successfully.', 'wedevs-project-manager' ),
		];

		do_action( 'wedevs_cpm_project_new', $project->id, $project->toArray(), $request->get_params() ); // will deprecated
		do_action( 'wedevs_pm_after_new_project', $response, $request->get_params() );

		( new Project_Role_Relation )->set_relation_after_create_project( $response['data'] );

        return $response;
	}

	public function update( WP_REST_Request $request ) {
		// Extract non empty inputs and update project
		$data    = $request->get_params();//$this->extract_non_empty_values( $request );
		$store   = new Project_Store();
		$project = $store->read( $this->url_param( $request, 'id' ) );

		// completed_at is fillable but only this method may set it (below, from the status).
		unset( $data['completed_at'] );

		$was_complete = Project::COMPLETE === (int) $project->get_prop( 'status' );

		$project = $store->update_item( $project, $data );

		// Stamp the completion date on the way into "complete" and clear it only on
		// the way back to "incomplete". Archiving keeps it, so a restore can tell a
		// finished project from an open one.
		$new_status = (int) $project->get_prop( 'status' );
		if ( Project::COMPLETE === $new_status && ! $was_complete && empty( $project->completed_at ) ) {
			$project = $store->update_item( $project, [ 'completed_at' => current_time( 'mysql' ) ] );
		} elseif ( Project::INCOMPLETE === $new_status && ! empty( $project->completed_at ) ) {
			$project = $store->update_item( $project, [ 'completed_at' => null ] );
		}

		// Establishing relationships
		$category_ids = map_deep( $request->get_param( 'categories' ), 'intval' );
		if ( $category_ids ) {
			( new Category_Store() )->sync( $project->id, (array) $category_ids );
		}

		// wedevs_pm_validate_assignee() turns a missing value into [], so without
		// this check an update that only changes the status removed every member.
		$assignees = $request->has_param( 'assignees' )
			? wedevs_pm_validate_assignee( $request->get_param( 'assignees' ) )
			: null;

		if ( is_array( $assignees ) ) {
			$roles        = new User_Role_Store();
			$previous_ids = $roles->pluck( 'user_id', [ 'project_id' => $project->id ] );

			// A member is a user the project's managers may read (email, billing address), so only
			// someone who may list the site's users adds a new one; the others keep to the members.
			if ( ! current_user_can( 'pm_list_users' ) ) {
				$members   = array_map( 'intval', $previous_ids );
				$assignees = array_values( array_filter( $assignees, function ( $assignee ) use ( $members ) {
					return in_array( $assignee['user_id'], $members, true );
				} ) );
			}

			$roles->delete_where( [ 'project_id' => $project->id ] );
			$this->assign_users( $project, $assignees );

			$kept_ids    = array_map( 'intval', wp_list_pluck( $assignees, 'user_id' ) );
			$removed_ids = array_diff( $previous_ids, $kept_ids );

			if ( ! empty( $removed_ids ) ) {
				$this->detach_project_work( $project->id, $removed_ids );
			}
		}

		do_action( 'wedevs_pm_project_update', $project, $request->get_params() );

		$response = [
			'data'    => self::prepare_project( $project ),
			'message' => __( 'A project has been updated successfully.', 'wedevs-project-manager' ),
		];
		do_action( 'wedevs_cpm_project_update', $project->id, $project->toArray(), $request->get_params() );
		do_action( 'wedevs_pm_after_update_project', $response, $request->get_params() );

		( new Project_Role_Relation )->set_relation_after_update_project( $response['data'] );

        return $response;
	}

	public function delete_projects_all() {
		$store    = new Project_Store();
		$projects = $store->query();
		foreach ($projects as  $project ) {

			do_action( 'wedevs_cpm_delete_project_prev', $project->id ); // will be deprecated
			do_action( 'wedevs_cpm_project_delete', $project, true );
			do_action( 'wedevs_pm_before_delete_project', $project, $project->id );
			// Delete related resourcess
			( new Category_Store() )->detach( $project->id );

			$tasks = new Task_Store();
	        foreach ( $tasks->query( [ 'where' => [ 'project_id' => $project->id ] ] ) as $task ) {
	            ( new File_Store() )->delete_where( [ 'fileable_type' => 'task', 'fileable_id' => $task->id ] );
	            ( new Assignee_Store() )->delete_where( [ 'task_id' => $task->id ] );
	            ( new Meta_Store() )->delete_where( [ 'entity_id' => $task->id, 'entity_type' => 'task' ] );
	        }
			$tasks->delete_where( [ 'project_id' => $project->id ] );

			$task_lists = new Task_List_Store();
			foreach ( $task_lists->query( [ 'where' => [ 'project_id' => $project->id ] ] ) as $task_list ) {
				( new Boardable_Store() )->delete_where( [ 'board_id' => $task_list->id, 'board_type' => 'task_list' ] );
		        ( new Meta_Store() )->delete_where( [ 'entity_id' => $task_list->id, 'entity_type' => 'task_list' ] );
		        ( new File_Store() )->delete_where( [ 'fileable_type' => 'task_list', 'fileable_id' => $task_list->id ] );
			}
			$task_lists->delete_where( [ 'project_id' => $project->id ] );

			( new Discussion_Board_Store() )->delete_where( [ 'project_id' => $project->id ] );
			( new Milestone_Store() )->delete_where( [ 'project_id' => $project->id ] );
			( new Comment_Store() )->delete_where( [ 'project_id' => $project->id ] );
			( new User_Role_Store() )->delete_where( [ 'project_id' => $project->id ] );
			( new File_Store() )->delete_for_project( $project->id );
			( new Settings_Store() )->delete_for_project( $project->id );
			delete_option( 'projectId_git_bit_hash_' . $project->id );
			( new Activity_Store() )->delete_where( [ 'project_id' => $project->id ] );
			( new Meta_Store() )->delete_where( [ 'project_id' => $project->id ] );
			(new Project_Role_Relation)->after_delete_project( $project->id );

			// Delete the main resource
			$store->delete( $project->id );
			do_action( 'wedevs_pm_after_delete_project', $project );
			do_action( 'wedevs_cpm_delete_project_after', $project->id );
		}
			return [
				'message' => __( 'A project has been deleted successfully.', 'wedevs-project-manager' )
			];
	}

	public function destroy( WP_REST_Request $request ) {
		$id = intval( $this->url_param( $request, 'id' ) );

		// Find the requested resource
		$store   = new Project_Store();
		$project = $store->read( $id );

		if ( ! $project ) {
			return new \WP_Error( 'project', __( 'No projects found.', 'wedevs-project-manager' ), array( 'status' => 404 ) );
		}

		do_action( 'wedevs_cpm_delete_project_prev', $id ); // will be deprecated
		do_action( 'wedevs_cpm_project_delete', $id, true );
		do_action( 'wedevs_pm_before_delete_project', $project, $request->get_params() );
		// Delete related resourcess
		( new Category_Store() )->detach( $project->id );

		$tasks = new Task_Store();
        foreach ( $tasks->query( [ 'where' => [ 'project_id' => $project->id ] ] ) as $task ) {
            ( new File_Store() )->delete_where( [ 'fileable_type' => 'task', 'fileable_id' => $task->id ] );
            ( new Assignee_Store() )->delete_where( [ 'task_id' => $task->id ] );
            ( new Meta_Store() )->delete_where( [ 'entity_id' => $task->id, 'entity_type' => 'task' ] );
        }
		$tasks->delete_where( [ 'project_id' => $project->id ] );

		$task_lists = new Task_List_Store();
		foreach ( $task_lists->query( [ 'where' => [ 'project_id' => $project->id ] ] ) as $task_list ) {
			( new Boardable_Store() )->delete_where( [ 'board_id' => $task_list->id, 'board_type' => 'task_list' ] );
	        ( new Meta_Store() )->delete_where( [ 'entity_id' => $task_list->id, 'entity_type' => 'task_list' ] );
	        ( new File_Store() )->delete_where( [ 'fileable_type' => 'task_list', 'fileable_id' => $task_list->id ] );
		}
		$task_lists->delete_where( [ 'project_id' => $project->id ] );

		( new Discussion_Board_Store() )->delete_where( [ 'project_id' => $project->id ] );
		( new Milestone_Store() )->delete_where( [ 'project_id' => $project->id ] );

		// task_lists/discussion_boards/milestones above cover three of the four
		// board types; kanboard columns share wp_pm_boards and were surviving the
		// delete as orphans. Sweep whatever is left for this project by id.
		$board_ids = self::board_ids( $id );
		if ( ! empty( $board_ids ) ) {
			( new Boardable_Store() )->delete_where( [ 'board_id' => $board_ids ] );
			( new Board_Store() )->delete_where( [ 'id' => $board_ids ] );
		}

		( new Comment_Store() )->delete_where( [ 'project_id' => $project->id ] );
		( new User_Role_Store() )->delete_where( [ 'project_id' => $project->id ] );
		( new File_Store() )->delete_for_project( $project->id );
		( new Settings_Store() )->delete_for_project( $project->id );
		delete_option( 'projectId_git_bit_hash_' . $project->id );
		( new Activity_Store() )->delete_where( [ 'project_id' => $project->id ] );
		( new Meta_Store() )->delete_where( [ 'project_id' => $project->id ] );
		(new Project_Role_Relation)->after_delete_project( $id );

		// Delete the main resource
		$store->delete( $id );
		do_action( 'wedevs_pm_after_delete_project', $project );
		do_action( 'wedevs_cpm_delete_project_after', $id );
		return [
			'message' => __( 'A project has been deleted successfully.', 'wedevs-project-manager' )
		];
	}

	/**
	 * Drop per-entity assignments for users who just lost project access.
	 * The pivot detach above only clears project membership, so a removed user
	 * stayed on their tasks, discussions and lists: the task showed an assignee
	 * who can no longer open it, and re-adding the user silently restored the
	 * old workload.
	 */
	private function detach_project_work( $project_id, array $user_ids ) {
		$user_ids = array_values( array_filter( array_map( 'intval', $user_ids ) ) );

		if ( empty( $user_ids ) ) {
			return;
		}

		( new Assignee_Store() )->delete_where( [ 'project_id' => $project_id, 'assigned_to' => $user_ids ] );

		$board_ids = self::board_ids( $project_id );

		if ( ! empty( $board_ids ) ) {
			( new Boardable_Store() )->delete_where( [
				'board_id'       => $board_ids,
				'boardable_type' => 'user',
				'boardable_id'   => $user_ids,
			] );
		}
	}

	/**
	 * Ids of every board (any type) of a project.
	 *
	 * @param int $project_id Project id.
	 *
	 * @return int[]
	 */
	private static function board_ids( $project_id ) {
		return array_map( function ( $board ) {
			return $board->get_id();
		}, ( new Board_Store() )->query( [ 'where' => [ 'project_id' => $project_id ] ] ) );
	}

	private function assign_users( Project $project, $assignees = [] ) {
		$assignees = is_array( $assignees ) ? $assignees : [];

		foreach ( $assignees as $assignee ) {
			( new User_Role_Store() )->find_or_create([
				'user_id'    => $assignee['user_id'],
				'role_id'    => $assignee['role_id'],
				'project_id' => $project->id,
			]);
		}
	}

	public function favourite_project (WP_REST_Request $request) {
        $project_id = intval( $request->get_param( 'id' ) );
        $favourite  = sanitize_text_field( $request->get_param( 'favourite' ) ) ;
        $user_id    = get_current_user_id();


        if ( $favourite == 'true' || $favourite === true ) {
            $lastFavourite = ( new Meta_Store() )->max_value( 'project', $user_id, 'favourite_project' );

            $lastFavourite = intval($lastFavourite ) + 1;

			wedevs_pm_update_meta( $user_id, $project_id, 'project', 'favourite_project', $lastFavourite );

        } else {
            wedevs_pm_update_meta( $user_id, $project_id, 'project', 'favourite_project', null );
		}

		do_action( "wedevs_pm_after_favaurite_project", $request );

		if ( $favourite == 'true' ) {
			$response = [ 'message' =>  __( "The project has been marked as favorite", 'wedevs-project-manager' ) ];
		} else {

			$response = [ 'message' =>  __( "The project has been removed from favorite", 'wedevs-project-manager' ) ];
		}

        return $response;
	}

	function create_list_inbox($project_id) {

		$metas = new Meta_Store();
		$meta  = $metas->find_or_create( [
			'entity_id'   => $project_id,
			'entity_type' => 'task_list',
			'meta_key'    => 'list-inbox', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- pm_meta column.
			'project_id'  => $project_id,
		] );

		if ( empty( $meta->meta_value ) ) {

			$list = ( new Task_List_Store() )->create_item([
				'title' => __('Inbox', 'wedevs-project-manager'),
				'description' => __('This is a system default task list. Any task without an assigned tasklist will appear here.', 'wedevs-project-manager'),
				'order' => 999999,
				'project_id' => $project_id,
			]);

			$metas->update_item( $meta, [ 'meta_value' => $list->id ] ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- pm_meta column.

		}
	}

	/**
	 * Get AI generation limits with filter hooks
	 *
	 * @return array Array of limit values
	 */
    private function get_ai_generation_limits() {
        return [
            'max_task_groups'       => apply_filters( 'wedevs_pm_ai_max_task_groups', 8 ),
            'max_tasks_per_group'   => apply_filters( 'wedevs_pm_ai_max_tasks_per_group', 8 ),
            'max_initial_tasks'     => apply_filters( 'wedevs_pm_ai_max_initial_tasks', 8 ),
            'max_task_title_length' => apply_filters( 'wedevs_pm_ai_max_task_title_length', 200 ),
        ];
    }

	/**
	 * Generate project structure using AI
	 *
	 * @param WP_REST_Request $request
	 * @return mixed
	 */
	public function ai_generate( WP_REST_Request $request ) {
		$prompt = sanitize_text_field( $request->get_param( 'prompt' ) );

		if ( empty( $prompt ) ) {
			return [
				'success' => false,
				'message' => __( 'Prompt is required.', 'wedevs-project-manager' )
			];
		}

		// Get AI settings - combine into single query for better performance
		$settings_keys = [ 'ai_provider', 'ai_model', 'ai_max_tokens', 'ai_temperature' ];
		$settings = ( new Settings_Store() )->by_keys( $settings_keys );

		$provider = isset( $settings['ai_provider'] ) ? sanitize_text_field( $settings['ai_provider']->value ) : 'openai';
		$model = isset( $settings['ai_model'] ) ? sanitize_text_field( $settings['ai_model']->value ) : 'gpt-3.5-turbo';
		$max_tokens = isset( $settings['ai_max_tokens'] ) ? intval( $settings['ai_max_tokens']->value ) : 2000;
		$temperature = isset( $settings['ai_temperature'] ) ? floatval( $settings['ai_temperature']->value ) : 0.7;

		// Get model config to enforce model-specific output token limit
		$models_config = AI_Config::get_models();
		$model_config = isset( $models_config[ $model ] ) ? $models_config[ $model ] : null;

		if ( $model_config && ! empty( $model_config['max_output_tokens'] ) ) {
			$max_tokens = min( $max_tokens, intval( $model_config['max_output_tokens'] ) );
		}

		// Enforce token limits for safety
		$max_tokens = max( self::MIN_MAX_TOKENS, min( self::MAX_MAX_TOKENS, $max_tokens ) );

		// Get API key (separate query as it's provider-specific)
		$api_key_key = 'ai_api_key_' . $provider;
		$api_key_setting = ( new Settings_Store() )->find_by_key( $api_key_key );

		if ( !$api_key_setting || empty( $api_key_setting->value ) ) {
			return [
				'success' => false,
				'message' => __( 'AI API key is not configured. Please configure it in Settings.', 'wedevs-project-manager' )
			];
		}

		$api_key = Api_Key::decrypt( $api_key_setting->value );

		if ( empty( $api_key ) ) {
			return [
				'success' => false,
				'message' => __( 'AI API key is invalid. Please check your settings.', 'wedevs-project-manager' )
			];
		}

		// Get limits with filter hooks
		$limits = $this->get_ai_generation_limits();
		$max_task_groups = $limits['max_task_groups'];
		$max_tasks_per_group = $limits['max_tasks_per_group'];
		$max_initial_tasks = $limits['max_initial_tasks'];
		$max_task_title_length = $limits['max_task_title_length'];

		// Prepare AI prompt
		$ai_prompt = "Based on the following project description, generate a structured project plan with:\n";
		$ai_prompt .= "1. A project title\n";
		$ai_prompt .= "2. Initial tasks (tasks without a group) - Maximum {$max_initial_tasks} tasks\n";
		$ai_prompt .= "3. Task groups with tasks under each group - Maximum {$max_task_groups} groups, {$max_tasks_per_group} tasks per group\n\n";
		$ai_prompt .= "IMPORTANT LIMITS:\n";
		$ai_prompt .= "- Maximum {$max_initial_tasks} initial tasks (tasks without a group)\n";
		$ai_prompt .= "- Maximum {$max_task_groups} task groups\n";
		$ai_prompt .= "- Maximum {$max_tasks_per_group} tasks per task group\n";
		$ai_prompt .= "- Keep task titles concise (under {$max_task_title_length} characters)\n\n";
		$ai_prompt .= "CRITICAL: NO DUPLICATE TASKS\n";
		$ai_prompt .= "- Each task title must be unique across the entire project\n";
		$ai_prompt .= "- Do not repeat the same task title in initial tasks\n";
		$ai_prompt .= "- Do not repeat the same task title within a task group\n";
		$ai_prompt .= "- Do not use the same task title in both initial tasks and task groups\n";
		$ai_prompt .= "- Task titles are compared case-insensitively (e.g., 'Task Name' and 'task name' are considered duplicates)\n\n";
		$ai_prompt .= "Project description: " . $prompt . "\n\n";
		$ai_prompt .= "TOKEN LIMIT WARNING:\n";
		$ai_prompt .= "- Your response is limited to {$max_tokens} tokens (max_tokens parameter)\n";
		$ai_prompt .= "- You MUST stay within this limit and return COMPLETE, valid JSON\n";
		$ai_prompt .= "- If you cannot fit all tasks within the limit, prioritize and reduce the number of tasks/groups\n";
		$ai_prompt .= "- NEVER return incomplete or truncated JSON - it's better to return fewer complete tasks than many incomplete ones\n\n";
		$ai_prompt .= "CRITICAL JSON FORMATTING RULES:\n";
		$ai_prompt .= "- Return ONLY valid, complete JSON - no markdown, no code blocks, no explanations\n";
		$ai_prompt .= "- ALWAYS use DOUBLE QUOTES (\") for all JSON strings - NEVER use single quotes (')\n";
		$ai_prompt .= "- Each string must start with ONE double quote and end with ONE double quote\n";
		$ai_prompt .= "- Example of CORRECT formatting: {\"title\": \"Task Name\"}\n";
		$ai_prompt .= "- Example of WRONG formatting: {'title': 'Task Name'} or {\"title\": \"Task Name\"\"}\n";
		$ai_prompt .= "- The JSON must be complete and properly closed (all brackets and braces must match)\n";
		$ai_prompt .= "- Do not truncate or cut off any strings - ensure all task titles are complete\n";
		$ai_prompt .= "- The response must be parseable by standard JSON parsers\n\n";
		$ai_prompt .= "Return ONLY a valid JSON object with this exact structure:\n";
		$ai_prompt .= "{\n";
		$ai_prompt .= "  \"title\": \"Project Name\",\n";
		$ai_prompt .= "  \"description\": \"Project description\",\n";
		$ai_prompt .= "  \"tasks\": [{\"title\": \"Initial Task 1\"}, {\"title\": \"Initial Task 2\"}],\n";
		$ai_prompt .= "  \"task_groups\": [{\n";
		$ai_prompt .= "    \"title\": \"Group Name\",\n";
		$ai_prompt .= "    \"tasks\": [{\"title\": \"Group Task 1\"}, {\"title\": \"Group Task 2\"}]\n";
		$ai_prompt .= "  }]\n";
		$ai_prompt .= "}\n\n";
		$ai_prompt .= "FINAL CHECK: Before responding, verify that:\n";
		$ai_prompt .= "1. All strings use double quotes (\") not single quotes (')\n";
		$ai_prompt .= "2. No string has double closing quotes (\"\" at the end)\n";
		$ai_prompt .= "3. All brackets and braces are properly closed\n";
		$ai_prompt .= "4. The JSON is complete and not truncated";

		// Call AI API based on provider
		$result = $this->call_ai_api( $provider, $api_key, $model, $max_tokens, $temperature, $ai_prompt );

		if ( !$result['success'] ) {
			return [
				'success' => false,
				'message' => $result['message']
			];
		}

		// Parse and return the generated structure
		return [
			'success' => true,
			'data' => $result['data']
		];
	}

	/**
	 * Call AI API
	 *
	 * @param string $provider
	 * @param string $api_key
	 * @param string $model
	 * @param int $max_tokens
	 * @param float $temperature
	 * @param string $prompt
	 * @return array
	 */
	private function call_ai_api( $provider, $api_key, $model, $max_tokens, $temperature, $prompt ) {
		$provider = strtolower( sanitize_text_field( $provider ) );
		$allowed_providers = array_keys( AI_Config::get_providers() );

		if ( !in_array( $provider, $allowed_providers, true ) ) {
			return [
				'success' => false,
				'message' => __( 'Invalid AI provider.', 'wedevs-project-manager' )
			];
		}

		// Get provider config
		$providers_config = AI_Config::get_providers();
		$provider_config = $providers_config[ $provider ];

		// Get model config
		$models_config = AI_Config::get_models();
		$model_config = isset( $models_config[ $model ] ) ? $models_config[ $model ] : null;

		// If model not found, cache may have expired — refresh and retry
		if ( !$model_config ) {
			\WeDevs\PM\Settings\AI\Config::update_all_models();
			$models_config = AI_Config::get_models();
			$model_config = isset( $models_config[ $model ] ) ? $models_config[ $model ] : null;
		}

		// Validate model exists
		if ( !$model_config ) {
			return [
				'success' => false,
				// translators: %s: model name
				'message' => sprintf( __( 'Model "%s" is not available. Please select a valid model from settings.', 'wedevs-project-manager' ), $model )
			];
		}

		// Prepare request based on provider
		if ( $provider === 'openai' ) {
			$url = $provider_config['endpoint'];

			// Check if model supports temperature
			$supports_temperature = $this->model_supports_temperature( $model, $model_config );

			$body = [
				'model' => $model,
				'messages' => [
					[
						'role' => 'user',
						'content' => $prompt
					]
				],
				'max_tokens' => $max_tokens
			];

			// Only add temperature if model supports it
			if ( $supports_temperature ) {
				$body['temperature'] = $temperature;
			}

            $args = [
                'method'    => 'POST',
                'timeout'   => self::TIMEOUT_DURATION,
                'sslverify' => true,
                'headers'   => [
                    'Authorization' => 'Bearer ' . $api_key,
                    'Content-Type'  => 'application/json',
                ],
                'body'      => json_encode( $body ),
            ];
		} elseif ( $provider === 'anthropic' ) {
			$url = $provider_config['endpoint'];

			// Check if model supports temperature
			$supports_temperature = $this->model_supports_temperature( $model, $model_config );

			$body = [
				'model' => $model,
				'messages' => [
					[
						'role' => 'user',
						'content' => $prompt
					]
				],
				'max_tokens' => $max_tokens
			];

			// Only add temperature if model supports it
			if ( $supports_temperature ) {
				$body['temperature'] = $temperature;
			}

            $args = [
                'method'    => 'POST',
                'timeout'   => self::TIMEOUT_DURATION,
                'sslverify' => true,
                'headers'   => [
                    'x-api-key'         => $api_key,
                    'anthropic-version' => '2023-06-01',
                    'Content-Type'      => 'application/json',
                ],
                'body'      => json_encode( $body ),
            ];
		} else { // google
			// For Google, use model_path if available, otherwise use model_id
			$google_model = isset( $model_config['model_path'] ) && !empty( $model_config['model_path'] )
				? $model_config['model_path']
				: $model;

			// Remove 'models/' prefix if present (endpoint already includes it)
			if ( strpos( $google_model, 'models/' ) === 0 ) {
				$google_model = substr( $google_model, 7 );
			}

			$url = str_replace( '{model}', $google_model, $provider_config['endpoint'] ) . '?key=' . urlencode( $api_key );

			// Check if model supports temperature
			$supports_temperature = $this->model_supports_temperature( $model, $model_config );

			// Check if model supports JSON mode
			$supports_json_mode = isset( $model_config['supports_json_mode'] ) && $model_config['supports_json_mode'];

			$generationConfig = [
				'maxOutputTokens' => $max_tokens
			];

			// Only add temperature if model supports it
			if ( $supports_temperature ) {
				$generationConfig['temperature'] = $temperature;
			}

			// Enable JSON mode if supported (forces structured JSON output)
			if ( $supports_json_mode ) {
				$generationConfig['responseMimeType'] = 'application/json';
			}

			$body = [
				'contents' => [
					[
						'parts' => [
							[
								'text' => $prompt
							]
						]
					]
				],
				'generationConfig' => $generationConfig
			];

            $args = [
                'method'    => 'POST',
                'timeout'   => self::TIMEOUT_DURATION,
                'sslverify' => true,
                'headers'   => [
                    'Content-Type' => 'application/json',
                ],
                'body'      => json_encode( $body ),
            ];
		}

		$response = wp_remote_request( $url, $args );

		if ( is_wp_error( $response ) ) {
			$error_msg = $response->get_error_message();
			return [
				'success' => false,
				// translators: %s: error message
				'message' => sprintf( __( 'AI API error: %s', 'wedevs-project-manager' ), esc_html( $error_msg ) )
			];
		}

		$response_code = wp_remote_retrieve_response_code( $response );
		$response_body = wp_remote_retrieve_body( $response );
		$response_data = json_decode( $response_body, true );

		if ( $response_code !== 200 ) {
			$error_message = __( 'AI API request failed.', 'wedevs-project-manager' );

			// Try to extract detailed error message from response
			if ( isset( $response_data['error']['message'] ) ) {
				$error_message = sanitize_text_field( $response_data['error']['message'] );
			} elseif ( isset( $response_data['error'] ) && is_string( $response_data['error'] ) ) {
				$error_message = sanitize_text_field( $response_data['error'] );
			} elseif ( isset( $response_data['message'] ) ) {
				$error_message = sanitize_text_field( $response_data['message'] );
			} elseif ( isset( $response_data['error']['code'] ) ) {
				$error_message = sprintf(
					// translators: %s: error code
					__( 'AI API error (Code: %s)', 'wedevs-project-manager' ),
					sanitize_text_field( $response_data['error']['code'] )
				);
			} else {
				$error_message = sprintf(
					// translators: %d: HTTP status code
					__( 'AI API request failed with status code: %d', 'wedevs-project-manager' ),
					$response_code
				);
			}

			return [
				'success' => false,
				'message' => $error_message
			];
		}

		// Extract content from response
		$content = '';
		if ( $provider === 'openai' ) {
			if ( isset( $response_data['choices'][0]['message']['content'] ) ) {
				$content = $response_data['choices'][0]['message']['content'];
			} elseif ( isset( $response_data['choices'][0]['text'] ) ) {
				// Fallback for older OpenAI API format
				$content = $response_data['choices'][0]['text'];
			}
		} elseif ( $provider === 'anthropic' ) {
			// Anthropic API returns content as an array of content blocks
			if ( isset( $response_data['content'] ) && is_array( $response_data['content'] ) ) {
				// Loop through content blocks to find text
				foreach ( $response_data['content'] as $content_block ) {
					if ( isset( $content_block['type'] ) && $content_block['type'] === 'text' && isset( $content_block['text'] ) ) {
						$content = $content_block['text'];
						break;
					} elseif ( isset( $content_block['text'] ) ) {
						// Fallback: if no type field, assume it's text
						$content = $content_block['text'];
						break;
					}
				}
			}
		} else { // google
			// Check for finish reason first (Google Gemini specific)
			if ( isset( $response_data['candidates'][0]['finishReason'] ) ) {
				$finish_reason = $response_data['candidates'][0]['finishReason'];

				if ( $finish_reason === 'MAX_TOKENS' ) {
					// Response was truncated due to token limit
					$usage_metadata = isset( $response_data['usageMetadata'] ) ? $response_data['usageMetadata'] : [];
					$total_tokens = isset( $usage_metadata['totalTokenCount'] ) ? $usage_metadata['totalTokenCount'] : 0;
					$thoughts_tokens = isset( $usage_metadata['thoughtsTokenCount'] ) ? $usage_metadata['thoughtsTokenCount'] : 0;
					$candidates_tokens = isset( $usage_metadata['candidatesTokenCount'] ) ? $usage_metadata['candidatesTokenCount'] : 0;

					// Try to extract content even if truncated - it might still be parseable
					// We'll attempt to parse it and if it fails, show the error
					$truncated_content = '';
					if ( isset( $response_data['candidates'][0]['content']['parts'][0]['text'] ) ) {
						$truncated_content = $response_data['candidates'][0]['content']['parts'][0]['text'];
					} elseif ( isset( $response_data['candidates'][0]['content']['parts'] ) && is_array( $response_data['candidates'][0]['content']['parts'] ) ) {
						foreach ( $response_data['candidates'][0]['content']['parts'] as $part ) {
							if ( isset( $part['text'] ) ) {
								$truncated_content = $part['text'];
								break;
							}
						}
					}

					// If we have content, try to use it (will be cleaned and parsed later)
					// Otherwise, show error with recommendation
					if ( empty( $truncated_content ) ) {
						// Calculate recommended tokens: thoughts tokens + desired response tokens + buffer
						$recommended_tokens = max( 5000, $thoughts_tokens + 2000 + 500 );

						$error_message = sprintf(
							// translators: %1$d: total tokens used, %2$d: thoughts tokens, %3$d: response tokens, %4$d: recommended tokens
							__( 'Response was truncated due to token limit. Used %1$d tokens total (%2$d for internal reasoning, %3$d for response). This model requires higher token limits. Recommended: at least %4$d tokens for complete responses.', 'wedevs-project-manager' ),
							$total_tokens,
							$thoughts_tokens,
							$candidates_tokens,
							$recommended_tokens
						);

						return [
							'success' => false,
							'message' => $error_message
						];
					} else {
						// We have truncated content - try to parse it
						$content = $truncated_content;
					}
				} elseif ( $finish_reason === 'SAFETY' ) {
					return [
						'success' => false,
						'message' => __( 'Response was blocked due to safety filters. Please try a different project description.', 'wedevs-project-manager' )
					];
				} elseif ( $finish_reason === 'RECITATION' ) {
					return [
						'success' => false,
						'message' => __( 'Response was blocked due to recitation filters. Please try a different project description.', 'wedevs-project-manager' )
					];
				}
			}

			// Extract content from Google response
			if ( isset( $response_data['candidates'][0]['content']['parts'][0]['text'] ) ) {
				$content = $response_data['candidates'][0]['content']['parts'][0]['text'];
			} elseif ( isset( $response_data['candidates'][0]['content']['parts'] ) && is_array( $response_data['candidates'][0]['content']['parts'] ) ) {
				// Loop through parts to find text
				foreach ( $response_data['candidates'][0]['content']['parts'] as $part ) {
					if ( isset( $part['text'] ) ) {
						$content = $part['text'];
						break;
					}
				}
			} elseif ( isset( $response_data['candidates'][0]['output'] ) ) {
				// Fallback for different Google API format
				$content = $response_data['candidates'][0]['output'];
			}
		}

		if ( empty( $content ) ) {
			// Try to provide a more helpful error message
			$error_message = __( 'No content received from AI. The API response may have an unexpected structure.', 'wedevs-project-manager' );

			// Check if there's an error in the response
			if ( isset( $response_data['error'] ) ) {
				if ( isset( $response_data['error']['message'] ) ) {
					$error_message = sprintf(
						// translators: %s: error message
						__( 'AI API error: %s', 'wedevs-project-manager' ),
						sanitize_text_field( $response_data['error']['message'] )
					);
				} elseif ( isset( $response_data['error']['type'] ) ) {
					$error_message = sprintf(
						// translators: %s: error message
						__( 'AI API error: %s', 'wedevs-project-manager' ),
						sanitize_text_field( $response_data['error']['type'] )
					);
				}
			}

			return [
				'success' => false,
				'message' => $error_message
			];
		}

		// Repair and normalize malformed JSON from AI responses
		$content = $this->repair_incomplete_json( $content );

		// Try parsing with JSON_INVALID_UTF8_IGNORE flag if available
		if ( defined( 'JSON_INVALID_UTF8_IGNORE' ) ) {
			$parsed_data = json_decode( $content, true, 512, JSON_INVALID_UTF8_IGNORE );
		} else {
			$parsed_data = json_decode( $content, true );
		}

		if ( json_last_error() !== JSON_ERROR_NONE || !is_array( $parsed_data ) ) {
			$json_error = json_last_error_msg();

			return [
				'success' => false,
				'message' => __( 'The AI response exceeds the token limit. Please try increasing the "Max Tokens" setting in AI Settings and try again.', 'wedevs-project-manager' )
			];
		}

		// Get limits with filter hooks (same as used in prompt generation)
		$limits = $this->get_ai_generation_limits();
		$max_task_groups = $limits['max_task_groups'];
		$max_tasks_per_group = $limits['max_tasks_per_group'];
		$max_initial_tasks = $limits['max_initial_tasks'];
		$max_task_title_length = $limits['max_task_title_length'];

		// Ensure required structure
		$result = [
			'title' => isset( $parsed_data['title'] ) ? sanitize_text_field( $parsed_data['title'] ) : '',
			'description' => isset( $parsed_data['description'] ) ? sanitize_textarea_field( $parsed_data['description'] ) : '',
			'tasks' => [],
			'task_groups' => []
		];

		// Process initial tasks (limit to max_initial_tasks)
		if ( isset( $parsed_data['tasks'] ) && is_array( $parsed_data['tasks'] ) ) {
			$task_count = 0;
			foreach ( $parsed_data['tasks'] as $task ) {
				if ( $task_count >= $max_initial_tasks ) {
					break; // Stop if limit reached
				}
				if ( isset( $task['title'] ) && !empty( $task['title'] ) ) {
					$task_title = sanitize_text_field( $task['title'] );
					// Truncate if exceeds character limit
					if ( strlen( $task_title ) > $max_task_title_length ) {
						$task_title = substr( $task_title, 0, $max_task_title_length );
					}
					$result['tasks'][] = [
						'title' => $task_title
					];
					$task_count++;
				}
			}
		}

		// Process task groups (limit to max_task_groups)
		if ( isset( $parsed_data['task_groups'] ) && is_array( $parsed_data['task_groups'] ) ) {
			$group_count = 0;
			foreach ( $parsed_data['task_groups'] as $group ) {
				if ( $group_count >= $max_task_groups ) {
					break; // Stop if limit reached
				}
				if ( isset( $group['title'] ) && !empty( $group['title'] ) ) {
					$group_data = [
						'title' => sanitize_text_field( $group['title'] ),
						'tasks' => []
					];

					// Process tasks in group (limit to max_tasks_per_group)
					if ( isset( $group['tasks'] ) && is_array( $group['tasks'] ) ) {
						$task_count = 0;
						foreach ( $group['tasks'] as $task ) {
							if ( $task_count >= $max_tasks_per_group ) {
								break; // Stop if limit reached
							}
							if ( isset( $task['title'] ) && !empty( $task['title'] ) ) {
								$task_title = sanitize_text_field( $task['title'] );
								// Truncate if exceeds character limit
								if ( strlen( $task_title ) > $max_task_title_length ) {
									$task_title = substr( $task_title, 0, $max_task_title_length );
								}
								$group_data['tasks'][] = [
									'title' => $task_title
								];
								$task_count++;
							}
						}
					}

					$result['task_groups'][] = $group_data;
					$group_count++;
				}
			}
		}

		return [
			'success' => true,
			'data' => $result
		];
	}

	/**
	 * Check if a model supports temperature parameter
	 *
	 * @param string $model Model ID
	 * @param array|null $model_config Model configuration array
	 * @return bool True if model supports temperature, false otherwise
	 */
	private function model_supports_temperature( $model, $model_config ) {
		if ( !isset( $model_config['supports_custom_temperature'] ) || !$model_config['supports_custom_temperature'] ) {
			return false;
		}

		// Additional safety check: exclude temperature for known models that don't support it
		// even if config says they do (handles edge cases)
		// Models that don't support temperature:
		// - o1 models (reasoning models)
		// - search-api models (search API models)
		// - Any model with "search" in the name
		if ( strpos( $model, 'o1' ) === 0 ||
			 strpos( $model, 'search' ) !== false ||
			 strpos( $model, 'search-api' ) !== false ) {
			return false;
		}

		return true;
	}

	/**
	 * Repair and normalize malformed JSON from AI responses
	 *
	 * Handles common JSON issues:
	 * - Mixed quotes: {'title': 'value'} or {"title": 'value'}
	 * - Double closing quotes: "value""
	 * - Mismatched quotes: 'value" or "value'
	 * - Control characters from truncation
	 * - Incomplete JSON structures
	 *
	 * @param string $content Raw content from AI API
	 * @return string Cleaned and normalized JSON string
	 */
	private function repair_incomplete_json( $content ) {
		// Validate input size to prevent regex DoS attacks
		if ( strlen( $content ) > self::MAX_JSON_CONTENT_SIZE ) {
			return $content; // Return as-is if too large, let json_decode handle the error
		}

		// Extract JSON from response (handle markdown code blocks)
		$content = trim( $content );
		if ( preg_match( '/```json\s*(.*?)\s*```/s', $content, $matches ) ) {
			$content = $matches[1];
		} elseif ( preg_match( '/```\s*(.*?)\s*```/s', $content, $matches ) ) {
			$content = $matches[1];
		}

		// Try to extract JSON object if content contains it
		if ( preg_match( '/\{[\s\S]*\}/', $content, $json_matches ) ) {
			$content = $json_matches[0];
		}

		// Step 1: Remove control characters that cause JSON parsing errors
		$content = preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $content );

		// Step 2: Fix mixed quotes - Convert single quotes to double quotes in JSON string values
		// Pattern 1: {"key": 'value'} -> {"key": "value"}
		$content = preg_replace_callback(
			'/([{,]\s*"[^"]+"\s*:\s*)\'([^\']*?)\'/',
			function( $matches ) {
				// Escape any double quotes inside the single-quoted string
				$value = str_replace( '"', '\\"', $matches[2] );
				return $matches[1] . '"' . $value . '"';
			},
			$content
		);

		// Pattern 2: {'key': 'value'} -> {"key": "value"} (single-quoted keys)
		$content = preg_replace( '/([{,]\s*)\'([^\']+?)\'(\s*:)/', '$1"$2"$3', $content );

		// Pattern 3: Fix mismatched quotes like 'value" or "value'
		$content = preg_replace( '/:\s*\'([^"\']*?)"/', ': "$1"', $content );
		$content = preg_replace( '/:\s*"([^"\']*?)\'/', ': "$1"', $content );

		// Step 3: Fix double/triple quotes at end of strings
		$content = preg_replace( '/""([,}\]\s])/', '"$1', $content );
		$content = preg_replace( '/""$/', '"', $content );
		$content = preg_replace( '/"{3,}/', '"', $content );

		// Try to fix incomplete JSON by finding the last complete structure
		$open_braces = substr_count( $content, '{' ) - substr_count( $content, '}' );
		$open_brackets = substr_count( $content, '[' ) - substr_count( $content, ']' );

		// Check for incomplete strings (unclosed quotes)
		$quote_count = substr_count( $content, '"' );
		$has_incomplete_string = ( $quote_count % 2 !== 0 );

		// If structures are unbalanced or strings are incomplete, find where to truncate
		if ( $open_braces > 0 || $open_brackets > 0 || $has_incomplete_string ) {
			// Find the last position before any incomplete content
			// Look for the last complete object/array structure
			$last_brace = strrpos( $content, '}' );
			$last_bracket = strrpos( $content, ']' );

			// Also check for incomplete strings - find last complete string
			$last_complete_quote = -1;
			if ( $has_incomplete_string ) {
				// Find pairs of quotes working backwards
				$quote_positions = [];
				$content_length = strlen( $content );
				for ( $i = $content_length - 1; $i >= 0; $i-- ) {
					if ( $content[$i] === '"' && ( $i === 0 || $content[$i-1] !== '\\' ) ) {
						$quote_positions[] = $i;
					}
				}
				// If we have an odd number, find the last complete pair
				if ( count( $quote_positions ) > 0 && count( $quote_positions ) % 2 === 1 ) {
					// Remove the last (incomplete) quote
					array_shift( $quote_positions );
				}
				if ( count( $quote_positions ) > 0 ) {
					$last_complete_quote = $quote_positions[0];
				}
			}

			// Determine the best truncation point
			$truncate_at = -1;
			$candidates = array_filter( [ $last_brace, $last_bracket, $last_complete_quote ] );
			if ( !empty( $candidates ) ) {
				$truncate_at = max( $candidates );
			}

			if ( $truncate_at >= 0 ) {
				// Truncate to the last complete structure
				$content = substr( $content, 0, $truncate_at + 1 );

				// If we truncated at a quote, we need to close the string and structure
				if ( $truncate_at === $last_complete_quote ) {
					$content = rtrim( $content, '"' );
					// Find what structure this string was in and close it
					$before_string = substr( $content, 0, strrpos( $content, '"' ) );
					$last_colon = strrpos( $before_string, ':' );
					if ( $last_colon !== false ) {
						// This was a string value, close it and the structure
						$content = rtrim( $content ) . '"}';
					}
				}

				// Close any remaining open structures
				// Recalculate after truncation
				$remaining_open_brackets = substr_count( $content, '[' ) - substr_count( $content, ']' );
				$remaining_open_braces = substr_count( $content, '{' ) - substr_count( $content, '}' );

				for ( $i = 0; $i < $remaining_open_brackets; $i++ ) {
					$content = rtrim( $content ) . ']';
				}
				for ( $i = 0; $i < $remaining_open_braces; $i++ ) {
					$content = rtrim( $content ) . '}';
				}
			}
		}

		return $content;
	}

}
