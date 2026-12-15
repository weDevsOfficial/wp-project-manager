<?php
namespace WeDevs\PM\Google_Workspace\Controllers;

use WP_REST_Request;
use WeDevs\PM\Google_Workspace\Google_Service;
use WeDevs\PM\Google_Workspace\Loader;
use WeDevs\PM\REST\RestController;

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Admin-only: site-level Google OAuth credentials + Picker keys.
 */
class Settings_Controller extends RestController {

    /**
     * Register this controller's REST routes (pm/v2).
     *
     * @return void
     */
    public function register_routes() {
        $this->route( 'GET', 'google-workspace/settings', 'get', [ \WeDevs\PM\Core\Permissions\Settings_Page_Access::class ] );
        $this->route( 'POST', 'google-workspace/settings', 'save', [ \WeDevs\PM\Core\Permissions\Settings_Page_Access::class ] );
    }


    public function get( WP_REST_Request $request ) {
        $settings = get_option( 'pm_google_workspace_settings', [] );

        return [
            'data' => [
                'client_id'     => isset( $settings['client_id'] ) ? $settings['client_id'] : '',
                'has_secret'    => ! empty( $settings['client_secret'] ),
                'api_key'       => isset( $settings['api_key'] ) ? $settings['api_key'] : '',
                'app_id'        => isset( $settings['app_id'] ) ? $settings['app_id'] : '',
                'drive_enabled' => Google_Service::drive_enabled(),
                'calendar_enabled' => Google_Service::calendar_master_enabled(),
                'meet_enabled'  => Google_Service::meet_master_enabled(),
                'drive_comments'=> Google_Service::drive_comments_enabled(),
                'configured'    => Google_Service::is_configured(),
                'picker_ready'  => Google_Service::picker_ready(),
                'redirect_uri'  => Loader::redirect_uri(),
            ],
        ];
    }

    public function save( WP_REST_Request $request ) {
        $client_id     = trim( (string) $request->get_param( 'client_id' ) );
        $client_secret = trim( (string) $request->get_param( 'client_secret' ) );

        $settings = get_option( 'pm_google_workspace_settings', [] );

        $settings['client_id']     = sanitize_text_field( $client_id );
        $settings['api_key']       = sanitize_text_field( (string) $request->get_param( 'api_key' ) );
        $settings['app_id']        = sanitize_text_field( (string) $request->get_param( 'app_id' ) );
        $settings['drive_enabled'] = filter_var( $request->get_param( 'drive_enabled' ), FILTER_VALIDATE_BOOLEAN );

        // Preserve drive_comments unless explicitly sent (its own toggle).
        if ( $request->get_param( 'drive_comments' ) !== null ) {
            $settings['drive_comments'] = filter_var( $request->get_param( 'drive_comments' ), FILTER_VALIDATE_BOOLEAN );
        }

        // Only overwrite the secret when a fresh value is sent (UI sends blank to keep).
        // Stored encrypted at rest.
        if ( $client_secret !== '' ) {
            $settings['client_secret'] = Google_Service::encrypt( $client_secret );
        }

        update_option( 'pm_google_workspace_settings', $settings );

        return $this->get( $request );
    }
}
