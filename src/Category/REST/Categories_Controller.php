<?php

namespace WeDevs\PM\Category\REST;

use WP_Error;
use WP_REST_Request;
use WP_REST_Server;
use League\Fractal\Resource\Item;
use League\Fractal\Resource\Collection;
use League\Fractal\Pagination\IlluminatePaginatorAdapter;
use Illuminate\Pagination\Paginator;
use WeDevs\PM\REST\RestController;
use WeDevs\PM\Category\DataStore\Category_Store;
use WeDevs\PM\Category\Transformers\Category_Transformer;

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
        $per_page = (int) $request->get_param( 'per_page' );
        $page     = (int) $request->get_param( 'page' );
        $page     = $page ?: 1;

        Paginator::currentPageResolver( function () use ( $page ) {
            return $page;
        } );

        $categories = $this->store->paginate( (string) $request->get_param( 'type' ), $per_page ?: 20, $page );

        $resource = new Collection( $categories->getCollection(), new Category_Transformer() );
        $resource->setPaginator( new IlluminatePaginatorAdapter( $categories ) );

        return $this->get_response( $resource );
    }

    /**
     * GET categories/{id}.
     *
     * @param WP_REST_Request $request Request.
     *
     * @return array|WP_Error
     */
    public function get_item( $request ) {
        $category = $this->store->find( $request->get_param( 'id' ) );

        if ( ! $category ) {
            return $this->not_found();
        }

        return $this->get_response( new Item( $category, new Category_Transformer() ) );
    }

    /**
     * POST categories.
     *
     * @param WP_REST_Request $request Request.
     *
     * @return array
     */
    public function create_item( $request ) {
        $category = $this->store->create( $this->fields( $request ) );

        return $this->get_response( new Item( $category, new Category_Transformer() ), [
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
        $category = $this->store->find( $request->get_param( 'id' ) );

        if ( ! $category ) {
            return $this->not_found();
        }

        $category = $this->store->update( $category, $this->fields( $request ) );

        return $this->get_response( new Item( $category, new Category_Transformer() ), [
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
        $category = $this->store->find( $request->get_param( 'id' ) );

        if ( ! $category ) {
            return $this->not_found();
        }

        $this->store->delete( $category );

        return $this->get_response( false, [
            'message' => __( 'A category has been deleted successfully.', 'wedevs-project-manager' ),
        ] );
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
        $ids = is_array( $ids ) ? array_filter( array_map( 'absint', $ids ) ) : [];

        if ( $ids ) {
            $this->store->delete_many( $ids );
        }

        return $this->get_response( false, [
            'message' => __( 'All the selected categories has been deleted successfully.', 'wedevs-project-manager' ),
        ] );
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
