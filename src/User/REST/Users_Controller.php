<?php

namespace WeDevs\PM\User\REST;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use WeDevs\PM\REST\RestController;
use WeDevs\PM\User\Helper\Avatar;
use WeDevs\PM\User\Helper\User_Response;
use WeDevs\PM\User\DataStore\User_Store;
use WeDevs\PM\User\DataStore\User_Role_Store;
use WeDevs\PM\Project\Models\Project;
use WeDevs\PM\Project\DataStore\Project_Store;
use WeDevs\PM\Project\Controllers\Project_Controller;
use WeDevs\PM\Role\DataStore\Role_Store;
use WeDevs\PM\Task\DataStore\Task_Store;
use WeDevs\PM\Task\Controllers\Task_Controller;
use WeDevs\PM\Activity\Controllers\Activity_Controller;
use WeDevs\PM\Activity\DataStore\Activity_Store;
use WeDevs\PM\Common\DataStore\Assignee_Store;
use WeDevs\PM\Common\Privacy;
use WeDevs\PM\Core\Router\WP_Router;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * pm/v2/users, users/{id}, users/search, user-all-projects, save_users_map_name.
 *
 * Listing and searching need list_users or the PM manager role
 * (pm_list_users); a user may always read their own record (pm_view_user).
 */
class Users_Controller extends RestController {

    /**
     * @var string
     */
    protected $rest_base = 'users';

    /**
     * Register the routes.
     *
     * @return void
     */
    public function register_routes() {
        register_rest_route( $this->namespace, '/users', [
            [
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => [ $this, 'get_items' ],
                'permission_callback' => [ $this, 'get_items_permissions_check' ],
                'args'                => [
                    'per_page' => [ 'type' => 'integer' ],
                    'page'     => [ 'type' => 'integer', 'minimum' => 1 ],
                ],
            ],
            [
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => [ $this, 'create_item' ],
                'permission_callback' => [ $this, 'create_item_permissions_check' ],
            ],
        ] );

        register_rest_route( $this->namespace, '/users/search', [
            'methods'             => WP_REST_Server::READABLE,
            'callback'            => [ $this, 'search_items' ],
            'permission_callback' => [ $this, 'get_items_permissions_check' ],
        ] );

        register_rest_route( $this->namespace, '/users/(?P<id>\d+)', [
            'methods'             => WP_REST_Server::READABLE,
            'callback'            => [ $this, 'get_item' ],
            'permission_callback' => [ $this, 'get_item_permissions_check' ],
            'args'                => [ 'id' => $this->id_arg( __( 'User id.', 'wedevs-project-manager' ) ) ],
        ] );

        register_rest_route( $this->namespace, '/user-all-projects', [
            'methods'             => WP_REST_Server::READABLE,
            'callback'            => [ $this, 'get_members' ],
            'permission_callback' => [ $this, 'get_items_permissions_check' ],
        ] );

        register_rest_route( $this->namespace, '/save_users_map_name', [
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => [ $this, 'update_vcs_usernames' ],
            'permission_callback' => [ $this, 'manage_options_permissions_check' ],
        ] );
    }

    /**
     * list_users or the PM manager role.
     *
     * @param WP_REST_Request $request Request.
     *
     * @return true|WP_Error
     */
    public function get_items_permissions_check( $request ) {
        if ( ! is_user_logged_in() ) {
            return $this->not_logged_in();
        }

        if ( current_user_can( 'pm_list_users' ) ) {
            return true;
        }

        return $this->legacy_permission_error( 'rest_forbidden', __( 'You do not have permission to list users.', 'wedevs-project-manager' ), [ 'status' => 403 ] );
    }

    /**
     * As listing, or the user's own record.
     *
     * @param WP_REST_Request $request Request.
     *
     * @return true|WP_Error
     */
    public function get_item_permissions_check( $request ) {
        if ( is_user_logged_in() && current_user_can( 'pm_view_user', $this->url_param( $request, 'id' ) ) ) {
            return true;
        }

        return $this->get_items_permissions_check( $request );
    }

