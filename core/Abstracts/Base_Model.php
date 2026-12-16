<?php

namespace WeDevs\PM\Core\Abstracts;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * A row of a plugin table. Plain data, no queries: a Data_Store reads and
 * writes it. Columns read as properties ($model->title) so add-ons hooked to
 * wedevs_pm_created/updated/deleting/deleted keep working.
 */
abstract class Base_Model {

    /**
     * Table name without the WordPress prefix.
     */
    const TABLE = '';

    /**
     * Columns a write may set.
     */
    const FIELDS = [];

    /**
     * Whether the table has created_at and updated_at.
     */
    const TIMESTAMPS = true;

    /**
     * @var array
     */
    protected $data = [];

    /**
     * @param array|object $data Row.
     */
    public function __construct( $data = [] ) {
        $this->data = (array) $data;
    }

    /**
     * @return int
     */
    public function get_id() {
        return isset( $this->data['id'] ) ? (int) $this->data['id'] : 0;
    }

    /**
     * @param string $key      Column.
     * @param mixed  $fallback Value when missing.
     *
     * @return mixed
     */
    public function get_prop( $key, $fallback = null ) {
        return array_key_exists( $key, $this->data ) ? $this->data[ $key ] : $fallback;
    }

    /**
     * @param string $key   Column.
     * @param mixed  $value Value.
     *
     * @return void
     */
    public function set_prop( $key, $value ) {
        $this->data[ $key ] = $value;
    }

    /**
     * @return array
     */
    public function to_array() {
        return $this->data;
    }

    /**
     * Table name with the WordPress prefix.
     *
     * @return string
     */
    public static function table() {
        return wedevs_pm_tb_prefix() . static::TABLE;
    }

    /**
     * Same as table(), for add-ons written against the old models.
     *
     * @return string
     */
    public function getTable() {
        return static::table();
    }

    /**
     * @param string $key Column.
     *
     * @return mixed id as an int, as the ORM cast its key; other columns as stored.
     */
    public function __get( $key ) {
        return 'id' === $key ? $this->get_id() : $this->get_prop( $key );
    }

    /**
     * @param string $key Column.
     *
     * @return bool
     */
    public function __isset( $key ) {
        return isset( $this->data[ $key ] );
    }
}
