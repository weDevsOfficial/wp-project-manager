<?php

namespace WeDevs\PM\Core\Permissions;

use WeDevs\PM\Core\Permissions\Abstract_Permission;
use WP_REST_Request;

class Edit_File extends Abstract_Permission {
   
    public function check() {
        return $this->allow( 'pm_edit_file', [ $this->id_param( 'file_id' ), $this->route_project_id() ], 'File', __( "You have no permission.", "wedevs-project-manager" ) );
    }
}