<?php

namespace WeDevs\PM\Category\Models;

use WeDevs\PM\Core\Abstracts\Base_Model;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * A category (pm_categories). Projects link to it through pm_category_project.
 */
class Category extends Base_Model {

    const TABLE = 'pm_categories';

    const FIELDS = [
        'title',
        'description',
        'categorible_type',
        'created_by',
        'updated_by',
    ];
}
