<?php
namespace WeDevs\PM\Google_Workspace\Models;

use WeDevs\PM\Core\Abstracts\Base_Model;

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * A Google Drive file reference attached to a task, comment, discussion,
 * file or project (pm_google_drive_files).
 */
class Google_Drive_File extends Base_Model {

    const TABLE = 'pm_google_drive_files';

    const FIELDS = [
        'project_id',
        'task_id',
        'attachable_type',
        'attachable_id',
        'user_id',
        'file_id',
        'name',
        'mime_type',
        'icon_link',
        'thumbnail_link',
        'web_view_link',
        'modified_time',
    ];
}
