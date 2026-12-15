<?php

namespace WeDevs\PM\User\Transformers;

use League\Fractal\TransformerAbstract;

use WeDevs\PM\User\Models\User;
use WeDevs\PM\User\Models\User_Role;


use WeDevs\PM\My_Task\Transformers\Project_Transformer;
use WeDevs\PM\Role\DataStore\Role_Store;
use WeDevs\PM\Role\REST\Roles_Controller;
use WeDevs\PM\Task\Transformers\Task_Transformer;
use WeDevs\PM\Activity\Controllers\Activity_Controller;
use WeDevs\PM\Activity\DataStore\Activity_Store;
use WeDevs\PM\Common\DataStore\Assignee_Store;
use WeDevs\PM\REST\RestController;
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

            if ( wedevs_pm_has_manage_capability() ){
                $tasks = $user->tasks()->onBoard()
                    ->whereIn( wedevs_pm_tb_prefix() . 'pm_tasks.project_id', $project_ids)
                    ->parent()
                    ->get();
            } else {
                $tasks = $user->tasks()->onBoard()
                    ->whereIn( wedevs_pm_tb_prefix() . 'pm_tasks.project_id', $project_ids)
                    ->parent()
                    ->withoutMeta( function ($query) {
                        $query->where( 'meta_key', '=', 'privacy' )
                            ->where( 'meta_value', '!=', '0' );

                    });
                $tasks = $tasks->whereDoesntHave( 'task_lists', function ( $lists ) {
                    $lists->hasMeta( function ($query) {
                        $query->where( 'meta_key', '=', 'privacy' )
                            ->where( 'meta_value', '!=', '0' );
                    } );
                } )->get();
            }

            $total_current_tasks = $tasks->where( 'status', 'incomplete' )->filter( function( $item ) use ( $today ) {
                if ( empty( $item['due_date'] ) ) {
                    return true;
                }
                return gmdate( 'Y-m-d', strtotime( $item['due_date'] ) ) >=  $today;
            });

            $total_outstanding_tasks = $tasks->where( 'status', 'incomplete' )->filter( function( $item ) use ( $today ) {
                if ( ! empty( $item['due_date'] ) ) {
                    return gmdate( 'Y-m-d', strtotime( $item['due_date'] ) ) <  $today;
                }
            });

            $request  = WP_Router::$request;
            $start_at = $request ? ( $request->get_param( 'start_at' ) ?? false ) : false;
            $due_date = $request ? ( $request->get_param( 'due_date' ) ?? false ) : false;

            if ( ! empty( $start_at ) && ! empty( $due_date ) ) {
                
                $total_current_tasks = $tasks->where( 'status', 'incomplete' )->filter( function( $item ) use ( $start_at, $due_date, &$total ) {
                        
                    $today         = gmdate( 'Y-m-d', strtotime( current_time('mysql') ) );
                    $item_start_at = empty( $item['start_at'] ) ? gmdate( 'Y-m-d', strtotime( $item['created_at'] ) ) : gmdate( 'Y-m-d', strtotime( $item['start_at'] ) );
                    $item_due_date = empty( $item['due_date'] ) ? '' : gmdate( 'Y-m-d', strtotime( $item['due_date'] ) );
    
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

                $total_outstanding_tasks = $tasks->where( 'status', 'incomplete' )->filter( function( $item ) use ( $start_at, $due_date, &$total ) {

                    $today         = gmdate( 'Y-m-d', strtotime( current_time('mysql') ) );
                    $item_due_date = empty( $item['due_date'] ) ? '' : gmdate( 'Y-m-d', strtotime( $item['due_date'] ) );
                    $item_start_at = empty( $item['start_at'] ) ? gmdate( 'Y-m-d', strtotime( $item['created_at'] ) ) : gmdate( 'Y-m-d', strtotime( $item['start_at'] ) );
    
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

                $total_complete_tasks = $tasks->where( 'status', 'complete' )->filter( function( $item ) use ( $start_at, $due_date, &$total ) {

                    $item_due_date = empty( $item['due_date'] ) ? '' : gmdate( 'Y-m-d', strtotime( $item['due_date'] ) );
                    $item_start_at = empty( $item['start_at'] ) ? gmdate( 'Y-m-d', strtotime( $item['created_at'] ) ) : gmdate( 'Y-m-d', strtotime( $item['start_at'] ) );
    
                    if ( 
                        $item_start_at >= $start_at 
                            && 
                        $item_due_date <= $due_date 
                    ) {
                        return true;
                    } 

                });

                $total_complete_tasks = $total_complete_tasks->count();
                $total_activity = count( array_filter( ( new Activity_Store() )->query( [ 'where' => [ 'actor_id' => $user->ID ] ] ), function ( $activity ) use ( $start_at, $due_date ) {
                    // Compared in PHP as the loaded collection's where() did.
                    return $activity->created_at >= $start_at && $activity->created_at <= $due_date;
                } ) );
            } else {
                $total_complete_tasks = $tasks->toBase()->where( 'status', 'complete' )->count();
                $total_activity = ( new Activity_Store() )->count( [ 'where' => [ 'actor_id' => $user->ID ] ] );
            }

            return [
                'total_project'           => $user->projects()->count(),
                'total_task'              => $tasks->count(),
                'total_complete_tasks'    => $total_complete_tasks,
                'total_current_tasks'     => $total_current_tasks->count(),
                'total_outstanding_tasks' => $total_outstanding_tasks->count(),
                'total_activity'          => $total_activity
            ];
        } );
    }

    public function includeTasks( User $item ) {
        $project_ids = User_Role::where( 'user_id', $item->ID)->get(['project_id'])->toArray();
        $project_ids = wp_list_pluck( $project_ids, 'project_id' );

        if ( !wedevs_pm_has_manage_capability() ){

            $tasks = $item->tasks()
                ->whereIn( wedevs_pm_tb_prefix() . 'pm_tasks.project_id', $project_ids)
                ->parent()
                ->withoutMeta( function ($query) {
                    $query->where( 'meta_key', '=', 'privacy' )
                        ->where( 'meta_value', '!=', '0' );

                });

            $tasks = $tasks->whereDoesntHave( 'task_lists', function ( $lists ) {
                $lists->hasMeta( function ($query) {
                    $query->where( 'meta_key', '=', 'privacy' )
                        ->where( 'meta_value', '!=', '0' );
                } );
            } )
                ->get();
        }else {
            $tasks = $item->tasks()->parent()->whereIn( wedevs_pm_tb_prefix() . 'pm_tasks.project_id', $project_ids)->get();
        }


        return $this->collection( $tasks, new Task_Transformer );
    }

    public function includeProjects( User $item ) {
        $projects = $item->projects;

        return $this->collection( $projects, new Project_Transformer );
    }

    public function includeActivities( User $item ) {

        $project_ids = User_Role::where( 'user_id', $item->ID )->get(['project_id'])->toArray();
        $project_ids = wp_list_pluck( $project_ids, 'project_id' );

        $request  = WP_Router::$request;
        $page     = $request ? ( $request->get_param( 'mytask_activities_page' ) ?? 1 ) : 1;
        $per_page = $request ? ( $request->get_param( 'mytask_activities_per_page' ) ?? 15 ) : 15;

        $page       = is_scalar( $page ) ? max( 1, (int) $page ) : 1;
        $per_page   = is_scalar( $per_page ) && (int) $per_page > 0 ? (int) $per_page : 15;
        $scope      = $this->getCurrentScope()->getIdentifier( 'activities' ) . '.';
        $activities = ( new Activity_Store() )->paginate( [ 'actor_id' => $item->ID, 'project_id' => $project_ids ], $per_page, $page, 'created_at DESC' );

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

        $completed_tasks = $item->tasks
            ->toBase()
            ->where('status', 'complete');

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
                return gmdate( 'Y-m-d', strtotime( $item['updated_at'] ) ) == $dt;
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
