<?php

namespace WeDevs\PM\Settings\Models;

use WeDevs\PM\Core\Abstracts\Base_Model;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * A task's type (pm_task_type_task): one row per task, keyed by task_id.
 */
class Task_Type_Task extends Base_Model {

    const TABLE = 'pm_task_type_task';

    const TIMESTAMPS = false;

    const FIELDS = [
        'type_id',
        'task_id',
        'list_id',
        'project_id',
    ];
}
