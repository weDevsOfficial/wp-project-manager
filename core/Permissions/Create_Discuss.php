<?php

namespace WeDevs\PM\Core\Permissions;

use WeDevs\PM\Core\Permissions\Abstract_Permission;
use WP_REST_Request;

class Create_Discuss extends Abstract_Permission {

    public function check() {
        return $this->allow( 'pm_create_discussion', [ $this->route_project_id() ], 'project', __( "You have no permission.", "wedevs-project-manager" ) );
    }
}
