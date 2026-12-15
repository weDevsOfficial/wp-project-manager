<?php

namespace WeDevs\PM\Settings\Controllers;

use WeDevs\PM\Settings\DataStore\Settings_Store;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * @deprecated Routes moved to WeDevs\PM\Settings\REST\Settings_Controller.
 *             Kept for Pro (invoice, two-way sync) and AI settings, which call
 *             the static save helper.
 */
class Settings_Controller {

    /**
     * @deprecated Use Settings_Store::save().
     *
     * @param array $data       [ 'key' => ..., 'value' => ... ].
     * @param int   $project_id Project, or 0 for global.
     * @param int   $id         Row id, or 0.
     *
     * @return \WeDevs\PM\Settings\Models\Settings|null
     */
    public static function save_settings( $data, $project_id = 0, $id = 0 ) {
        return Settings_Store::save( $data, $project_id, $id );
    }
}
