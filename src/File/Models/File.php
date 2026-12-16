<?php

namespace WeDevs\PM\File\Models;

use WeDevs\PM\Core\Abstracts\Base_Model;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * A file row (pm_files): an attachment on a task, list, discussion or
 * comment, or an item of the project's file manager.
 */
class File extends Base_Model {

    const TABLE = 'pm_files';

    const FIELDS = [
        'fileable_id',
        'fileable_type',
        'parent',
        'type',
        'attachment_id',
        'project_id',
        'created_by',
        'updated_by',
    ];
}
