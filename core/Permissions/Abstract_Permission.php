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

    abstract public function check();
}