    /**
     * WordPress create_users.
     *
     * @param WP_REST_Request $request Request.
     *
     * @return true|WP_Error
     */
    public function create_item_permissions_check( $request ) {
        if ( ! is_user_logged_in() ) {
            return $this->not_logged_in();
        }

        if ( current_user_can( 'create_users' ) ) {
            return true;
        }

        return $this->legacy_permission_error( 'rest_forbidden', __( 'You do not have permission to create users.', 'wedevs-project-manager' ), [ 'status' => 403 ] );
    }

    /**
     * Site administrators.
     *
     * @param WP_REST_Request $request Request.
     *
     * @return true|WP_Error
     */
    public function manage_options_permissions_check( $request ) {
        if ( current_user_can( 'manage_options' ) ) {
            return true;
        }

        return false;
    }

    /**
     * GET users. With id[]=1&id[]=2 returns those users; otherwise a page.
     *
     * @param WP_REST_Request $request Request.
     *
     * @return array
     */
    public function get_items( $request ) {
        $ids = $this->url_param( $request, 'id' );

        if ( is_array( $ids ) ) {
            return [ 'data' => self::prepare_users( ( new User_Store() )->existing( $ids ) ) ];
        }

        $per_page = (int) $request->get_param( 'per_page' );
        $per_page = $per_page > 0 ? min( $per_page, 100 ) : 15;
        $page     = (int) $request->get_param( 'page' );
        $page     = $page ?: 1;
        $users    = ( new User_Store() )->page( $per_page, $page );

        return $this->collection_response( self::prepare_users( $users['ids'] ), $users['total'], $per_page, $page );
    }

    /**
     * GET users/{id}.
     *
     * @param WP_REST_Request $request Request.
     *
     * @return array|WP_Error
     */
    public function get_item( $request ) {
        $user = get_userdata( absint( $this->url_param( $request, 'id' ) ) );

        if ( ! $user ) {
            return new WP_Error( 'pm_user_not_found', __( 'User not found.', 'wedevs-project-manager' ), [ 'status' => 404 ] );
        }

        return $this->item_response( self::prepare_user( $user ) );
    }

    /**
     * GET users/search?query=. Email matching only for privileged users.
     *
     * @param WP_REST_Request $request Request.
     *
     * @return array
     */
    public function search_items( $request ) {
        global $wpdb;

        $query = trim( (string) $request->get_param( 'query' ) );

        // Min query length: avoid bulk-dumping the user table via short LIKE patterns.
        if ( strlen( $query ) < 2 ) {
            return [ 'data' => [] ];
        }

        // Cap result count to limit email/PII harvesting per request.
        $limit = max( 1, min( (int) $request->get_param( 'limit' ) ?: 20, 50 ) );
        $like  = '%' . $wpdb->esc_like( $query ) . '%';

        $by_email = current_user_can( 'list_users' ) || wedevs_pm_user_can_access( wedevs_pm_manager_cap_slug() );

        return [ 'data' => self::prepare_users( ( new User_Store() )->search( $like, $by_email, $limit ) ) ];
    }

    /**
     * POST save_users_map_name: GitHub/Bitbucket usernames per user.
     *
     * @param WP_REST_Request $request Request.
     *
     * @return WP_REST_Response
     */
    public function update_vcs_usernames( $request ) {
        $usernames = $request->get_param( 'usernames' );

        if ( ! empty( $usernames ) && is_array( $usernames ) ) {
            foreach ( $usernames as $username_key => $username_value ) {
                $parts = explode( '_', (string) $username_key );

                if ( count( $parts ) < 2 || ! in_array( $parts[0], [ 'github', 'bitbucket' ], true ) ) {
                    continue;
                }

                update_user_meta( absint( $parts[1] ), $parts[0], sanitize_text_field( (string) $username_value ) );
            }
        }

        return new WP_REST_Response( [ 'message' => __( 'User mapping saved', 'wedevs-project-manager' ) ], 200 );
    }

