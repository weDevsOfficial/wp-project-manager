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
     * Global rows: no project. Older saves stored 0 instead of NULL.
     */
    const GLOBAL_ROWS = ' AND ( `project_id` IS NULL OR `project_id` = 0 )';

    /**
     * @var string
     */
    protected $model = Settings::class;

    /**
     * Per request: "project:key" => row or null, for project and global key reads.
     *
     * @var array
     */
    private static $cache = [];

    /**
     * Forget the per-request rows after a write.
     *
     * @return void
     */
    public static function flush() {
        self::$cache = [];
    }

    /**
     * Read one key of many projects in one query for later lookup() calls.
     *
     * @param int[]  $project_ids Project ids.
     * @param string $key         Setting key.
     *
     * @return void
     */
    public function prime( array $project_ids, $key ) {
        $missing = [];

        foreach ( array_unique( array_filter( array_map( 'absint', $project_ids ) ) ) as $project_id ) {
            if ( ! array_key_exists( $project_id . ':' . $key, self::$cache ) ) {
                $missing[] = $project_id;
            }
        }

        if ( ! $missing ) {
            return;
        }

        // Ordered by id like first(), so the first row of a project wins.
        $rows = $this->query( [ 'where' => [ 'project_id' => $missing, 'key' => (string) $key ] ] );

        foreach ( $missing as $project_id ) {
            self::$cache[ $project_id . ':' . $key ] = null;
        }

        foreach ( array_reverse( $rows ) as $row ) {
            self::$cache[ (int) $row->project_id . ':' . $key ] = $row;
        }
    }

    /**
     * @param array $data Column values; value is stored encoded.
     *
     * @return int New id, or 0 on failure.
     */
    public function create( array $data ) {
        self::flush();

        return parent::create( $this->encode( $data ) );
    }

    /**
     * @param int   $id   Row id.
     * @param array $data Changed column values; value is stored encoded.
     *
     * @return bool
     */
    public function update( $id, array $data ) {
        self::flush();

        return parent::update( $id, $this->encode( $data ) );
    }

    /**
     * @param int $id Row id.
     *
     * @return bool
     */
    public function delete( $id ) {
        self::flush();

        return parent::delete( $id );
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
            $cache_key = (int) $project_id . ':' . $key;

            if ( ! array_key_exists( $cache_key, self::$cache ) ) {
                self::$cache[ $cache_key ] = $this->first( [ 'project_id' => $project_id, 'key' => $key ] );
            }

            return self::$cache[ $cache_key ];
        }

        if ( $project_id ) {
            return $this->query( [ 'where' => [ 'project_id' => $project_id ] ] );
        }

        return $this->query( [ 'where' => $key ? [ 'key' => $key ] : [], 'extra' => self::GLOBAL_ROWS ] );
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

        if ( ! $id ) {
            return null;
        }

        return $project_id ? $this->first( [ 'id' => $id, 'project_id' => absint( $project_id ) ] ) : $this->first( [ 'id' => $id ], self::GLOBAL_ROWS );
    }

    /**
     * A global row (no project_id).
     *
     * @param string $key Setting key.
     *
     * @return Settings|null
     */
    public function find_global( $key ) {
        $cache_key = '0:' . $key;

        if ( ! array_key_exists( $cache_key, self::$cache ) ) {
            self::$cache[ $cache_key ] = $this->first( [ 'key' => (string) $key ], self::GLOBAL_ROWS );
        }

        return self::$cache[ $cache_key ];
    }

    /**
     * The global row with this key. Project rows never answer a global read.
     *
     * @param string $key Setting key.
     *
     * @return Settings|null
     */
    public function find_by_key( $key ) {
        return $this->find_global( $key );
    }

    /**
     * Global rows with these keys, by key; a later row wins a duplicate key.
     *
     * @param string[] $keys Setting keys.
     *
     * @return Settings[]
     */
    public function by_keys( array $keys ) {
        $rows = [];

        foreach ( $this->query( [ 'where' => [ 'key' => array_values( $keys ) ], 'extra' => self::GLOBAL_ROWS ] ) as $row ) {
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

        self::flush();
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

        // Only the key and value are the caller's; the row's scope comes from the route.
        $data  = array_intersect_key( (array) $data, [ 'key' => 1, 'value' => 1 ] );
        $scope = $project_id ? '' : self::GLOBAL_ROWS;

        if ( intval( $id ) ) {
            $where = [ 'key' => $key, 'id' => intval( $id ) ];
        } else {
            $where = $project_id ? [ 'key' => $key, 'project_id' => $project_id ] : [ 'key' => $key ];
        }

        if ( $project_id ) {
            $where['project_id'] = $project_id;
            $data['project_id']  = $project_id;
        }

        $settings = $store->first( $where, $scope ) ?: $store->read( $store->create( $where ) );

        if ( ! $settings ) {
            return null;
        }

        if ( isset( $data['value'] ) ) {
            $data['value'] = Settings::keep_secret_subkeys( $key, $data['value'], $settings->value );
            $data['value'] = Settings::keep_admin_subkeys( $key, $data['value'], $settings->value );
        }

        // Default invoice terms are rich text now; keep them to post-safe HTML.
        if ( 'invoice' === $key && is_array( $data['value'] ?? null ) && isset( $data['value']['default_notes'] ) ) {
            $data['value']['default_notes'] = wp_kses_post( (string) $data['value']['default_notes'] );
        }

        $store->update( $settings->get_id(), $data );

        return $store->read( $settings->get_id() );
    }

    /**
     * @param array  $where Column values.
     * @param string $extra Prepared condition from code (" AND ..."), or ''.
     *
     * @return Settings|null
     */
    private function first( array $where, $extra = '' ) {
        $found = $this->query( [ 'where' => $where, 'extra' => $extra, 'per_page' => 1 ] );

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
