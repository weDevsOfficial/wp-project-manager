<?php

namespace WeDevs\PM\Core\Permissions;

use WeDevs\PM\Core\Permissions\Abstract_Permission;
use WP_REST_Request;

class Edit_Comment extends Abstract_Permission {
   
    public function check() {
        return $this->allow( 'pm_edit_comment', [ $this->id_param( 'comment_id' ), $this->route_project_id() ], 'Comment', __( "You have no permission.", "wedevs-project-manager" ) );
    }
}
