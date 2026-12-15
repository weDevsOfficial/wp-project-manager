<?php

namespace WeDevs\PM\Core\Permissions;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Reorder tasks in a project's lists (tasks/sorting, tasks/reorder).
 */
class Sort_Tasks extends Abstract_Permission {
    public function check() {
        return $this->allow( 'pm_sort_tasks', [ $this->route_project_id() ], 'project', __( 'You have no permission.', 'wedevs-project-manager' ) );
    }
}