    /**
     * @return WP_Error
     */
    private function not_logged_in() {
        return $this->legacy_permission_error( 'rest_forbidden', __( 'You must be logged in to access this resource.', 'wedevs-project-manager' ), [ 'status' => 401 ] );
    }

    /**
     * POST users: create a WordPress user (create_users).
     *
     * @param WP_REST_Request $request Request.
     *
     * @return array|WP_Error
     */
    public function create_item( $request ) {
        // Extraction of user data from inputs
        $user_data = [
            'user_login'           => $request->get_param( 'username' ),
            'user_email'           => $request->get_param( 'email' ),
            'user_pass'            => $request->get_param( 'password' ),
            'user_nicename'        => $request->get_param( 'nicename' ),
            'display_name'         => $request->get_param( 'display_name' ),
            'first_name'           => $request->get_param( 'first_name' ),
            'last_name'            => $request->get_param( 'last_name' ),
            'nickname'             => $request->get_param( 'nickname' ),
            'user_url'             => $request->get_param( 'user_url' ),
            'description'          => $request->get_param( 'description' ),
            'locale'               => $request->get_param( 'locale' ),
            'rich_editing'         => $request->get_param( 'rich_editing' ),
            'comment_shortcuts'    => $request->get_param( 'comment_shortcuts' ),
            'admin_color'          => $request->get_param( 'admin_color' ),
            'show_admin_bar_front' => $request->get_param( 'show_admin_bar_front' ),
            'user_registered'      => $request->get_param( 'user_registered' ),
            'use_ssl'              => $request->get_param( 'use_ssl' ),
        ];
        $user_data = array_filter( $user_data );

        // User password insertion
        if ( !array_key_exists( 'user_pass', $user_data ) ) {
            $user_data['user_pass'] = wp_generate_password( 12, false );
        }

        // User creation
        $user_id = wp_insert_user( $user_data );

        // wp_insert_user() returns WP_Error on a duplicate login or email, and on
        // any other failed validation. Without this guard the error object fell
        // through to the user lookup, which fataled inside the query builder, so the
        // client received a 500 carrying WordPress's critical-error page.
        if ( is_wp_error( $user_id ) ) {
            return new \WP_Error(
                $user_id->get_error_code(),
                $user_id->get_error_message(),
                [ 'status' => 400 ]
            );
        }

        if ( is_multisite() ) {
            $blog_id = get_current_blog_id();
            add_user_to_blog( $blog_id, $user_id, 'subscriber' );
        }

        wp_send_new_user_notifications( $user_id );

        return $this->item_response( self::prepare_user( $user_id ) );
    }

