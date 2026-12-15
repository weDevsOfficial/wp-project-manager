<?php

namespace WeDevs\PM\Core\Permissions;

use WeDevs\PM\Core\Permissions\Abstract_Permission;
use WP_REST_Request;

class Edit_Discuss extends Abstract_Permission {
   
    public function check() {
        return $this->allow( 'pm_edit_discussion', [ $this->id_param( 'discussion_board_id' ), $this->route_project_id() ], 'Discuss', __( "You have no permission.", "wedevs-project-manager" ) );
    }
}