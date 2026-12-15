<?php

namespace WeDevs\PM\Imports\Models;

use WeDevs\PM\Core\Abstracts\Base_Model;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * A pm_imports row: a remote (Trello) id mapped to the local item made from it.
 */
class Import extends Base_Model {

    const TABLE = 'pm_imports';

    const FIELDS = [
        'type',
        'remote_id',
        'local_id',
        'creator_id',
        'source',
    ];
}