    /**
     * GET user-all-projects?user_type=manager|co_worker|client: users holding
     * a project role.
     *
     * @param WP_REST_Request $request Request.
     *
     * @return array
     */
    public function get_members( $request ) {
        global $wpdb;
        $type = $request->get_param('user_type');

        $role_id = null;

        switch ( $type ) {
            case 'manager':
                $role_id = 1;
                break;
            case 'co_worker':
                $role_id = 2;
                break;
            case 'client':
                $role_id = 3;
                break;
        }

        $tb_role_users = esc_sql( wedevs_pm_tb_prefix() . 'pm_role_user' );
        $tb_users      = esc_sql( $wpdb->base_prefix . 'users' );
        $tb_user_meta  = esc_sql( $wpdb->base_prefix . 'usermeta' );

        if ( is_multisite() ) {
            $meta_key = wedevs_pm_user_meta_key();

            if ( $role_id ) {
                $users = $wpdb->get_results(
                    $wpdb->prepare(
                        "SELECT DISTINCT us.ID as user_id, us.user_email as user_email, us.display_name as display_name
                        FROM {$tb_role_users} as rus
                        LEFT JOIN {$tb_users} as us ON us.ID=rus.user_id
                        LEFT JOIN {$tb_user_meta} as umeta ON umeta.user_id = us.ID
                        WHERE 1=1 
                        AND umeta.meta_key=%s
                        AND rus.role_id=%d",
                        $meta_key,
                        $role_id
                    )
                );
            } else {
                $users = $wpdb->get_results(
                    $wpdb->prepare(
                        "SELECT DISTINCT us.ID as user_id, us.user_email as user_email, us.display_name as display_name
                        FROM {$tb_role_users} as rus
                        LEFT JOIN {$tb_users} as us ON us.ID=rus.user_id
                        LEFT JOIN {$tb_user_meta} as umeta ON umeta.user_id = us.ID
                        WHERE 1=1 
                        AND umeta.meta_key=%s",
                        $meta_key
                    )
                );
            }
        } else {
            if ( $role_id ) {
                $users = $wpdb->get_results(
                    $wpdb->prepare(
                        "SELECT DISTINCT us.ID as user_id, us.user_email as user_email, us.display_name as display_name
                        FROM {$tb_role_users} as rus
                        LEFT JOIN {$tb_users} as us ON us.ID=rus.user_id
                        WHERE 1=1 AND rus.role_id=%d",
                        $role_id
                    )
                );
            } else {
                $users = $wpdb->get_results(
                    $wpdb->prepare(
                        "SELECT DISTINCT us.ID as user_id, us.user_email as user_email, us.display_name as display_name
                        FROM {$tb_role_users} as rus
                        LEFT JOIN {$tb_users} as us ON us.ID=rus.user_id
                        WHERE 1=1",
                        array()
                    )
                );
            }
        }

        foreach ( $users as $user ) {
            $user->avatar_url = Avatar::get_url( $user->user_id );
        }

        // Same body wp_send_json_success() sent, without ending the request.
        return [ 'success' => true, 'data' => $users ];
    }

    /**
     * Users as the users endpoints answer them.
     *
     * @param int[] $ids User ids.
     *
     * @return array[]
     */
    public static function prepare_users( array $ids ) {
        return array_map( function ( $id ) {
            return self::prepare_user( $id );
        }, $ids );
    }

    /**
     * A user: User_Response's fields with the default roles include, plus
     * the tasks, projects, activities, graph and meta includes asked for with
     * ?with= at $scope.
     *
     * @param int|\WP_User $user       User or id.
     * @param int|null     $project_id Project for the roles; null reads it from the route.
     * @param string       $scope      Include path of the user, e.g. 'assignees.'.
     * @param array|null   $projects   For the projects include: [ Project, Task[] ] pairs
     *                                 the caller picked; null for all of the user's projects.
     *
     * @return array
     */
    public static function prepare_user( $user, $project_id = null, $scope = '', $projects = null ) {
        $data = User_Response::prepare( $user, $project_id );

        if ( ! $data ) {
            return [];
        }

        $roles    = $data['roles'];
        $user_id  = $data['id'];
        $includes = self::includes( 'wedevs_pm_user_transformer_default_includes', [ 'roles' ], [ 'tasks', 'projects', 'activities', 'graph', 'meta' ], $scope );

        unset( $data['roles'] );

        foreach ( $includes as $include ) {
            switch ( $include ) {
                case 'roles':
                    $data['roles'] = $roles;
                    break;

                case 'meta':
                    $data['meta'] = [ 'data' => self::user_meta( $user_id ) ];
                    break;

                case 'tasks':
                    $data['tasks'] = [ 'data' => self::user_tasks( $user_id, $scope . 'tasks.' ) ];
                    break;

                case 'projects':
                    $data['projects'] = [ 'data' => self::user_projects( $user_id, $scope . 'projects.', $projects ) ];
                    break;

                case 'activities':
                    $data['activities'] = self::user_activities( $user_id, $scope . 'activities.' );
                    break;

                case 'graph':
                    $data['graph'] = [ 'data' => self::user_graph( $user_id ) ];
                    break;
            }
        }

        return $data;
    }

