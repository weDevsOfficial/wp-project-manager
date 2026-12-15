<?php

namespace WeDevs\PM\Comment\Models;

use WeDevs\PM\Core\Abstracts\Base_Model;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * A comment (pm_comments) on a task, list, discussion, milestone, file or
 * project. A reply is a comment whose commentable_type is "comment".
 */
class Comment extends Base_Model {

    const TABLE = 'pm_comments';

    const FIELDS = [
        'content',
        'mentioned_users',
        'commentable_id',
        'commentable_type',
        'project_id',
        'created_by',
        'updated_by',
    ];
}
