<?php

namespace WeDevs\PM\Discussion_Board\Models;

use WeDevs\PM\Core\Abstracts\Base_Model;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * A discussion: a pm_boards row of type discussion_board.
 */
class Discussion_Board extends Base_Model {

    const TABLE = 'pm_boards';

    const FIELDS = [
        'title',
        'description',
        'order',
        'is_private',
        'project_id',
        'created_by',
        'updated_by',
    ];
}
