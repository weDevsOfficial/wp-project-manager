<?php

namespace WeDevs\PM\User\REST;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use League\Fractal\Resource\Item;
use League\Fractal\Resource\Collection;
use League\Fractal\Pagination\IlluminatePaginatorAdapter;
use Illuminate\Pagination\Paginator;
use WeDevs\PM\REST\RestController;
use WeDevs\PM\User\Models\User;
use WeDevs\PM\User\Helper\Avatar;
use WeDevs\PM\User\Transformers\User_Transformer;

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

        return new WP_Error( 'rest_forbidden', __( 'You do not have permission to list users.', 'wedevs-project-manager' ), [ 'status' => 403 ] );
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

        return new WP_Error( 'rest_forbidden', __( 'You do not have permission to create users.', 'wedevs-project-manager' ), [ 'status' => 403 ] );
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

        return new WP_Error( 'usersmap', __( 'You have no permission to create/update user meta.', 'wedevs-project-manager' ), [ 'status' => rest_authorization_required_code() ] );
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
            $ids = array_values( array_filter( array_map( 'absint', $ids ) ) );

            return $this->get_response( new Collection( $ids ? User::find( $ids ) : [], new User_Transformer() ) );
        }

        $per_page = (int) $request->get_param( 'per_page' );
        $per_page = $per_page > 0 ? min( $per_page, 100 ) : 15;
        $page     = (int) $request->get_param( 'page' );
        $page     = $page ?: 1;

        Paginator::currentPageResolver( function () use ( $page ) {
            return $page;
        } );

        $users    = User::paginate( $per_page );
        $resource = new Collection( $users->getCollection(), new User_Transformer() );
        $resource->setPaginator( new IlluminatePaginatorAdapter( $users ) );

        return $this->get_response( $resource );
    }

    /**
     * GET users/{id}.
     *
     * @param WP_REST_Request $request Request.
     *
     * @return array|WP_Error
     */
    public function get_item( $request ) {
        $user = User::find( $this->url_param( $request, 'id' ) );

        if ( ! $user ) {
            return new WP_Error( 'pm_user_not_found', __( 'User not found.', 'wedevs-project-manager' ), [ 'status' => 404 ] );
        }

        return $this->get_response( new Item( $user, new User_Transformer() ) );
    }

    /**
     * GET users/search?query=. Email matching only for privileged users.
     *
     * @param WP_REST_Request $request Request.
     *
     * @return array
     */
    public function search_items( $request ) {
        $query = trim( (string) $request->get_param( 'query' ) );

        // Min query length: avoid bulk-dumping the user table via short LIKE patterns.
        if ( strlen( $query ) < 2 ) {
            return $this->get_response( new Collection( [], new User_Transformer() ) );
        }

        // Cap result count to limit email/PII harvesting per request.
        $limit = min( (int) $request->get_param( 'limit' ) ?: 20, 50 );
        $like  = '%' . $query . '%';

        $by_email = current_user_can( 'list_users' ) || wedevs_pm_user_can_access( wedevs_pm_manager_cap_slug() );

        // Grouped, so the multisite scope applies to every match.
        $users = User::where( function ( $q ) use ( $like, $by_email ) {
            $q->where( 'user_login', 'LIKE', $like )
                ->orWhere( 'user_nicename', 'LIKE', $like )
                ->orWhere( 'display_name', 'LIKE', $like );

            if ( $by_email ) {
                $q->orWhere( 'user_email', 'LIKE', $like );
            }
        } );

        return $this->get_response( new Collection( $users->multisite()->limit( $limit )->get(), new User_Transformer() ) );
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
        return new WP_Error( 'rest_forbidden', __( 'You must be logged in to access this resource.', 'wedevs-project-manager' ), [ 'status' => 401 ] );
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
        // through to User::find(), which fatals inside the query builder, so the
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
        $resource = new Item( User::find( $user_id ), new User_Transformer() );

        return $this->get_response( $resource );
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
}
