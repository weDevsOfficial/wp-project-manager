<?php

namespace WeDevs\PM\Core\Permissions;

use WeDevs\PM\Core\Permissions\Abstract_Permission;
use WP_REST_Request;

class Complete_Task extends Abstract_Permission {
   
    public function check() {
        return $this->allow( 'pm_complete_task', [ $this->id_param( 'task_id' ), $this->route_project_id() ], 'Task', __( "You have no permission to change task status.", "wedevs-project-manager" ) );
    }
}