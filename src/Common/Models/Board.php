<?php

namespace WeDevs\PM\Common\Models;

use WeDevs\PM\Core\Abstracts\Base_Model;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * A pm_boards row of any type (task list, milestone, discussion, kanban column).
 */
class Board extends Base_Model {

    const TABLE = 'pm_boards';

    const FIELDS = [
        'title',
        'description',
        'order',
        'type',
        'status',
        'project_id',
        'created_by',
        'updated_by',
    ];
}
