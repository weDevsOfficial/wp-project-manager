<?php

namespace WeDevs\PM\Settings\Controllers;

use WeDevs\PM\Settings\AI\Api_Key;
use WeDevs\PM\Settings\AI\Config as AI_Config;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * @deprecated Routes moved to WeDevs\PM\Settings\REST\AI_Settings_Controller.
 *             Static helpers kept for Pro (AI sub-tasks) and older callers.
 */
class AI_Settings_Controller {

    /**
     * @deprecated Use AI\Config::get_providers().
     *
     * @return array
     */
    public static function get_providers() {
        return AI_Config::get_providers();
    }

    /**
     * @deprecated Use AI\Config::get_models().
     *
     * @return array
     */
    public static function get_models() {
        return AI_Config::get_models();
    }

    /**
     * @deprecated Use AI\Api_Key::decrypt().
     *
     * @param string $encrypted_key Stored value.
     *
     * @return string
     */
    public static function decrypt_api_key_static( $encrypted_key ) {
        return Api_Key::decrypt( $encrypted_key );
    }
}
