<?php

namespace WeDevs\PM\Category\REST;

use WP_Error;
use WP_REST_Request;
use WP_REST_Server;
use WeDevs\PM\REST\RestController;
use WeDevs\PM\Category\DataStore\Category_Store;
use WeDevs\PM\Category\Models\Category;
use WeDevs\PM\User\Helper\User_Response;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * pm/v2/categories.
 *
 * Same URLs, parameters and JSON as before; reading is open to logged-in
 * users, writing to PM managers.
 */
class Categories_Controller extends RestController {

    /**
     * @var string
     */
    protected $rest_base = 'categories';

    /**
     * @var Category_Store
     */
    private $store;

    public function __construct() {
        parent::__construct();
        $this->store = new Category_Store();
    }

    /**
     * Register the routes.
     *
     * @return void
     */
    public function register_routes() {
        $required_title = $this->required_text_arg( __( 'Category title is required.', 'wedevs-project-manager' ) );

        register_rest_route( $this->namespace, '/' . $this->rest_base, [
            [
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => [ $this, 'get_items' ],
                'permission_callback' => [ $this, 'get_items_permissions_check' ],
                'args'                => [
                    'type'     => [ 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field' ],
                    'per_page' => [ 'type' => 'integer', 'minimum' => -1 ],
                    'page'     => [ 'type' => 'integer', 'minimum' => 1 ],
                ],
            ],
            [
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => [ $this, 'create_item' ],
                'permission_callback' => [ $this, 'manage_permissions_check' ],
                'args'                => [ 'title' => $required_title ],
            ],
        ] );

        register_rest_route( $this->namespace, '/' . $this->rest_base . '/bulk-delete', [
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => [ $this, 'delete_items' ],
            'permission_callback' => [ $this, 'manage_permissions_check' ],
        ] );

        register_rest_route( $this->namespace, '/' . $this->rest_base . '/(?P<id>\d+)', [
            'methods'             => WP_REST_Server::READABLE,
            'callback'            => [ $this, 'get_item' ],
            'permission_callback' => [ $this, 'get_items_permissions_check' ],
            'args'                => [ 'id' => $this->id_arg( __( 'Category id.', 'wedevs-project-manager' ) ) ],
        ] );

        register_rest_route( $this->namespace, '/' . $this->rest_base . '/(?P<id>\d+)/update', [
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => [ $this, 'update_item' ],
            'permission_callback' => [ $this, 'manage_permissions_check' ],
            'args'                => [
                'id'    => $this->id_arg( __( 'Category id.', 'wedevs-project-manager' ) ),
                'title' => $required_title,
            ],
        ] );

        register_rest_route( $this->namespace, '/' . $this->rest_base . '/(?P<id>\d+)/delete', [
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => [ $this, 'delete_item' ],
            'permission_callback' => [ $this, 'manage_permissions_check' ],
            'args'                => [ 'id' => $this->id_arg( __( 'Category id.', 'wedevs-project-manager' ) ) ],
        ] );
    }

    /**
     * Any logged-in user may read categories.
     *
     * @param WP_REST_Request $request Request.
     *
     * @return bool
     */
    public function get_items_permissions_check( $request ) {
        return is_user_logged_in();
    }

    /**
     * PM managers (and admins) manage categories.
     *
     * @param WP_REST_Request $request Request.
     *
     * @return bool
     */
    public function manage_permissions_check( $request ) {
        return wedevs_pm_user_can_access( wedevs_pm_manager_cap_slug() );
    }

    /**
     * GET categories.
     *
     * @param WP_REST_Request $request Request.
     *
     * @return array
     */
    public function get_items( $request ) {
        $type     = (string) $request->get_param( 'type' );
        $where    = $type ? [ 'categorible_type' => $type ] : [];
        $total    = $this->store->count( [ 'where' => $where ] );
        $per_page = (int) $request->get_param( 'per_page' ) ?: 20;
        $per_page = -1 === $per_page ? max( 1, $total ) : $per_page;
        $page     = (int) $request->get_param( 'page' ) ?: 1;

        $categories = $this->store->query( [
            'where'    => $where,
            'per_page' => $per_page,
            'page'     => $page,
        ] );

        return $this->collection_response( array_map( [ __CLASS__, 'prepare_category' ], $categories ), $total, $per_page, $page );
    }

    /**
     * GET categories/{id}.
     *
     * @param WP_REST_Request $request Request.
     *
     * @return array|WP_Error
     */
    public function get_item( $request ) {
        $category = $this->store->read( $request->get_param( 'id' ) );

        if ( ! $category ) {
            return $this->not_found();
        }

        return $this->item_response( self::prepare_category( $category ) );
    }

    /**
     * POST categories.
     *
     * @param WP_REST_Request $request Request.
     *
     * @return array|WP_Error
     */
    public function create_item( $request ) {
        $category = $this->store->read( $this->store->create( $this->fields( $request ) ) );

        if ( ! $category ) {
            return new WP_Error( 'pm_category_not_saved', __( 'The category could not be saved.', 'wedevs-project-manager' ), [ 'status' => 500 ] );
        }

        return $this->item_response( self::prepare_category( $category ), [
            'message' => __( 'A new category has been created successfully.', 'wedevs-project-manager' ),
        ] );
    }

    /**
     * POST categories/{id}/update.
     *
     * @param WP_REST_Request $request Request.
     *
     * @return array|WP_Error
     */
    public function update_item( $request ) {
        $id = (int) $request->get_param( 'id' );

        if ( ! $this->store->read( $id ) ) {
            return $this->not_found();
        }

        $this->store->update( $id, $this->fields( $request ) );

        return $this->item_response( self::prepare_category( $this->store->read( $id ) ), [
            'message' => __( 'A category has been updated successfully.', 'wedevs-project-manager' ),
        ] );
    }

    /**
     * POST categories/{id}/delete.
     *
     * @param WP_REST_Request $request Request.
     *
     * @return array|WP_Error
     */
    public function delete_item( $request ) {
        if ( ! $this->store->delete( $request->get_param( 'id' ) ) ) {
            return $this->not_found();
        }

        return [ 'message' => __( 'A category has been deleted successfully.', 'wedevs-project-manager' ) ];
    }

    /**
     * POST categories/bulk-delete.
     *
     * @param WP_REST_Request $request Request.
     *
     * @return array
     */
    public function delete_items( $request ) {
        $ids = $request->get_param( 'category_ids' );

        $this->store->delete_many( is_array( $ids ) ? $ids : [] );

        return [ 'message' => __( 'All the selected categories has been deleted successfully.', 'wedevs-project-manager' ) ];
    }

    /**
     * A category as the screens read it. Also nested in projects.
     *
     * @param Category $category Category.
     *
     * @return array
     */
    public static function prepare_category( Category $category ) {
        $data = [
            'id'               => $category->get_id(),
            'title'            => html_entity_decode( (string) $category->title, ENT_QUOTES, 'UTF-8' ),
            'description'      => $category->description,
            'categorible_type' => $category->categorible_type,
            'created_at'       => wedevs_pm_format_date( $category->created_at ),
        ];

        $includes = (array) apply_filters( 'wedevs_pm_category_transformer_default_includes', [ 'creator', 'updater' ] );

        foreach ( [ 'creator' => 'created_by', 'updater' => 'updated_by' ] as $key => $column ) {
            if ( in_array( $key, $includes, true ) ) {
                $data[ $key ] = User_Response::item( $category->{$column} );
            }
        }

        return $data;
    }

    /**
     * Writable fields from the request; empty values are left out.
     *
     * @param WP_REST_Request $request Request.
     *
     * @return array
     */
    private function fields( $request ) {
        return array_filter( [
            'title'            => sanitize_text_field( (string) $request->get_param( 'title' ) ),
            'description'      => sanitize_text_field( (string) $request->get_param( 'description' ) ),
            'categorible_type' => sanitize_text_field( (string) $request->get_param( 'categorible_type' ) ),
        ] );
    }

    /**
     * @return WP_Error
     */
    private function not_found() {
        return new WP_Error( 'pm_category_not_found', __( 'Category not found.', 'wedevs-project-manager' ), [ 'status' => 404 ] );
    }
}
