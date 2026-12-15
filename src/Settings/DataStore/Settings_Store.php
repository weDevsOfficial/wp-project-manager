<?php

namespace WeDevs\PM\Settings\DataStore;

use WeDevs\PM\Settings\Models\Settings;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Settings persistence (pm_settings): global rows have no project_id.
 */
class Settings_Store {

    /**
     * Rows for a read: one project key, all rows of a key, a project's rows,
     * or the global rows.
     *
     * @param int    $project_id Project, or 0.
     * @param string $key        Setting key, or ''.
     *
     * @return Settings|\Illuminate\Support\Collection|null
     */
    public function read( $project_id, $key ) {
        if ( $project_id && $key ) {
            return Settings::where( 'project_id', $project_id )->where( 'key', $key )->first();
        }

        if ( $key ) {
            return Settings::where( 'key', $key )->get();
        }

        if ( $project_id ) {
            return Settings::where( 'project_id', $project_id )->get();
        }

        return Settings::whereNull( 'project_id' )->get();
    }

    /**
     * A row by id, only when it belongs to $project_id (0 = global rows).
     *
     * @param int $id         Row id.
     * @param int $project_id Project, or 0 for global.
     *
     * @return Settings|null
     */
    public function find_in_scope( $id, $project_id ) {
        $query = Settings::where( 'id', $id );

        return $project_id ? $query->where( 'project_id', $project_id )->first() : $query->whereNull( 'project_id' )->first();
    }

    /**
     * A global hidden setting row (integration credential).
     *
     * @param string $key Setting key.
     *
     * @return Settings|null
     */
    public function find_global( $key ) {
        return Settings::where( 'key', $key )->whereNull( 'project_id' )->first();
    }

    /**
     * Create or update one setting row. Public API used by Pro (invoice,
     * two-way sync) through Settings_Controller::save_settings().
     *
     * @param array $data       [ 'key' => ..., 'value' => ... ].
     * @param int   $project_id Project, or 0 for global.
     * @param int   $id         Row id to update, or 0.
     *
     * @return Settings
     */
    public static function save( $data, $project_id = 0, $id = 0 ) {
        $add_more = ! empty( $data['value']['settings_add_more_value'] ) && ( $data['value']['settings_add_more_value'] == 'data_continue' ) ? true : false; 
        
        if ( $add_more ) {
            return Settings::create([
                'key'        => $data['key'],
                'project_id' => $project_id,
                'value'      => $data['value']['data']
            ]);
        }

        if ( intval( $id ) ) {
            $settings = Settings::firstOrCreate([
                'key' => $data['key'],
                'id' => $id
            ]);
        } else if ( $project_id ) {
            $settings = Settings::firstOrCreate([
                'key' => $data['key'],
                'project_id' => $project_id
            ]);
            // Ensure project_id is in the data array for update_model
            $data['project_id'] = $project_id;
        } else {
            $settings = Settings::firstOrCreate([
                'key' => $data['key']
            ]);
        }

        if ( isset( $data['value'] ) ) {
            $data['value'] = Settings::keep_secret_subkeys( $data['key'], $data['value'], $settings->value );
        }

        // Default invoice terms are rich text now; keep them to post-safe HTML.
        if ( 'invoice' === $data['key'] && is_array( $data['value'] ?? null ) && isset( $data['value']['default_notes'] ) ) {
            $data['value']['default_notes'] = wp_kses_post( (string) $data['value']['default_notes'] );
        }

        $settings->update_model( $data );
        
        return $settings;
    }

    /**
     * @param Settings $settings Row.
     *
     * @return void
     */
    public function delete( Settings $settings ) {
        $settings->delete();
    }
}
