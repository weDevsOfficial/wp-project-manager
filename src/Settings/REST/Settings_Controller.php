<?php

namespace WeDevs\PM\Settings\REST;

use WP_Error;
use WP_REST_Request;
use WP_REST_Server;
use WeDevs\PM\REST\RestController;
use WeDevs\PM\Settings\Models\Settings;
use WeDevs\PM\Settings\DataStore\Settings_Store;
use WeDevs\PM\Settings\Helper\Settings as Settings_Helper;
use WeDevs\PM\Settings\AI\Api_Key;
use WeDevs\PM\User\Helper\User_Response;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * pm/v2/settings (global, PM admins) and projects/{project_id}/settings
 * (project members read, project managers write).
 */
class Settings_Controller extends RestController {

    /**
     * @var Settings_Store
     */
    private $store;

    public function __construct() {
        parent::__construct();
        $this->store = new Settings_Store();
    }

    /**
     * Register the routes.
     *
     * @return void
     */
    public function register_routes() {
        $project = [ 'project_id' => $this->id_arg( __( 'Project id.', 'wedevs-project-manager' ) ) ];

        register_rest_route( $this->namespace, '/settings', [
            [
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => [ $this, 'get_items' ],
                'permission_callback' => [ $this, 'admin_permissions_check' ],
            ],
            [
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => [ $this, 'update_items' ],
                'permission_callback' => [ $this, 'admin_permissions_check' ],
            ],
        ] );

        register_rest_route( $this->namespace, '/settings/reveal', [
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => [ $this, 'reveal_item' ],
            'permission_callback' => [ $this, 'reveal_permissions_check' ],
        ] );

        register_rest_route( $this->namespace, '/projects/(?P<project_id>\d+)/settings', [
            [
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => [ $this, 'get_items' ],
                'permission_callback' => [ $this, 'view_project_permissions_check' ],
                'args'                => $project,
            ],
            [
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => [ $this, 'update_items' ],
                'permission_callback' => [ $this, 'manage_project_permissions_check' ],
                'args'                => $project,
            ],
        ] );

        register_rest_route( $this->namespace, '/projects/(?P<project_id>\d+)/delete/(?P<id>\d+)/settings', [
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => [ $this, 'delete_item' ],
            'permission_callback' => [ $this, 'manage_project_permissions_check' ],
            'args'                => $project + [ 'id' => $this->id_arg( __( 'Settings row id.', 'wedevs-project-manager' ) ) ],
        ] );
    }

    /**
     * PM admins.
     *
     * @param WP_REST_Request $request Request.
     *
     * @return bool
     */
    public function admin_permissions_check( $request ) {
        return wedevs_pm_user_can_access( wedevs_pm_admin_cap_slug() );
    }

    /**
     * Site administrators only: shows a stored credential in clear text.
     *
     * @param WP_REST_Request $request Request.
     *
     * @return true|WP_Error
     */
    public function reveal_permissions_check( $request ) {
        if ( current_user_can( 'manage_options' ) && $this->admin_permissions_check( $request ) ) {
            return true;
        }

        return false;
    }

    /**
     * @param WP_REST_Request $request Request.
     *
     * @return true|WP_Error
     */
    public function view_project_permissions_check( $request ) {
        if ( current_user_can( 'pm_view_project', $this->url_param( $request, 'project_id' ) ) ) {
            return true;
        }

        return new WP_Error( 'pm_settings', __( 'You have no permission.', 'wedevs-project-manager' ), [ 'status' => 403 ] );
    }

    /**
     * @param WP_REST_Request $request Request.
     *
     * @return true|WP_Error
     */
    public function manage_project_permissions_check( $request ) {
        if ( current_user_can( 'pm_manage_project', $this->url_param( $request, 'project_id' ) ) ) {
            return true;
        }

        return $this->legacy_permission_error( 'project', __( 'You have no permission.', 'wedevs-project-manager' ) );
    }

