<?php

namespace WeDevs\PM\REST;

use WP_Error;
use WP_REST_Controller;
use WP_REST_Request;
use WeDevs\PM\Common\Traits\Transformer_Manager;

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
     * Permission result for a meta capability (Core\Caps) or a primitive one.
     *
     * @param string $cap  Capability.
     * @param mixed  ...$args Object id, project id.
     *
     * @return true|WP_Error
     */
    protected function can( $cap, ...$args ) {
        if ( current_user_can( $cap, ...$args ) ) {
            return true;
        }

        return new WP_Error(
            'pm_forbidden',
            __( 'You have no permission.', 'wedevs-project-manager' ),
            [ 'status' => rest_authorization_required_code() ]
        );
    }

    /**
     * Logged-in users only.
     *
     * @return true|WP_Error
     */
    public function logged_in_permission() {
        if ( is_user_logged_in() ) {
            return true;
        }

        return new WP_Error(
            'pm_forbidden',
            __( 'You have no permission.', 'wedevs-project-manager' ),
            [ 'status' => rest_authorization_required_code() ]
        );
    }
}
