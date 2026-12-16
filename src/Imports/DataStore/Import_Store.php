<?php

namespace WeDevs\PM\Imports\DataStore;

use WeDevs\PM\Imports\Models\Import;
use WeDevs\PM\Core\Abstracts\Base_Store;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * pm_imports persistence: remote ids of imported items.
 */
class Import_Store extends Base_Store {

    /**
     * @var string
     */
    protected $model = Import::class;
}
