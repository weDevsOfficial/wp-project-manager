<?php
namespace WeDevs\PM\Google_Workspace\DataStore;

use WeDevs\PM\Core\Abstracts\Base_Store;
use WeDevs\PM\Google_Workspace\Models\Google_Drive_File;

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Google Drive file references (pm_google_drive_files).
 */
class Google_Drive_File_Store extends Base_Store {

    /**
     * @var string
     */
    protected $model = Google_Drive_File::class;
}
