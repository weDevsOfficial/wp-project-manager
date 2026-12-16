<?php

namespace WeDevs\PM\Settings\Controllers;

use WeDevs\PM\Settings\DataStore\Task_Type_Store;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * @deprecated Routes moved to WeDevs\PM\Settings\REST\Task_Types_Controller.
 *             Kept so older Pro builds calling the static helper keep working.
 */
class Task_Types_Controller {

    /**
     * @deprecated Use Task_Type_Store::unlink_tasks().
     *
     * @param int|int[] $id Task ids.
     *
     * @return void
     */
    public static function destroy_task_type_task_relation_task( $id ) {
        Task_Type_Store::unlink_tasks( $id );
    }
}