    /**
     * Task and activity counts of a user, over the dates of ?start_at= and
     * ?due_date= when both are given.
     *
     * @param int $user_id User id.
     *
     * @return array
     */
    private static function user_meta( $user_id ) {
        $today = gmdate( 'Y-m-d', strtotime( current_time( 'mysql' ) ) );
        $tasks = ( new Task_Store() )->assigned_to( $user_id, Task_Store::on_board_sql() . Task_Store::in_projects_sql( ( new User_Role_Store() )->pluck( 'project_id', [ 'user_id' => $user_id ] ) ) . ' AND t.parent_id = 0' . ( wedevs_pm_has_manage_capability() ? '' : Task_Store::not_private_sql() ) );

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
            $total_activity = count( array_filter( ( new Activity_Store() )->query( [ 'where' => [ 'actor_id' => $user_id ] ] ), function ( $activity ) use ( $start_at, $due_date ) {
                // Compared in PHP as the loaded collection's where() did.
                return $activity->created_at >= $start_at && $activity->created_at <= $due_date;
            } ) );
        } else {
            $total_complete_tasks = count( array_filter( $tasks, function ( $item ) {
                return 'complete' == $item->status;
            } ) );
            $total_activity = ( new Activity_Store() )->count( [ 'where' => [ 'actor_id' => $user_id ] ] );
        }

