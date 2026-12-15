<?php

namespace WeDevs\PM\REST;

use WP_Error;
use WP_REST_Controller;
use WP_REST_Request;
use WeDevs\PM\Common\Traits\Transformer_Manager;
use WeDevs\PM\Core\Router\WP_Router;
use WeDevs\PM\Core\Router\Uri_Parser;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Base for Project Manager REST controllers on the WordPress REST API.
 *
 * Controllers extend WP_REST_Controller directly and register their own
 * routes in register_routes(). This base fixes the namespace (pm/v2), gives
 * typed id arguments, and turns meta capabilities (see Core\Caps) into
 * permission callbacks that answer 401/403 like the old router did.
 */
abstract class RestController extends WP_REST_Controller {

    use Transformer_Manager;

    /**
     * Set the pm/v2 namespace.
     */
    public function __construct() {
        $this->namespace = wedevs_pm_api_namespace();
    }

    /**
     * Register a route with the permission classes, validator and sanitizer
     * this plugin's routes have always used (same checks, errors and args).
     * `{name}` placeholders become digit-only route parameters.
     *
     * @param string      $http_verb   GET, POST, PUT, DELETE, PATCH.
     * @param string      $uri         e.g. 'projects/{project_id}/tasks'.
     * @param string|callable $method   Method of this controller, or a helper callable.
     * @param array       $permissions Permission class names.
     * @param string|null $validator   Validator class name.
     * @param string|null $sanitizer   Sanitizer class name.
     *
     * @return void
     */
    protected function route( $http_verb, $uri, $method, array $permissions, $validator = null, $sanitizer = null ) {
        ( new WP_Router() )->register_route(
            $http_verb,
            ( new Uri_Parser() )->convert_to_wp_uri( $uri ),
            is_array( $method ) ? $method : [ $this, $method ],
            $permissions,
            $validator,
            $sanitizer,
            $this->route_namespace()
        );
    }

    /**
     * REST namespace for route(); Pro controllers answer pm-pro/v2.
     *
     * @return string
     */
    protected function route_namespace() {
        return wedevs_pm_api_namespace();
    }

    /**
     * One resource: { ...$extra, data: {...} }.
     *
     * @param array $data  Prepared item.
     * @param array $extra Top-level keys, such as message.
     *
     * @return array
     */
    protected function item_response( array $data, array $extra = [] ) {
        return array_merge( $extra, [ 'data' => $data ] );
    }

    /**
     * A page of resources: { data: [...], meta: { pagination } }.
     *
     * @param array $items    Prepared items of this page.
     * @param int   $total    Rows across all pages.
     * @param int   $per_page Page size.
     * @param int   $page     1-based page.
     * @param array $extra    Top-level keys.
     *
     * @return array
     */
    protected function collection_response( array $items, $total, $per_page, $page, array $extra = [] ) {
        return array_merge( $extra, [
            'data' => array_values( $items ),
            'meta' => [ 'pagination' => self::pagination( $total, count( $items ), $per_page, $page ) ],
        ] );
    }

    /**
     * Pagination meta in the shape the screens read.
     *
     * @param int    $total     Rows across all pages.
     * @param int    $count     Rows on this page.
     * @param int    $per_page  Page size.
     * @param int    $page      1-based page.
     * @param string $page_name Query key in the previous/next links.
     *
     * @return array
     */
    public static function pagination( $total, $count, $per_page, $page, $page_name = 'page' ) {
        $per_page    = max( 1, (int) $per_page );
        $page        = max( 1, (int) $page );
        $total_pages = max( 1, (int) ceil( $total / $per_page ) );
        $links       = [];

        if ( $page > 1 ) {
            $links['previous'] = '/?' . $page_name . '=' . ( $page - 1 );
        }

        if ( $page < $total_pages ) {
            $links['next'] = '/?' . $page_name . '=' . ( $page + 1 );
        }

        return [
            'total'        => (int) $total,
            'count'        => (int) $count,
            'per_page'     => $per_page,
            'current_page' => $page,
            'total_pages'  => $total_pages,
            'links'        => $links,
        ];
    }

    /**
     * Top-level include names asked for with ?with=a,b.c, read the way
     * Transformer_Manager::get_response() handed them to Fractal.
     *
     * @return string[]
     */
    public static function requested_includes() {
        $query = WP_Router::$request ? WP_Router::$request->get_query_params() : [];
        $with  = isset( $query['with'] ) ? sanitize_text_field( wp_unslash( $query['with'] ) ) : '';

        if ( '' === $with ) {
            return [];
        }

        return array_values( array_unique( array_map( function ( $include ) {
            return explode( '.', explode( ':', $include, 2 )[0] )[0];
        }, explode( ',', $with ) ) ) );
    }

