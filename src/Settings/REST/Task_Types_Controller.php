<?php

namespace WeDevs\PM\Settings\REST;

use WP_Error;
use WP_REST_Request;
use WP_REST_Server;
use League\Fractal\Resource\Item;
use League\Fractal\Resource\Collection;
use League\Fractal\Pagination\IlluminatePaginatorAdapter;
use Illuminate\Pagination\Paginator;
use WeDevs\PM\REST\RestController;
use WeDevs\PM\Settings\DataStore\Task_Type_Store;
use WeDevs\PM\Settings\Transformers\Task_Type_Transformer;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * pm/v2/settings/task-types: readable by logged-in users, managed by PM admins.
 */
class Task_Types_Controller extends RestController {

    /**
     * @var string
     */
    protected $rest_base = 'settings/task-types';

    /**
     * @var Task_Type_Store
     */
    private $store;

    public function __construct() {
        parent::__construct();
        $this->store = new Task_Type_Store();
    }

    /**
     * Register the routes.
     *
     * @return void
     */
    public function register_routes() {
        $title = $this->required_text_arg( __( 'Type name is required', 'wedevs-project-manager' ) );
        $id    = $this->id_arg( __( 'Task type id.', 'wedevs-project-manager' ) );

        register_rest_route( $this->namespace, '/' . $this->rest_base, [
            [
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => [ $this, 'get_items' ],
                'permission_callback' => 'is_user_logged_in',
            ],
            [
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => [ $this, 'create_item' ],
                'permission_callback' => [ $this, 'manage_permissions_check' ],
                'args'                => [ 'title' => $title ],
            ],
        ] );

        register_rest_route( $this->namespace, '/' . $this->rest_base . '/(?P<id>\d+)', [
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => [ $this, 'update_item' ],
            'permission_callback' => [ $this, 'manage_permissions_check' ],
            'args'                => [ 'id' => $id, 'title' => $title ],
        ] );

        register_rest_route( $this->namespace, '/' . $this->rest_base . '/(?P<id>\d+)/delete', [
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => [ $this, 'delete_item' ],
            'permission_callback' => [ $this, 'manage_permissions_check' ],
            'args'                => [ 'id' => $id ],
        ] );
    }

    /**
     * PM admins manage task types.
     *
     * @param WP_REST_Request $request Request.
     *
     * @return bool
     */
    public function manage_permissions_check( $request ) {
        return wedevs_pm_user_can_access( wedevs_pm_admin_cap_slug() );
    }

    /**
     * GET settings/task-types.
     *
     * @param WP_REST_Request $request Request.
     *
     * @return array
     */
    public function get_items( $request ) {
        $per_page = (int) $request->get_param( 'per_page' );
        $per_page = $per_page ?: 500;
        $page     = (int) $request->get_param( 'page' );
        $page     = $page ?: 1;

        Paginator::currentPageResolver( function () use ( $page ) {
            return $page;
        } );

        $types    = $this->store->paginate( $per_page );
        $resource = new Collection( $types->getCollection(), new Task_Type_Transformer() );
        $resource->setPaginator( new IlluminatePaginatorAdapter( $types ) );

        return $this->get_response( $resource );
    }

    /**
     * POST settings/task-types.
     *
     * @param WP_REST_Request $request Request.
     *
     * @return array
     */
    public function create_item( $request ) {
        $type = $this->store->create( [
            'title'       => $request->get_param( 'title' ),
            'description' => sanitize_text_field( trim( (string) $request->get_param( 'description' ) ) ),
            'status'      => 0 != $request->get_param( 'status' ) ? 1 : 0, // phpcs:ignore Universal.Operators.StrictComparisons -- "0", 0, false and null all mean inactive, as before.
        ] );

        return $this->get_response( new Item( $type, new Task_Type_Transformer() ) );
    }

    /**
     * POST settings/task-types/{id}.
     *
     * @param WP_REST_Request $request Request.
     *
     * @return array|WP_Error
     */
    public function update_item( $request ) {
        $type = $this->store->find( $request->get_param( 'id' ) );

        if ( ! $type ) {
            return $this->not_found();
        }

        $type = $this->store->update( $type, [
            'title'       => $request->get_param( 'title' ),
            'description' => sanitize_text_field( trim( (string) $request->get_param( 'description' ) ) ),
        ] );

        return $this->get_response( new Item( $type, new Task_Type_Transformer() ) );
    }

    /**
     * POST settings/task-types/{id}/delete.
     *
     * @param WP_REST_Request $request Request.
     *
     * @return array|WP_Error
     */
    public function delete_item( $request ) {
        $type = $this->store->find( $request->get_param( 'id' ) );

        if ( ! $type ) {
            return $this->not_found();
        }

        $this->store->delete( $type );

        return $this->get_response( new Item( $type, new Task_Type_Transformer() ) );
    }

    /**
     * @return WP_Error
     */
    private function not_found() {
        return new WP_Error( 'pm_task_type_not_found', __( 'Task type not found.', 'wedevs-project-manager' ), [ 'status' => 404 ] );
    }
}
