<?php

namespace WeDevs\PM\Role\REST;

use WP_Error;
use WP_REST_Request;
use WP_REST_Server;
use WeDevs\PM\REST\RestController;
use WeDevs\PM\Role\DataStore\Role_Store;
use WeDevs\PM\Role\Models\Role;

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
     * GET roles: active roles, first page of 15 (the size and page the list
     * has always had).
     *
     * @param WP_REST_Request $request Request.
     *
     * @return array
     */
    public function get_items( $request ) {
        $where = [ 'status' => 1 ];
        $roles = $this->store->query( [ 'where' => $where, 'per_page' => 15 ] );

        return $this->collection_response( array_map( [ __CLASS__, 'prepare_role' ], $roles ), $this->store->count( [ 'where' => $where ] ), 15, 1 );
    }

    /**
     * GET roles/{id}.
     *
     * @param WP_REST_Request $request Request.
     *
     * @return array|WP_Error
     */
    public function get_item( $request ) {
        $role = $this->store->read( $this->url_param( $request, 'id' ) );

        return $role && 1 === (int) $role->status ? $this->item_response( self::prepare_role( $role ) ) : $this->not_found();
    }

    /**
     * POST roles. An existing slug returns that role instead of a duplicate.
     *
     * @param WP_REST_Request $request Request.
     *
     * @return array|WP_Error
     */
    public function create_item( $request ) {
        $data = $this->fields( $request );

        if ( ! empty( $data['slug'] ) ) {
            $existing = $this->store->find_by_slug( $data['slug'] );

            if ( $existing ) {
                return $this->item_response( self::prepare_role( $existing ) );
            }
        }

        $role = $this->store->read( $this->store->create( $data ) );

        if ( ! $role ) {
            return new WP_Error( 'pm_role_not_saved', __( 'The role could not be saved.', 'wedevs-project-manager' ), [ 'status' => 500 ] );
        }

        return $this->item_response( self::prepare_role( $role ) );
    }

    /**
     * PUT roles/{id}.
     *
     * @param WP_REST_Request $request Request.
     *
     * @return array|WP_Error
     */
    public function update_item( $request ) {
        $id = (int) $this->url_param( $request, 'id' );

        if ( ! $this->store->read( $id ) ) {
            return $this->not_found();
        }

        $this->store->update( $id, $this->fields( $request ) );

        return $this->item_response( self::prepare_role( $this->store->read( $id ) ) );
    }

    /**
     * DELETE roles/{id}. Answers null, as before.
     *
     * @param WP_REST_Request $request Request.
     *
     * @return null|WP_Error
     */
    public function delete_item( $request ) {
        if ( ! $this->store->delete( $this->url_param( $request, 'id' ) ) ) {
            return $this->not_found();
        }

        return null;
    }

    /**
     * The writable role fields, non-empty only. created_by and updated_by are
     * set by the store, never by the request.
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
     * A role as the screens read it. Also nested in users (roles).
     *
     * @param Role $role Role.
     *
     * @return array
     */
    public static function prepare_role( Role $role ) {
        return [
            'id'          => $role->get_id(),
            'title'       => $role->title,
            'description' => $role->description,
            'created_at'  => wedevs_pm_format_date( $role->created_at ),
            'slug'        => $role->slug,
        ];
    }

    /**
     * @return WP_Error
     */
    private function not_found() {
        return new WP_Error( 'pm_role_not_found', __( 'Role not found.', 'wedevs-project-manager' ), [ 'status' => 404 ] );
    }
}
