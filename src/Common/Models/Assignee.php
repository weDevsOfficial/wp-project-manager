<?php

namespace WeDevs\PM\Common\Models;

use WeDevs\PM\Core\Abstracts\Base_Model;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * A pm_assignees row: a user assigned to a task.
 */
class Assignee extends Base_Model {

    const TABLE = 'pm_assignees';

    const FIELDS = [
        'task_id',
        'assigned_to',
        'status',
        'assigned_at',
        'started_at',
        'completed_at',
        'created_by',
        'updated_by',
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
    }
}