        return [
            'total_project'           => ( new Project_Store() )->count_for_user( $user_id ),
            'total_task'              => count( $tasks ),
            'total_complete_tasks'    => $total_complete_tasks,
            'total_current_tasks'     => count( $total_current_tasks ),
            'total_outstanding_tasks' => count( $total_outstanding_tasks ),
            'total_activity'          => $total_activity
        ];
    }

    /**
     * The user's top-level tasks in projects the current user may see.
     *
     * @param int    $user_id User id.
     * @param string $scope   Include path of the tasks.
     *
     * @return array
     */
    private static function user_tasks( $user_id, $scope ) {
        $project_ids = self::visible_project_ids( ( new User_Role_Store() )->pluck( 'project_id', [ 'user_id' => $user_id ] ) );
        $tasks       = ( new Task_Store() )->assigned_to( $user_id, Task_Store::in_projects_sql( $project_ids ) . ' AND t.parent_id = 0' . ( wedevs_pm_has_manage_capability() ? '' : Task_Store::not_private_sql() ) . Task_Store::visible_sql() );

        // Read through the assignee link, which has no order: every task read order 0.
        $orders = array_fill_keys( array_map( function ( $task ) {
            return $task->get_id();
        }, $tasks ), 0 );

        return Task_Controller::prepare_tasks( $tasks, $scope, $orders );
    }

    /**
     * The user's projects the current user may see, one per role row, each
     * with its tasks (assignees only by default) as My Tasks lists them.
     *
     * @param int        $user_id  User id.
     * @param string     $scope    Include path of the projects.
     * @param array|null $projects [ Project, Task[] ] pairs, or null for all
     *                             with the tasks the current user may see.
     *
     * @return array
     */
    private static function user_projects( $user_id, $scope, $projects ) {
        if ( null === $projects ) {
            $projects = array_map( function ( Project $project ) {
                return [ $project, true ];
            }, ( new Project_Store() )->for_user( $user_id ) );
        }

        $visible = self::visible_project_ids( array_map( function ( $pair ) {
            return $pair[0]->get_id();
        }, $projects ) );
        $items   = [];
        $tasks   = [];

        foreach ( $projects as $pair ) {
            if ( in_array( $pair[0]->get_id(), $visible, true ) ) {
                $items[] = $pair[0];
                $tasks[] = $pair[1];
            }
        }

        return Project_Controller::prepare_projects( $items, $scope, [ 'tasks' ], $tasks );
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
     * A page of the user's activities in projects the current user may see.
     *
     * @param int    $user_id User id.
     * @param string $scope   Include path of the activities.
     *
     * @return array { data, meta: { pagination } }
     */
    private static function user_activities( $user_id, $scope ) {
        $project_ids = self::visible_project_ids( ( new User_Role_Store() )->pluck( 'project_id', [ 'user_id' => $user_id ] ) );

        $request  = WP_Router::$request;
        $page     = $request ? ( $request->get_param( 'mytask_activities_page' ) ?? 1 ) : 1;
        $per_page = $request ? ( $request->get_param( 'mytask_activities_per_page' ) ?? 15 ) : 15;

        $page       = is_scalar( $page ) ? max( 1, (int) $page ) : 1;
        $per_page   = is_scalar( $per_page ) && (int) $per_page > 0 ? (int) $per_page : 15;
        // Activities about private items stay out, as in the activities endpoint.
        $activities = ( new Activity_Store() )->paginate( [ 'actor_id' => $user_id, 'project_id' => $project_ids ], $per_page, $page, 'created_at DESC', Privacy::where_activity_visible( esc_sql( wedevs_pm_tb_prefix() . 'pm_activities' ) ) );

        return [
            'data' => Activity_Controller::prepare_activities( $activities['items'], $scope ),
            'meta' => [ 'pagination' => RestController::pagination( $activities['total'], count( $activities['items'] ), $per_page, $page ) ],
        ];
    }

    /**
     * Completed, assigned and activity counts of the user per day, over the
     * last month or the dates of ?start_at= and ?due_date=.
     *
     * @param int $user_id User id.
     *
     * @return array
     */
    private static function user_graph( $user_id ) {
        $request  = WP_Router::$request;
        $start_at = $request ? ( $request->get_param( 'start_at' ) ?? false ) : false;
        $due_date = $request ? ( $request->get_param( 'due_date' ) ?? false ) : false;

        if ( $start_at && $due_date ) {
            $first_day = gmdate( 'Y-m-d', strtotime( $start_at ) );
            $today     = gmdate( 'Y-m-d', strtotime( $due_date ) );
        } else {
            $today     = gmdate( 'Y-m-d', strtotime( current_time( 'mysql' ) ) );
            $first_day = gmdate( 'Y-m-d', strtotime( '-1 month' ) );
        }

        $per_day = function ( array $dates ) {
            $counts = [];

            foreach ( $dates as $date ) {
                $day            = gmdate( 'Y-m-d', strtotime( $date ) );
                $counts[ $day ] = isset( $counts[ $day ] ) ? $counts[ $day ] + 1 : 1;
            }

            return $counts;
        };

        $completed = $per_day( array_map( function ( $task ) {
            return $task->updated_at;
        }, array_filter( ( new Task_Store() )->assigned_to( $user_id ), function ( $task ) {
            return 'complete' == $task->status;
        } ) ) );
        $assigned  = $per_day( array_map( function ( $row ) {
            return $row->assigned_at;
        }, ( new Assignee_Store() )->query( [ 'where' => [ 'assigned_to' => $user_id ] ] ) ) );
        $activity  = $per_day( array_map( function ( $row ) {
            return $row->created_at;
        }, ( new Activity_Store() )->query( [ 'where' => [ 'actor_id' => $user_id ] ] ) ) );
        $graph     = [];

        for ( $dt = $first_day; $dt <= $today; $dt = gmdate( 'Y-m-d', strtotime( $dt . '+1 day' ) ) ) {
            $graph[] = [
                'date_time'       => wedevs_pm_format_date( $dt ),
                'completed_tasks' => isset( $completed[ $dt ] ) ? $completed[ $dt ] : 0,
                'assigned_tasks'  => isset( $assigned[ $dt ] ) ? $assigned[ $dt ] : 0,
                'activities'      => isset( $activity[ $dt ] ) ? $activity[ $dt ] : 0,
            ];
        }

        return $graph;
    }
}