    /**
     * Includes a resource at $scope gets: its default includes (through their
     * filter) and those of $available asked for with ?with= at that path, as
     * Fractal picked them.
     *
     * @param string   $filter    The *_transformer_default_includes filter.
     * @param string[] $defaults  Default includes.
     * @param string[] $available Includes given only on request.
     * @param string   $scope     Include path of the resource, e.g. 'comments.' inside a task.
     *
     * @return string[]
     */
    public static function includes( $filter, array $defaults, array $available, $scope = '' ) {
        $includes = (array) apply_filters( $filter, $defaults ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- the old transformer filter names.
        $paths    = self::include_paths();

        foreach ( $available as $include ) {
            if ( in_array( $scope . $include, $paths, true ) ) {
                $includes[] = $include;
            }
        }

        return array_values( array_unique( $includes ) );
    }

    /**
     * Serialize a Fractal resource nested at $scope (a still-ORM include such
     * as a milestone's task lists), with the ?with= paths under that scope.
     *
     * @param \League\Fractal\Resource\ResourceInterface $resource Resource.
     * @param string                                     $scope    Include path, e.g. 'task_lists.'.
     *
     * @return array
     */
    public static function fractal( $resource, $scope ) {
        $manager  = new \League\Fractal\Manager();
        $includes = [];

        foreach ( self::include_paths() as $path ) {
            if ( 0 === strpos( $path, $scope ) && strlen( $path ) > strlen( $scope ) ) {
                $includes[] = substr( $path, strlen( $scope ) );
            }
        }

        $manager->setSerializer( new \League\Fractal\Serializer\DataArraySerializer() );
        $manager->parseIncludes( $includes );

        return $manager->createData( $resource )->toArray();
    }

    /**
     * Every include path asked for with ?with=, parents included ('a.b' gives
     * 'a' and 'a.b'), parsed the way Fractal's Manager::parseIncludes() did.
     *
     * @return string[]
     */
    public static function include_paths() {
        $query = WP_Router::$request ? WP_Router::$request->get_query_params() : [];
        $with  = isset( $query['with'] ) ? sanitize_text_field( wp_unslash( $query['with'] ) ) : '';
        $paths = [];

        if ( '' === $with ) {
            return $paths;
        }

        foreach ( explode( ',', $with ) as $include ) {
            $parts = array_slice( explode( '.', explode( ':', $include, 2 )[0] ), 0, 10 );

            for ( $i = 1; $i <= count( $parts ); $i++ ) {
                $paths[] = implode( '.', array_slice( $parts, 0, $i ) );
            }
        }

        return array_values( array_unique( $paths ) );
    }

    /**
     * A request value where the URL wins: on GET, WordPress lets ?project_id=
     * or a body value override the path, so a check and a handler could read
     * different objects.
     *
     * @param \WP_REST_Request $request Request.
     * @param string           $key     Param name.
     *
     * @return mixed
     */
    protected function url_param( $request, $key ) {
        $url = $request->get_url_params();

        return array_key_exists( $key, $url ) ? $url[ $key ] : $request->get_param( $key );
    }

    /**
     * A required positive integer route argument.
     *
     * @param string $description Shown in the REST index.
     *
     * @return array
     */
    protected function id_arg( $description ) {
        return [
            'description'       => $description,
            'type'              => 'integer',
            'minimum'           => 1,
            'required'          => true,
            'sanitize_callback' => 'absint',
        ];
    }

    /**
     * A required text argument with the module's own "required" message.
     *
     * @param string $message Error shown when the value is empty.
     *
     * @return array
     */
    protected function required_text_arg( $message ) {
        return [
            'type'              => 'string',
            'required'          => true,
            'sanitize_callback' => function ( $value ) {
                return sanitize_text_field( trim( (string) $value ) );
            },
            'validate_callback' => function ( $value ) use ( $message ) {
                return '' !== trim( (string) $value ) ? true : new WP_Error( 'rest_invalid_param', $message );
            },
        ];
    }

    /**
     * A denial in the body the old route table sent when a permission class
     * returned a WP_Error: { code: "errors", message: [...], ... }. Kept for
     * API clients (the mobile app) that read it.
     *
     * @param string     $code    Inner error code.
     * @param string     $message Message.
     * @param array|null $data    Inner error data.
     *
     * @return WP_Error
     */
    protected function legacy_permission_error( $code, $message, $data = null ) {
        $error = null === $data ? new WP_Error( $code, $message ) : new WP_Error( $code, $message, $data );

        return ( new WP_Router() )->merge_permission_error( [ $error ] );
    }

    /**
     * Permission result for a meta capability (Core\Caps) or a primitive one.
     *
     * @param string $cap  Capability.
     * @param mixed  ...$args Object id, project id.
     *
     * @return bool
     */
    protected function can( $cap, ...$args ) {
        if ( current_user_can( $cap, ...$args ) ) {
            return true;
        }

        // false gives WordPress's rest_forbidden body, the one these routes always
        // answered with (the mobile app reads it).
        return false;
    }

    /**
     * Logged-in users only.
     *
     * @return bool
     */
    public function logged_in_permission() {
        if ( is_user_logged_in() ) {
            return true;
        }

        // false gives WordPress's rest_forbidden body, the one these routes always
        // answered with (the mobile app reads it).
        return false;
    }
}
