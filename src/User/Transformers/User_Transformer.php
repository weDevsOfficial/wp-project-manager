<?php

namespace WeDevs\PM\User\Transformers;

use League\Fractal\TransformerAbstract;

use WeDevs\PM\User\Models\User;
use WeDevs\PM\User\Models\User_Role;


use WeDevs\PM\My_Task\Transformers\Project_Transformer;
use WeDevs\PM\Role\DataStore\Role_Store;
use WeDevs\PM\Role\REST\Roles_Controller;
use WeDevs\PM\Task\Models\Task;
use WeDevs\PM\Task\Controllers\Task_Controller;
use WeDevs\PM\Activity\Controllers\Activity_Controller;
use WeDevs\PM\Activity\DataStore\Activity_Store;
use WeDevs\PM\Common\DataStore\Assignee_Store;
use WeDevs\PM\REST\RestController;
use WeDevs\PM\Common\Privacy;
use Carbon\Carbon;
use WeDevs\PM\User\Helper\Avatar;
use WeDevs\PM\Core\Router\WP_Router;

class User_Transformer extends TransformerAbstract {
    /**
     * List of resources to automatically include
     *
     * @var array
     */
    protected $defaultIncludes = [
        'roles'
    ];

    /**
     * List of resources possible to include
     *
     * @var array
     */

    protected $availableIncludes = [
        'tasks', 'projects', 'activities', 'graph', 'meta'
    ];

    protected $project_id = null;

