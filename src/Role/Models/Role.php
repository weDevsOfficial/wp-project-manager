<?php

namespace WeDevs\PM\Role\Models;

use WeDevs\PM\Core\Abstracts\Base_Model;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * A project role (pm_roles): manager, co-worker, client or custom.
 */
class Role extends Base_Model {

    const TABLE = 'pm_roles';

    const FIELDS = [
        'title',
        'description',
        'slug',
        'status',
        'created_by',
        'updated_by',
    ];
}
