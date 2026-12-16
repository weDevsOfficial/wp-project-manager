<?php

namespace WeDevs\PM\Settings\Models;

use WeDevs\PM\Core\Abstracts\Base_Model;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * A task type (pm_task_types).
 */
class Task_Types extends Base_Model {

    const TABLE = 'pm_task_types';

    const TIMESTAMPS = false;

    const FIELDS = [
        'title',
        'description',
        'type',
        'status',
        'created_by',
        'updated_by',
    ];
}
