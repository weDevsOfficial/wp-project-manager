<?php

namespace WeDevs\PM\Core\Permissions;

use WeDevs\PM\Core\Permissions\Abstract_Permission;
use WP_REST_Request;

class Access_Project extends Abstract_Permission {
   
    public function check() {
        return $this->allow( 'pm_view_project', [ $this->route_project_id() ], 'project', __( "You have no permission.", "wedevs-project-manager" ) );
    }
}
