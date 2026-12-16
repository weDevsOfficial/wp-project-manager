<?php

namespace WeDevs\PM\Core\Permissions;

use WeDevs\PM\Core\Permissions\Permission;
use WP_REST_Request;

abstract class Abstract_Permission implements Permission {
    /**
     * This variable holds an instance of WP_REST_Request.
     *
     * @var Object
     */
    public $request;

    /**
     * Instantiate the $request property.
     *
     * @param WP_REST_Request $request (Current request to the site as
     * WP_REST_Request)
     */
    public function __construct( WP_REST_Request $request ) {
        $this->request = $request;
    }

    /**
     * Check for a specific permission.
     *
     * @return boolean (true if operation is permitted; otherwise false).
     */
    /**
     * Read an ID param as a non-negative int; arrays and objects become 0.
     *
     * @param string $key
     *
     * @return int
     */
    protected function id_param( $key ) {
        return self::to_id( $this->request->get_param( $key ) );
    }

    /**
     * @param mixed $value
     *
     * @return int
     */
    public static function to_id( $value ) {
        return is_scalar( $value ) ? absint( $value ) : 0;
    }

    /**
     * The project the route names: the URL's project_id, else the URL's id
     * (projects/{id}), else the same keys from the request.
     *
     * @return int
     */
    protected function route_project_id() {
        $url = $this->request->get_url_params();

        if ( isset( $url['project_id'] ) ) {
            return self::to_id( $url['project_id'] );
        }

        if ( isset( $url['id'] ) ) {
            return self::to_id( $url['id'] );
        }

        return $this->id_param( 'project_id' ) ?: $this->id_param( 'id' );
    }

    /**
     * true when the current user has the meta capability, else a WP_Error.
     *
     * @param string $cap     A pm_* meta capability (see Core\Caps).
     * @param array  $args    Object id, then project id.
     * @param string $code    Error code.
     * @param string $message Error message.
     *
     * @return true|\WP_Error
     */
    protected function allow( $cap, array $args, $code, $message ) {
        if ( current_user_can( $cap, ...$args ) ) {
            return true;
        }

        return new \WP_Error( $code, $message );
    }

    abstract public function check();
}