    /**
     * GET settings, GET projects/{project_id}/settings (optional ?key=).
     *
     * @param WP_REST_Request $request Request.
     *
     * @return array
     */
    public function get_items( $request ) {
        $project_id = (int) $this->url_param( $request, 'project_id' );
        $key        = sanitize_key( (string) $request->get_param( 'key' ) );
        $rows       = $this->store->lookup( $project_id, $key );
        $hide_slack = $project_id && ! current_user_can( 'pm_manage_project', $project_id );
        $prepare    = function ( $row ) use ( $hide_slack ) {
            $data = self::prepare_setting( $row );

            // The Slack webhook URL lets anyone post to the team's channel: only for those who manage the project.
            if ( $hide_slack && 'slack' === $data['key'] ) {
                $data['value'] = null;
            }

            return $data;
        };

        if ( $project_id && $key ) {
            return $rows ? $this->item_response( $prepare( $rows ) ) : [];
        }

        return $this->item_response( array_map( $prepare, $rows ) );
    }

    /**
     * POST settings, POST projects/{project_id}/settings: one row or
     * settings[] rows. An id must name a row of the same scope.
     *
     * @param WP_REST_Request $request Request.
     *
     * @return array|WP_Error
     */
    public function update_items( $request ) {
        $project_id = (int) $this->url_param( $request, 'project_id' );
        $id         = (int) $this->url_param( $request, 'id' );
        $settings   = $request->get_param( 'settings' );
        $data       = $this->extract_non_empty_values( $request );

        // An id from another project, or a global row, must not be overwritten from here.
        if ( $id && ! $this->store->find_in_scope( $id, $project_id ) ) {
            return new WP_Error( 'pm_settings_not_found', __( 'Settings not found.', 'wedevs-project-manager' ), [ 'status' => 404 ] );
        }

        $items = is_array( $settings ) ? $settings : [ $data ];

        // A project route writes only project-scoped keys; global keys belong to the admin route.
        if ( $project_id ) {
            /**
             * Setting keys a project manager may save on projects/{project_id}/settings.
             *
             * @param string[] $keys Keys.
             */
            $allowed = (array) apply_filters( 'wedevs_pm_project_settings_keys', [ 'capabilities', 'slack', 'git_bit', 'label_in_tasks_list' ] );

            foreach ( $items as $item ) {
                $key = is_array( $item ) && isset( $item['key'] ) && is_scalar( $item['key'] ) ? (string) $item['key'] : '';

                if ( ! in_array( $key, $allowed, true ) ) {
                    return new WP_Error( 'pm_settings_invalid_key', __( 'This setting cannot be saved for a project.', 'wedevs-project-manager' ), [ 'status' => 400 ] );
                }
            }
        }

        $invalid = $this->invalid_invoice_email( $items );

        /**
         * Reject a settings save before anything is written. Return a WP_Error to stop it.
         *
         * @param \WP_Error|null $invalid    Error so far, or null.
         * @param array          $items      Settings rows being saved ([ 'key' => ..., 'value' => ... ]).
         * @param int            $project_id Project the settings belong to, or 0.
         */
        $invalid = apply_filters( 'wedevs_pm_settings_validation_error', $invalid, $items, $project_id );

        if ( is_wp_error( $invalid ) ) {
            return $invalid;
        }

        if ( is_array( $settings ) ) {
            $saved = [];

            foreach ( $settings as $row ) {
                // A row id only names one row: bulk rows resolve by key.
                $saved[] = self::prepare_setting( Settings_Store::save( $row, $project_id ) );
            }

            ( new Settings_Helper() )->update_project_permission( $settings, $project_id );
        } else {
            $settings = Settings_Store::save( $data, $project_id, $id );
            $saved    = self::prepare_setting( $settings );
            ( new Settings_Helper() )->update_project_permission( $data, $project_id );
        }

        do_action( 'wedevs_pm_after_save_settings', $settings );

        return $this->item_response( $saved, [
            'message' => __( 'Settings has been changed successfully.', 'wedevs-project-manager' ),
        ] );
    }

