<?php

namespace WeDevs\PM\REST;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Registers the REST controllers that run on the WordPress REST API.
 *
 * Modules move here from the old router (routes/*.php) one at a time.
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
    ];

    /**
     * Hook route registration.
     *
     * @return void
     */
    public static function register() {
        add_action( 'rest_api_init', [ __CLASS__, 'register_routes' ] );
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
