<?php

namespace WeDevs\PM\Core\Permissions;

use WeDevs\PM\Core\Permissions\Abstract_Permission;
use WP_REST_Request;

class Create_File extends Abstract_Permission {
    public function check() {
        return $this->allow( 'pm_create_file', [ $this->route_project_id() ], 'project', __( "You have no permission to create message.", "wedevs-project-manager" ) );
    }
}
