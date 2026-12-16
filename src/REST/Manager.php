<?php

namespace WeDevs\PM\REST;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Registers the REST controllers that run on the WordPress REST API.
 *
 * Every pm/v2 route is registered by one of these controllers.
 */
class Manager {

    /**
     * Controller classes.
     *
     * @var string[]
     */
    const CONTROLLERS = [
        \WeDevs\PM\Category\REST\Categories_Controller::class,
        \WeDevs\PM\Role\REST\Roles_Controller::class,
        \WeDevs\PM\User\REST\Users_Controller::class,
        \WeDevs\PM\Settings\REST\Task_Types_Controller::class,
        \WeDevs\PM\Settings\REST\Settings_Controller::class,
        \WeDevs\PM\Settings\REST\AI_Settings_Controller::class,
        \WeDevs\PM\Project\Controllers\Project_Controller::class,
        \WeDevs\PM\Task_List\Controllers\Task_List_Controller::class,
        \WeDevs\PM\Task\Controllers\Task_Controller::class,
        \WeDevs\PM\Milestone\Controllers\Milestone_Controller::class,
        \WeDevs\PM\Discussion_Board\Controllers\Discussion_Board_Controller::class,
        \WeDevs\PM\Comment\Controllers\Comment_Controller::class,
        \WeDevs\PM\File\Controllers\File_Controller::class,
        \WeDevs\PM\Activity\Controllers\Activity_Controller::class,
        \WeDevs\PM\My_Task\Controllers\MyTask_Controller::class,
        \WeDevs\PM\Search\Controllers\Search_Controller::class,
        \WeDevs\PM\Dashboard\Controllers\Dashboard_Controller::class,
        \WeDevs\PM\Kanban\Controllers\Kanboard_Controller::class,
        \WeDevs\PM\GitHub\Controllers\GitHub_Preview_Controller::class,
        \WeDevs\PM\Loom\Controllers\Loom_Preview_Controller::class,
        \WeDevs\PM\Notion\Controllers\Notion_Preview_Controller::class,
        \WeDevs\PM\Imports\Controllers\Trello_Controller::class,
        \WeDevs\PM\Pusher\Src\Controllers\Pusher_Controller::class,
        \WeDevs\PM\Google_Workspace\Controllers\Settings_Controller::class,
        \WeDevs\PM\Google_Workspace\Controllers\OAuth_Controller::class,
        \WeDevs\PM\Google_Workspace\Controllers\Drive_Controller::class,
    ];

    /**
     * Hook route registration.
     *
     * @return void
     */
    public static function register() {
        add_action( 'rest_api_init', [ __CLASS__, 'register_routes' ] );
        add_filter( 'rest_request_before_callbacks', [ __CLASS__, 'share_request' ], 10, 3 );

        $router = \WeDevs\PM\Core\Router\WP_Router::class;

        // Keep PHP notices out of JSON bodies when display_errors is on.
        add_filter( 'rest_pre_dispatch', [ $router, 'silence_error_display' ], 10, 3 );
        // Plugin responses are uncacheable (hosts and CDNs rewrite wp-json caching),
        // also for handlers that answer with wp_send_json_*() and exit.
        add_filter( 'rest_post_dispatch', [ $router, 'send_nocache_headers' ], 10, 3 );
        add_filter( 'rest_pre_dispatch', [ $router, 'send_early_nocache_headers' ], 10, 3 );
        add_filter( 'rest_pre_dispatch', [ $router, 'refuse_url_nonce_writes' ], 10, 3 );

        // Per-request caches must not outlive a write in the same request.
        foreach ( [ 'wedevs_pm_created', 'wedevs_pm_updated', 'wedevs_pm_deleted', 'wedevs_pm_after_save_settings', 'profile_update', 'set_user_role' ] as $hook ) {
            add_action( $hook, [ __CLASS__, 'flush_caches' ] );
        }

        add_action( 'wedevs_pm_created', [ \WeDevs\PM\Common\Privacy::class, 'sync_flag' ] );
        add_action( 'wedevs_pm_updated', [ \WeDevs\PM\Common\Privacy::class, 'sync_flag' ], 10, 2 );
    }

    /**
     * @return void
     */
    public static function flush_caches() {
        \WeDevs\PM\Common\Privacy::flush();
        \WeDevs\PM\User\Helper\User_Response::flush();
        \WeDevs\PM\User\DataStore\User_Role_Store::flush();
        \WeDevs\PM\Role\DataStore\Role_Store::flush();
        \WeDevs\PM\Settings\DataStore\Settings_Store::flush();
    }

    /**
     * Keep the current plugin request (pm/v2, pm-pro/v2) in WP_Router::$request,
     * where the ?with= includes are read.
     *
     * @param mixed            $response Response so far (passed through).
     * @param array            $handler  Route handler.
     * @param \WP_REST_Request $request  Request.
     *
     * @return mixed
     */
    public static function share_request( $response, $handler, $request ) {
        $route = ltrim( $request->get_route(), '/' );

        foreach ( (array) apply_filters( 'wedevs_pm_rest_namespaces', [ wedevs_pm_api_namespace() ] ) as $namespace ) {
            if ( 0 === strpos( $route, $namespace . '/' ) ) {
                \WeDevs\PM\Core\Router\WP_Router::$request = $request;
                break;
            }
        }

        return $response;
    }

    /**
     * Register every controller's routes.
     *
     * @return void
     */
    public static function register_routes() {
        foreach ( apply_filters( 'wedevs_pm_rest_controllers', self::CONTROLLERS ) as $controller ) {
            ( new $controller() )->register_routes();
        }
    }
}
