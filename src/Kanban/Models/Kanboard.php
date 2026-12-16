<?php

namespace WeDevs\PM\Kanban\Models;

use WeDevs\PM\Core\Abstracts\Base_Model;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * A kanban column: a pm_boards row of type kanboard. Its automation and
 * header_background live in pm_meta (entity_type kanboard).
 */
class Kanboard extends Base_Model {

    const TABLE = 'pm_boards';

    const FIELDS = [
        'title',
        'description',
        'order',
        'project_id',
        'created_by',
        'updated_by',
    ];
}
