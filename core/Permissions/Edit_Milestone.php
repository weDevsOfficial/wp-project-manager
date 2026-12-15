<?php

namespace WeDevs\PM\Core\Permissions;

use WeDevs\PM\Core\Permissions\Abstract_Permission;
use WP_REST_Request;

class Edit_Milestone extends Abstract_Permission {
   
    public function check() {
        return $this->allow( 'pm_edit_milestone', [ $this->id_param( 'milestone_id' ), $this->route_project_id() ], 'Milestone', __( "You have no permission.", "wedevs-project-manager" ) );
    }
}