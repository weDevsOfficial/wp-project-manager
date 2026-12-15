<?php

namespace WeDevs\PM\Settings\DataStore;

use WeDevs\PM\Settings\Models\Settings;
use WeDevs\PM\Core\Abstracts\Base_Store;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Settings persistence (pm_settings): global rows have no project_id.
 */
class Settings_Store extends Base_Store {

    /**
     * @var string
     */
    protected $model = Settings::class;

    /**
     * @param array $data Column values; value is stored encoded.
     *
     * @return int New id, or 0 on failure.
     */
    public function create( array $data ) {
        return parent::create( $this->encode( $data ) );
    }

    /**
     * @param int   $id   Row id.
     * @param array $data Changed column values; value is stored encoded.
     *
     * @return bool
     */
    public function update( $id, array $data ) {
        return parent::update( $id, $this->encode( $data ) );
    }

    /**
     * Rows for a read: one project key, all rows of a key, a project's rows,
     * or the global rows.
     *
     * @param int    $project_id Project, or 0.
     * @param string $key        Setting key, or ''.
     *
     * @return Settings|Settings[]|null One row (or null) when both are given.
     */
    public function lookup( $project_id, $key ) {
        if ( $project_id && $key ) {
            return $this->first( [ 'project_id' => $project_id, 'key' => $key ] );
        }

        if ( $key ) {
            return $this->query( [ 'where' => [ 'key' => $key ] ] );
        }

        return $this->query( [ 'where' => [ 'project_id' => $project_id ? $project_id : null ] ] );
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
        $id = is_scalar( $id ) ? absint( $id ) : 0;

        return $id ? $this->first( [ 'id' => $id, 'project_id' => $project_id ? absint( $project_id ) : null ] ) : null;
    }

    /**
     * A global row (no project_id).
     *
     * @param string $key Setting key.
     *
     * @return Settings|null
     */
    public function find_global( $key ) {
        return $this->first( [ 'key' => (string) $key, 'project_id' => null ] );
    }

    /**
     * The first row with this key, global or not.
     *
     * @param string $key Setting key.
     *
     * @return Settings|null
     */
    public function find_by_key( $key ) {
        return $this->first( [ 'key' => (string) $key ] );
    }

    /**
     * Rows with these keys, by key; a later row wins a duplicate key.
     *
     * @param string[] $keys Setting keys.
     *
     * @return Settings[]
     */
    public function by_keys( array $keys ) {
        $rows = [];

        foreach ( $this->query( [ 'where' => [ 'key' => array_values( $keys ) ] ] ) as $row ) {
            $rows[ $row->key ] = $row;
        }

        return $rows;
    }

    /**
     * The first row matching $where, created from it when missing.
     *
     * @param array $where Column values.
     *
     * @return Settings|null
     */
    public function first_or_create( array $where ) {
        return $this->first( $where ) ?: $this->read( $this->create( $where ) );
    }

    /**
     * Update the first row matching $where with $values, or create it.
     *
     * @param array $where  Column values to find the row.
     * @param array $values Column values to write.
     *
     * @return Settings|null
     */
    public function update_or_create( array $where, array $values ) {
        $row = $this->first( $where );

        if ( ! $row ) {
            return $this->read( $this->create( $where + $values ) );
        }

        $this->update( $row->get_id(), $values );

        return $this->read( $row->get_id() );
    }

    /**
     * Delete a project's rows. A project delete never fired per-row hooks.
     *
     * @param int $project_id Project id.
     *
     * @return void
     */
    public function delete_for_project( $project_id ) {
        global $wpdb;

        $table = esc_sql( Settings::table() );

        $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE project_id = %d", $project_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table escaped.
    }

    /**
     * Create or update one setting row. Public API used by Pro (invoice,
     * two-way sync) through Settings_Controller::save_settings().
     *
     * @param array $data       [ 'key' => ..., 'value' => ... ].
     * @param int   $project_id Project, or 0 for global.
     * @param int   $id         Row id to update, or 0.
     *
     * @return Settings|null
     */
    public static function save( $data, $project_id = 0, $id = 0 ) {
        $store    = new self();
        $key      = isset( $data['key'] ) && is_scalar( $data['key'] ) ? (string) $data['key'] : '';
        $add_more = ! empty( $data['value']['settings_add_more_value'] ) && ( $data['value']['settings_add_more_value'] == 'data_continue' ) ? true : false;

        if ( $add_more ) {
            return $store->read( $store->create( [
                'key'        => $key,
                'project_id' => $project_id,
                'value'      => $data['value']['data'],
            ] ) );
        }

        if ( intval( $id ) ) {
            $where = [ 'key' => $key, 'id' => intval( $id ) ];
        } elseif ( $project_id ) {
            $where = [ 'key' => $key, 'project_id' => $project_id ];

            $data['project_id'] = $project_id;
        } else {
            $where = [ 'key' => $key ];
        }

        $settings = $store->first_or_create( $where );

        if ( ! $settings ) {
            return null;
        }

        if ( isset( $data['value'] ) ) {
            $data['value'] = Settings::keep_secret_subkeys( $key, $data['value'], $settings->value );
        }

        // Default invoice terms are rich text now; keep them to post-safe HTML.
        if ( 'invoice' === $key && is_array( $data['value'] ?? null ) && isset( $data['value']['default_notes'] ) ) {
            $data['value']['default_notes'] = wp_kses_post( (string) $data['value']['default_notes'] );
        }

        $store->update( $settings->get_id(), $data );

        return $store->read( $settings->get_id() );
    }

    /**
     * @param array $where Column values.
     *
     * @return Settings|null
     */
    private function first( array $where ) {
        $found = $this->query( [ 'where' => $where, 'per_page' => 1 ] );

        return $found ? $found[0] : null;
    }

    /**
     * @param array $data Column values.
     *
     * @return array With value encoded for storage.
     */
    private function encode( array $data ) {
        if ( array_key_exists( 'value', $data ) ) {
            $data['value'] = Settings::encode_value( $data['value'] );
        }

        return $data;
    }
}
