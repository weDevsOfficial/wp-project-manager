<?php

namespace WeDevs\PM\Milestone\Models;

use WeDevs\PM\Core\Abstracts\Base_Model;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * A milestone: a pm_boards row of type milestone. Its due date is the
 * achieve_date row in pm_meta.
 */
class Milestone extends Base_Model {

    const TABLE = 'pm_boards';

    const OVERDUE    = 0;
    const INCOMPLETE = 1;
    const COMPLETE   = 2;

    /**
     * Stored status => name.
     */
    const STATUSES = [
        0 => 'overdue',
        1 => 'incomplete',
        2 => 'complete',
    ];

    const FIELDS = [
        'title',
        'description',
        'order',
        'status',
        'is_private',
        'project_id',
        'created_by',
        'updated_by',
    ];

    /**
     * Status name; an unknown stored value reads as overdue, as before.
     *
     * @return string
     */
    public function status_name() {
        $status = (int) $this->get_prop( 'status' );

        return isset( self::STATUSES[ $status ] ) ? self::STATUSES[ $status ] : self::STATUSES[0];
    }
}
