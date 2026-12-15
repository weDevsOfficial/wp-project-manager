<?php

namespace WeDevs\PM\User\Models;

use WeDevs\PM\Core\Abstracts\Base_Model;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * A user's role in a project: a pm_role_user row.
 */
class User_Role extends Base_Model {

    const TABLE = 'pm_role_user';

    const TIMESTAMPS = false;

    const FIELDS = [
        'user_id',
        'role_id',
        'project_id',
        'assigned_by',
    ];
}
