<?php

namespace WeDevs\PM\Core\Permissions;

use WeDevs\PM\Core\Permissions\Abstract_Permission;
use WP_REST_Request;

class Edit_Task extends Abstract_Permission {
   
    public function check() {
        global $wpdb;

        $task_id    = $this->id_param( 'task_id' );
        $project_id = $this->route_project_id();

        // tasks/{task_id}/duplicate has no project in the URL: use the task's own
        // project, so the check still runs against the project the task is in.
        if ( ! $project_id && $task_id ) {
            $tb_tasks   = esc_sql( wedevs_pm_tb_prefix() . 'pm_tasks' );
            $project_id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT project_id FROM {$tb_tasks} WHERE id = %d", $task_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table escaped.
        }

        return $this->allow( 'pm_edit_task', [ $task_id, $project_id ], 'Task', __( "You have no permission.", "wedevs-project-manager" ) );
    }
}