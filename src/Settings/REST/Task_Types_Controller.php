<?php

namespace WeDevs\PM\Settings\REST;

use WP_Error;
use WP_REST_Request;
use WP_REST_Server;
use WeDevs\PM\REST\RestController;
use WeDevs\PM\Settings\DataStore\Task_Type_Store;
use WeDevs\PM\Settings\Models\Task_Types;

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

        $types = $this->store->query( [
            'order'    => 'DESC',
            'per_page' => $per_page,
            'page'     => $page,
        ] );

        return $this->collection_response( array_map( [ __CLASS__, 'prepare_task_type' ], $types ), $this->store->count(), $per_page, $page );
    }

    /**
     * POST settings/task-types.
     *
     * @param WP_REST_Request $request Request.
     *
     * @return array|WP_Error
     */
    public function create_item( $request ) {
        $data = [
            'title'       => $request->get_param( 'title' ),
            'description' => sanitize_text_field( trim( (string) $request->get_param( 'description' ) ) ),
            'status'      => 0 != $request->get_param( 'status' ) ? 1 : 0, // phpcs:ignore Universal.Operators.StrictComparisons -- "0", 0, false and null all mean inactive, as before.
        ];
        $id   = $this->store->create( $data );

        if ( ! $id ) {
            return new WP_Error( 'pm_task_type_not_saved', __( 'The task type could not be saved.', 'wedevs-project-manager' ), [ 'status' => 500 ] );
        }

        // The saved values, not a re-read: status answers as the integer it was sent as.
        return $this->item_response( self::prepare_task_type( new Task_Types( [ 'id' => $id ] + $data ) ) );
    }

    /**
     * POST settings/task-types/{id}.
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

        $this->store->update( $id, [
            'title'       => $request->get_param( 'title' ),
            'description' => sanitize_text_field( trim( (string) $request->get_param( 'description' ) ) ),
        ] );

        return $this->item_response( self::prepare_task_type( $this->store->read( $id ) ) );
    }

    /**
     * POST settings/task-types/{id}/delete.
     *
     * @param WP_REST_Request $request Request.
     *
     * @return array|WP_Error
     */
    public function delete_item( $request ) {
        $type = $this->store->read( $this->url_param( $request, 'id' ) );

        if ( ! $type ) {
            return $this->not_found();
        }

        $this->store->delete( $type->get_id() );

        return $this->item_response( self::prepare_task_type( $type ) );
    }

    /**
     * A task type as the screens read it.
     *
     * @param Task_Types $type Type.
     *
     * @return array
     */
    public static function prepare_task_type( Task_Types $type ) {
        return [
            'id'          => $type->get_id(),
            'title'       => $type->title,
            'description' => $type->description,
            'status'      => $type->status,
        ];
    }

    /**
     * @return WP_Error
     */
    private function not_found() {
        return new WP_Error( 'pm_task_type_not_found', __( 'Task type not found.', 'wedevs-project-manager' ), [ 'status' => 404 ] );
    }
}
