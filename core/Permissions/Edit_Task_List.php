<?php

namespace WeDevs\PM\Core\Permissions;

use WeDevs\PM\Core\Permissions\Abstract_Permission;
use WP_REST_Request;

class Edit_Task_List extends Abstract_Permission {
   
    public function check() {
        return $this->allow( 'pm_edit_list', [ $this->id_param( 'task_list_id' ), $this->route_project_id() ], 'TaskList', __( "You have no permission.", "wedevs-project-manager" ) );
    }
}