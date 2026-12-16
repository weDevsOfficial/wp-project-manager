<?php

namespace WeDevs\PM\Core\Permissions;

use WeDevs\PM\Core\Permissions\Abstract_Permission;
use WP_REST_Request;

class Create_Task extends Abstract_Permission {
    public function check() {
        return $this->allow( 'pm_create_task', [ $this->route_project_id() ], 'project', __( "You have no permission.", "wedevs-project-manager" ) );
    }
}