    /**
     * POST projects/{project_id}/delete/{id}/settings: only a row of that project.
     *
     * @param WP_REST_Request $request Request.
     *
     * @return array|WP_Error
     */
    public function delete_item( $request ) {
        $row = $this->store->find_in_scope( $this->url_param( $request, 'id' ), $this->url_param( $request, 'project_id' ) );

        if ( ! $row ) {
            return new WP_Error( 'pm_settings_not_found', __( 'Settings not found.', 'wedevs-project-manager' ), [ 'status' => 404 ] );
        }

        $this->store->delete( $row->get_id() );

        return [ 'message' => __( 'Delete settings record', 'wedevs-project-manager' ) ];
    }

    /**
     * POST settings/reveal: one hidden global setting in clear text.
     *
     * @param WP_REST_Request $request Request.
     *
     * @return array|WP_Error
     */
    public function reveal_item( $request ) {
        $key = sanitize_key( (string) $request->get_param( 'key' ) );

        if ( empty( $key ) || ! in_array( $key, Settings::$hideSettings, true ) ) {
            return new WP_Error( 'invalid_key', __( 'Invalid setting key.', 'wedevs-project-manager' ), [ 'status' => 400 ] );
        }

        $row = $this->store->find_global( $key );

        if ( ! $row || empty( $row->value ) ) {
            return [ 'value' => '' ];
        }

        $value = $row->value;

        // AI API keys are encrypted at rest; decrypt for the reveal response only.
        if ( 0 === strpos( $key, 'ai_api_key_' ) ) {
            $decrypted = Api_Key::decrypt( $value );

            if ( '' !== $decrypted ) {
                $value = $decrypted;
            }
        }

        return [ 'key' => $key, 'value' => $value ];
    }

    /**
     * A settings row as the screens read it: hidden keys answer only whether
     * they are set, secret sub-keys are blanked. Clear values come only from
     * reveal_item (manage_options + nonce). Pro's invoice settings use it too.
     *
     * @param Settings $item Row.
     *
     * @return array
     */
    public static function prepare_setting( Settings $item ) {
        $value = $item->value;

        if ( in_array( $item->key, Settings::$hideSettings, true ) ) {
            $value = ! empty( $value );
        }

        $data = [
            'id'         => $item->get_id(),
            'key'        => $item->key,
            'value'      => Settings::redact_secret_subkeys( $item->key, $value ),
            'created_at' => wedevs_pm_format_date( $item->created_at ),
        ];

        $includes = array_merge(
            (array) apply_filters( 'wedevs_pm_setting_transformer_default_includes', [] ),
            array_intersect( [ 'creator', 'updater' ], self::requested_includes() )
        );

        $columns = [ 'creator' => 'created_by', 'updater' => 'updated_by' ];

        foreach ( $includes as $include ) {
            if ( is_string( $include ) && isset( $columns[ $include ] ) ) {
                $data[ $include ] = User_Response::item( $item->{$columns[ $include ]} );
            }
        }

        return $data;
    }

    /**
     * Non-empty request values (the old Request_Filter behaviour).
     *
     * @param WP_REST_Request $request Request.
     *
     * @return array
     */
    private function extract_non_empty_values( $request ) {
        return array_filter( $request->get_params(), function ( $value ) {
            return '' !== $value;
        } );
    }

    private function invalid_invoice_email( $items ) {
        foreach ( (array) $items as $item ) {
            if ( ! is_array( $item ) || ( $item['key'] ?? '' ) !== 'invoice' || ! is_array( $item['value'] ?? null ) ) {
                continue;
            }

            foreach ( [ 'paypal_email', 'paypal_mail' ] as $field ) {
                $email = isset( $item['value'][ $field ] ) ? trim( (string) $item['value'][ $field ] ) : '';
                if ( '' !== $email && ! is_email( $email ) ) {
                    return new \WP_Error( 'pm_invalid_paypal_email', __( 'Enter a valid PayPal email address.', 'wedevs-project-manager' ), [ 'status' => 400 ] );
                }
            }
        }

        return null;
    }
}
