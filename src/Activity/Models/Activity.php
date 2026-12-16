<?php

namespace WeDevs\PM\Activity\Models;

use WeDevs\PM\Core\Abstracts\Base_Model;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * A pm_activities row. meta reads unserialized, as the ORM accessor gave it.
 */
class Activity extends Base_Model {

    const TABLE = 'pm_activities';

    const FIELDS = [
        'actor_id',
        'action',
        'action_type',
        'resource_id',
        'resource_type',
        'meta',
        'project_id',
    ];

    /**
     * @param array|object $data Row.
     */
    public function __construct( $data = [] ) {
        parent::__construct( $data );

        if ( isset( $this->data['id'] ) ) {
            $this->data['id'] = (int) $this->data['id'];
        }

        if ( isset( $this->data['meta'] ) && is_string( $this->data['meta'] ) ) {
            $this->data['meta'] = wedevs_pm_safe_unserialize( $this->data['meta'] );
        }
    }
}