    public function __construct( $project_id = null )
    {

        if ( !$project_id ) {
            $request_uri = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ): '';
            $project_uri = preg_match_all('/projects\/[0-9]+/', $request_uri, $matches, PREG_SET_ORDER);

            if ( !empty( $matches ) ) {
                $this->project_id = (int) str_replace('projects/', '', $matches[0][0]);
            } else {
                $this->project_id = null;
            }

        } else {
            $this->project_id = $project_id;

        }
    }

    public function transform( $user ) {
        if (!$user) {
            return [];
        }

        $data = [
            'id'                => (int) $user->ID,
            'username'          => $user->user_login,
            'nicename'          => $user->user_nicename,
            'email'             => $user->user_email,
            'profile_url'       => $user->user_url,
            'display_name'      => $user->display_name ?: $user->user_login ?: $user->user_email,
            'manage_capability' => (int) wedevs_pm_has_manage_capability($user->ID),
            'create_capability' => (int) wedevs_pm_has_project_create_capability($user->ID),
            'avatar_url'        => Avatar::get_url( $user->ID ),
            'github' => get_user_meta($user->ID,'github' ,true),
            'bitbucket' => get_user_meta($user->ID,'bitbucket', true)
        ];

        if ( $user->pivot && $user->pivot->assigned_at ) {
            $data['completed_at'] = wedevs_pm_format_date( $user->pivot->completed_at );
            $data['started_at'] = wedevs_pm_format_date( $user->pivot->started_at );
            $data['assigned_at'] = wedevs_pm_format_date( $user->pivot->assigned_at );
            $data['status'] = (int) $user->pivot->status;
        }

        return $data;
    }

        /**
     * Getter for defaultIncludes.
     *
     * @return array
     */
    public function getDefaultIncludes() {
        return apply_filters( "wedevs_pm_user_transformer_default_includes", $this->defaultIncludes );
    }

    public function includeRoles( $user ) {
        if (!$user) {
            return null;
        }


        //pmpr( $request_uri ); die();
        $project_id = $this->project_id;
        $roles = [];

        foreach ( ( new Role_Store() )->for_user( $user->ID ) as $role ) {
            if ( ! $project_id ) {
                $roles += [ $role->get_id() => $role ];
            } elseif ( $role->pivot_project_id == $project_id ) {
                $roles[] = $role;
            }
        }

        return $this->collection( array_values( $roles ), [ Roles_Controller::class, 'prepare_role' ] );
    }

    public function includeMeta ( User $user ) {
        return $this->item ('', function () use ( $user ) {
            $today = gmdate( 'Y-m-d', strtotime( current_time( 'mysql' ) ) );

            $project_ids = User_Role::where( 'user_id', $user->ID )->get(['project_id'])->toArray();
            $project_ids = wp_list_pluck( $project_ids, 'project_id' );

            $tasks = self::assigned_tasks( $user->ID, self::on_board_sql() . self::in_projects_sql( $project_ids ) . ' AND t.parent_id = 0' . ( wedevs_pm_has_manage_capability() ? '' : self::not_private_sql() ) );

            $incomplete = array_filter( $tasks, function ( $item ) {
                return 'incomplete' == $item->status;
            } );

            $total_current_tasks = array_filter( $incomplete, function( $item ) use ( $today ) {
                if ( empty( $item->due_date ) ) {
                    return true;
                }
                return gmdate( 'Y-m-d', strtotime( $item->due_date ) ) >=  $today;
            });

            $total_outstanding_tasks = array_filter( $incomplete, function( $item ) use ( $today ) {
                if ( ! empty( $item->due_date ) ) {
                    return gmdate( 'Y-m-d', strtotime( $item->due_date ) ) <  $today;
                }
            });

            $request  = WP_Router::$request;
            $start_at = $request ? ( $request->get_param( 'start_at' ) ?? false ) : false;
            $due_date = $request ? ( $request->get_param( 'due_date' ) ?? false ) : false;

            if ( ! empty( $start_at ) && ! empty( $due_date ) ) {
                
                $total_current_tasks = array_filter( $incomplete, function( $item ) use ( $start_at, $due_date ) {
                        
                    $today         = gmdate( 'Y-m-d', strtotime( current_time('mysql') ) );
                    $item_start_at = empty( $item->start_at ) ? gmdate( 'Y-m-d', strtotime( $item->created_at ) ) : gmdate( 'Y-m-d', strtotime( $item->start_at ) );
                    $item_due_date = empty( $item->due_date ) ? '' : gmdate( 'Y-m-d', strtotime( $item->due_date ) );
    
                    if ( 
                        $today <= $item_due_date 
                            && 
                        $item_start_at >= $start_at 
                            && 
                        $item_due_date <= $due_date 
                    ) {
                        return true;
                    } else if ( $item_start_at >= $start_at && empty( $item_due_date ) ) {
                        return true;
                    }

                });

                $total_outstanding_tasks = array_filter( $incomplete, function( $item ) use ( $start_at, $due_date ) {

                    $today         = gmdate( 'Y-m-d', strtotime( current_time('mysql') ) );
                    $item_due_date = empty( $item->due_date ) ? '' : gmdate( 'Y-m-d', strtotime( $item->due_date ) );
                    $item_start_at = empty( $item->start_at ) ? gmdate( 'Y-m-d', strtotime( $item->created_at ) ) : gmdate( 'Y-m-d', strtotime( $item->start_at ) );
    
                    if ( 
                        !empty( $item_due_date )
                            &&
                        $today > $item_due_date 
                            && 
                        $item_start_at >= $start_at 
                            && 
                        $item_due_date <= $due_date 
                    ) {
                        return true;
                    } 

                });

                $total_complete_tasks = array_filter( $tasks, function( $item ) use ( $start_at, $due_date ) {
                    if ( 'complete' != $item->status ) {
                        return false;
                    }

                    $item_due_date = empty( $item->due_date ) ? '' : gmdate( 'Y-m-d', strtotime( $item->due_date ) );
                    $item_start_at = empty( $item->start_at ) ? gmdate( 'Y-m-d', strtotime( $item->created_at ) ) : gmdate( 'Y-m-d', strtotime( $item->start_at ) );
    
                    if ( 
                        $item_start_at >= $start_at 
                            && 
                        $item_due_date <= $due_date 
                    ) {
                        return true;
                    } 

                });

                $total_complete_tasks = count( $total_complete_tasks );
                $total_activity = count( array_filter( ( new Activity_Store() )->query( [ 'where' => [ 'actor_id' => $user->ID ] ] ), function ( $activity ) use ( $start_at, $due_date ) {
                    // Compared in PHP as the loaded collection's where() did.
                    return $activity->created_at >= $start_at && $activity->created_at <= $due_date;
                } ) );
            } else {
                $total_complete_tasks = count( array_filter( $tasks, function ( $item ) {
                    return 'complete' == $item->status;
                } ) );
                $total_activity = ( new Activity_Store() )->count( [ 'where' => [ 'actor_id' => $user->ID ] ] );
            }

            return [
                'total_project'           => $user->projects()->count(),
                'total_task'              => count( $tasks ),
                'total_complete_tasks'    => $total_complete_tasks,
                'total_current_tasks'     => count( $total_current_tasks ),
                'total_outstanding_tasks' => count( $total_outstanding_tasks ),
                'total_activity'          => $total_activity
            ];
        } );
    }

    public function includeTasks( User $item ) {
        $project_ids = User_Role::where( 'user_id', $item->ID)->get(['project_id'])->toArray();
        $project_ids = self::visible_project_ids( wp_list_pluck( $project_ids, 'project_id' ) );

        $tasks = self::assigned_tasks( $item->ID, self::in_projects_sql( $project_ids ) . ' AND t.parent_id = 0' . ( wedevs_pm_has_manage_capability() ? '' : self::not_private_sql() ) . self::visible_tasks_sql() );

        // Read through the assignee link, which has no order: every task read order 0.
        $orders = array_fill_keys( array_map( function ( $task ) {
            return $task->get_id();
        }, $tasks ), 0 );

        return $this->primitive( [ 'data' => Task_Controller::prepare_tasks( $tasks, $this->getCurrentScope()->getIdentifier( 'tasks' ) . '.', $orders ) ] );
    }

    /**
     * Tasks the user is assigned to, one per assignment row, as the user's
     * tasks relation read them.
     *
     * @param int    $user_id User id.
     * @param string $extra   Prepared conditions on t. (" AND ...").
     *
     * @return Task[]
     */
    private static function assigned_tasks( $user_id, $extra = '' ) {
        global $wpdb;

        $tasks     = esc_sql( wedevs_pm_tb_prefix() . 'pm_tasks' );
        $assignees = esc_sql( wedevs_pm_tb_prefix() . 'pm_assignees' );
        $rows      = $wpdb->get_results( $wpdb->prepare( "SELECT t.* FROM {$tasks} t INNER JOIN {$assignees} a ON t.id = a.task_id WHERE a.assigned_to = %d", $user_id ) . $extra ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- tables escaped, extra prepared from code.

        return array_map( function ( $row ) {
            return new Task( $row );
        }, (array) $rows );
    }

    /**
     * Tasks linked to any board.
     *
     * @return string
     */
    private static function on_board_sql() {
        $boards     = esc_sql( wedevs_pm_tb_prefix() . 'pm_boards' );
        $boardables = esc_sql( wedevs_pm_tb_prefix() . 'pm_boardables' );

        return " AND EXISTS ( SELECT 1 FROM {$boards} b INNER JOIN {$boardables} l ON b.id = l.board_id WHERE t.id = l.boardable_id AND l.boardable_type = 'task' )";
    }

    /**
     * Tasks of these projects (none for an empty list).
     *
     * @param array $project_ids Project ids.
     *
     * @return string
     */
    private static function in_projects_sql( array $project_ids ) {
        $project_ids = array_map( 'absint', $project_ids );

        return $project_ids ? ' AND t.project_id IN (' . implode( ',', $project_ids ) . ')' : ' AND 0 = 1';
    }

    /**
     * Tasks without a privacy flag of their own or of a list they are in.
     *
     * @return string
     */
    private static function not_private_sql() {
        $boards     = esc_sql( wedevs_pm_tb_prefix() . 'pm_boards' );
        $boardables = esc_sql( wedevs_pm_tb_prefix() . 'pm_boardables' );
        $meta       = esc_sql( wedevs_pm_tb_prefix() . 'pm_meta' );

        return " AND NOT EXISTS ( SELECT 1 FROM {$meta} m WHERE t.id = m.entity_id AND m.entity_type = 'task' AND m.meta_key = 'privacy' AND m.meta_value != '0' )"
            . " AND NOT EXISTS ( SELECT 1 FROM {$boards} b INNER JOIN {$boardables} l ON b.id = l.board_id WHERE t.id = l.boardable_id AND l.board_type = 'task_list' AND l.boardable_type = 'task' AND b.type = 'task_list' AND EXISTS ( SELECT 1 FROM {$meta} lm WHERE b.id = lm.entity_id AND lm.entity_type = 'task_list' AND lm.meta_key = 'privacy' AND lm.meta_value != '0' ) )";
    }

    public function includeProjects( User $item ) {
        $visible  = self::visible_project_ids( $item->projects->pluck( 'id' )->all() );
        $projects = $item->projects->filter( function ( $project ) use ( $visible ) {
            return in_array( (int) $project->id, $visible, true );
        } )->values();

        return $this->collection( $projects, new Project_Transformer );
    }

    /**
     * The projects among $project_ids the current user may see: all of them
     * for PM managers, else the ones the current user is a member of too, as
     * the project list endpoints scope them.
     *
     * @param array $project_ids Project ids.
     *
     * @return int[]
     */
    private static function visible_project_ids( array $project_ids ) {
        $project_ids = array_map( 'intval', $project_ids );

        if ( wedevs_pm_has_manage_capability() ) {
            return $project_ids;
        }

        $mine = array_map( 'intval', wp_list_pluck( ( new Role_Store() )->for_user( get_current_user_id() ), 'pivot_project_id' ) );

        return array_values( array_intersect( $project_ids, $mine ) );
    }

    /**
     * Private tasks (and tasks of private lists) the current user may not see,
     * unless they created the task or are assigned to it, as the task queries hide them.
     *
     * @return string
     */
    private static function visible_tasks_sql() {
        global $wpdb;

        $assignees = esc_sql( wedevs_pm_tb_prefix() . 'pm_assignees' );
        $user_id   = get_current_user_id();

        return Privacy::where_visible( 'task', 't.id', $wpdb->prepare( "t.created_by = %d OR t.id IN ( SELECT task_id FROM {$assignees} WHERE assigned_to = %d )", $user_id, $user_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table escaped.
    }

    public function includeActivities( User $item ) {

        $project_ids = User_Role::where( 'user_id', $item->ID )->get(['project_id'])->toArray();
        $project_ids = self::visible_project_ids( wp_list_pluck( $project_ids, 'project_id' ) );

        $request  = WP_Router::$request;
        $page     = $request ? ( $request->get_param( 'mytask_activities_page' ) ?? 1 ) : 1;
        $per_page = $request ? ( $request->get_param( 'mytask_activities_per_page' ) ?? 15 ) : 15;

        $page       = is_scalar( $page ) ? max( 1, (int) $page ) : 1;
        $per_page   = is_scalar( $per_page ) && (int) $per_page > 0 ? (int) $per_page : 15;
        $scope      = $this->getCurrentScope()->getIdentifier( 'activities' ) . '.';
        // Activities about private items stay out, as in the activities endpoint.
        $activities = ( new Activity_Store() )->paginate( [ 'actor_id' => $item->ID, 'project_id' => $project_ids ], $per_page, $page, 'created_at DESC', Privacy::where_activity_visible( esc_sql( wedevs_pm_tb_prefix() . 'pm_activities' ) ) );

        return $this->primitive( [
            'data' => Activity_Controller::prepare_activities( $activities['items'], $scope ),
            'meta' => [ 'pagination' => RestController::pagination( $activities['total'], count( $activities['items'] ), $per_page, $page ) ],
        ] );
    }

    public function includeGraph ( User $item ) {
        $request  = WP_Router::$request;
        $start_at = $request ? ( $request->get_param( 'start_at' ) ?? false ) : false;
        $due_date = $request ? ( $request->get_param( 'due_date' ) ?? false ) : false;

        if ( $start_at && $due_date ) {
            $first_day = gmdate( 'Y-m-d', strtotime( $start_at ) );
            $today = gmdate( 'Y-m-d', strtotime( $due_date ) );
        } else {
            $today     = gmdate( 'Y-m-d', strtotime( current_time( 'mysql' ) ) );
            $first_day = gmdate( 'Y-m-d', strtotime('-1 month') );
        }

        $graph_data      = [];

        $completed_tasks = collect( array_filter( self::assigned_tasks( $item->ID ), function ( $task ) {
            return 'complete' == $task->status;
        } ) );

        $to_array        = function ( $row ) {
            return $row->to_array();
        };
        $assigned_tasks  = collect( array_map( $to_array, ( new Assignee_Store() )->query( [ 'where' => [ 'assigned_to' => $item->ID ] ] ) ) );
        $activities      = collect( array_map( $to_array, ( new Activity_Store() )->query( [ 'where' => [ 'actor_id' => $item->ID ] ] ) ) );
        
        for (  $dt = $first_day; $dt<=$today; $dt = gmdate('Y-m-d', strtotime( $dt . '+1 day' ) ) ) {

            $dt_activities = $activities->filter( function($item) use ( $dt ) {

                return gmdate( 'Y-m-d', strtotime( $item['created_at'] ) ) == $dt;
            } );

            $dt_assigned_tasks = $assigned_tasks->filter( function ( $item ) use ( $dt ) {
                return gmdate( 'Y-m-d', strtotime( $item['assigned_at'] ) ) == $dt;
            });

            $dt_completed_tasks = $completed_tasks->filter( function ( $item ) use ( $dt ) {
                return gmdate( 'Y-m-d', strtotime( $item->updated_at ) ) == $dt;
            });

            $graph_data[] = [
                'date_time'             => wedevs_pm_format_date( $dt ),
                'completed_tasks'       => $dt_completed_tasks->count(),
                'assigned_tasks'        => $dt_assigned_tasks->count(),
                'activities'            => $dt_activities->count()
            ];
        }

        return $this->collection( $graph_data, function ( $item ) {
            return [
                'date_time'             => $item['date_time'],
                'completed_tasks'       => $item['completed_tasks'],
                'assigned_tasks'        => $item['assigned_tasks'],
                'activities'            => $item['activities'],
            ];
        } );
    }
}
