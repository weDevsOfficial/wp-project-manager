<?php

namespace WeDevs\PM\Common\Models;

use WeDevs\PM\Core\Abstracts\Base_Model;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * A pm_meta row. meta_value reads unserialized, as the ORM accessor gave it.
 */
class Meta extends Base_Model {

    const TABLE = 'pm_meta';

    const FIELDS = [
        'entity_id',
        'entity_type',
        'meta_key', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- pm_meta column, not a WP meta query.
        'meta_value', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- pm_meta column, not a WP meta query.
        'project_id',
        'created_by',
        'updated_by',
    ];

    /**
     * @param array|object $data Row.
     */
    public function __construct( $data = [] ) {
        parent::__construct( $data );

        if ( isset( $this->data['id'] ) ) {
            $this->data['id'] = (int) $this->data['id'];
        }

        if ( isset( $this->data['meta_value'] ) && is_string( $this->data['meta_value'] ) ) {
            $this->data['meta_value'] = wedevs_pm_safe_unserialize( $this->data['meta_value'] );
        }
    }
}
