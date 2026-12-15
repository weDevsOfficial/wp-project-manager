<?php

namespace WeDevs\PM\Role\REST;

use WP_Error;
use WP_REST_Request;
use WP_REST_Server;
use League\Fractal\Resource\Item;
use League\Fractal\Resource\Collection;
use League\Fractal\Pagination\IlluminatePaginatorAdapter;
use WeDevs\PM\REST\RestController;
use WeDevs\PM\Role\DataStore\Role_Store;
use WeDevs\PM\Role\Transformers\Role_Transformer;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * pm/v2/roles: project roles (manager, co-worker, client, custom).
 *
 * Reading is open to logged-in users, writing to PM admins.
 */
class Roles_Controller extends RestController {

    /**
     * @var string
     */
    protected $rest_base = 'roles';

    /**
     * @var Role_Store
     */
    private $store;

    public function __construct() {
        parent::__construct();
        $this->store = new Role_Store();
    }

    /**
     * Register the routes.
     *
     * @return void
     */
    public function register_routes() {
        $title = $this->required_text_arg( __( 'Role title is required.', 'wedevs-project-manager' ) );
        $id    = $this->id_arg( __( 'Role id.', 'wedevs-project-manager' ) );

        register_rest_route( $this->namespace, '/' . $this->rest_base, [
            [
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => [ $this, 'get_items' ],
                'permission_callback' => [ $this, 'get_items_permissions_check' ],
            ],
            [
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => [ $this, 'create_item' ],
                'permission_callback' => [ $this, 'manage_permissions_check' ],
                'args'                => [ 'title' => $title ],
            ],
        ] );

        register_rest_route( $this->namespace, '/' . $this->rest_base . '/(?P<id>\d+)', [
            [
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => [ $this, 'get_item' ],
                'permission_callback' => [ $this, 'get_items_permissions_check' ],
                'args'                => [ 'id' => $id ],
            ],
            [
                'methods'             => 'PUT',
                'callback'            => [ $this, 'update_item' ],
                'permission_callback' => [ $this, 'manage_permissions_check' ],
                'args'                => [ 'id' => $id, 'title' => $title ],
            ],
            [
                'methods'             => WP_REST_Server::DELETABLE,
                'callback'            => [ $this, 'delete_item' ],
                'permission_callback' => [ $this, 'manage_permissions_check' ],
                'args'                => [ 'id' => $id ],
            ],
        ] );
    }

    /**
     * @param WP_REST_Request $request Request.
     *
     * @return bool
     */
    public function get_items_permissions_check( $request ) {
        return is_user_logged_in();
    }

    /**
     * PM admins manage roles.
     *
     * @param WP_REST_Request $request Request.
     *
     * @return bool
     */
    public function manage_permissions_check( $request ) {
        return wedevs_pm_user_can_access( wedevs_pm_admin_cap_slug() );
    }

    /**
     * GET roles.
     *
     * @param WP_REST_Request $request Request.
     *
     * @return array
     */
    public function get_items( $request ) {
        $roles    = $this->store->paginate_active();
        $resource = new Collection( $roles->getCollection(), new Role_Transformer() );
        $resource->setPaginator( new IlluminatePaginatorAdapter( $roles ) );

        return $this->get_response( $resource );
    }

    /**
     * GET roles/{id}.
     *
     * @param WP_REST_Request $request Request.
     *
     * @return array|WP_Error
     */
    public function get_item( $request ) {
        $role = $this->store->find_active( $request->get_param( 'id' ) );

        return $role ? $this->get_response( new Item( $role, new Role_Transformer() ) ) : $this->not_found();
    }

    /**
     * POST roles. An existing slug returns that role instead of a duplicate.
     *
     * @param WP_REST_Request $request Request.
     *
     * @return array
     */
    public function create_item( $request ) {
        $data = $this->fields( $request );

        if ( ! empty( $data['slug'] ) ) {
            $existing = $this->store->find_by_slug( $data['slug'] );

            if ( $existing ) {
                return $this->get_response( new Item( $existing, new Role_Transformer() ) );
            }
        }

        return $this->get_response( new Item( $this->store->create( $data ), new Role_Transformer() ) );
    }

    /**
     * PUT roles/{id}.
     *
     * @param WP_REST_Request $request Request.
     *
     * @return array|WP_Error
     */
    public function update_item( $request ) {
        $role = $this->store->find( $request->get_param( 'id' ) );

        if ( ! $role ) {
            return $this->not_found();
        }

        return $this->get_response( new Item( $this->store->update( $role, $this->fields( $request ) ), new Role_Transformer() ) );
    }

    /**
     * DELETE roles/{id}. Answers null, as before.
     *
     * @param WP_REST_Request $request Request.
     *
     * @return null|WP_Error
     */
    public function delete_item( $request ) {
        $role = $this->store->find( $request->get_param( 'id' ) );

        if ( ! $role ) {
            return $this->not_found();
        }

        $this->store->delete( $role );

        return null;
    }

    /**
     * The writable role fields, non-empty only. created_by and updated_by are
     * set by the model, never by the request.
     *
     * @param WP_REST_Request $request Request.
     *
     * @return array
     */
    private function fields( $request ) {
        $fields = [
            'title'       => sanitize_text_field( (string) $request->get_param( 'title' ) ),
            'description' => wp_kses_post( (string) $request->get_param( 'description' ) ),
            'slug'        => sanitize_title( (string) $request->get_param( 'slug' ) ),
            'status'      => $request->get_param( 'status' ),
        ];

        $fields['status'] = '' === $fields['status'] || null === $fields['status'] ? '' : absint( $fields['status'] );

        return array_filter( $fields, function ( $value ) {
            return '' !== $value;
        } );
    }

    /**
     * @return WP_Error
     */
    private function not_found() {
        return new WP_Error( 'pm_role_not_found', __( 'Role not found.', 'wedevs-project-manager' ), [ 'status' => 404 ] );
    }
}
