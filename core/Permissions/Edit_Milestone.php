<?php

namespace WeDevs\PM\Core\Permissions;

use WeDevs\PM\Core\Permissions\Abstract_Permission;
use WeDevs\PM\Milestone\Models\Milestone;
use WP_REST_Request;

class Edit_Milestone extends Abstract_Permission {
   
    public function check() {
        $id         = $this->id_param( 'milestone_id' );
        $project_id = $this->id_param( 'project_id' );
        $user_id    = get_current_user_id();

        if ( $user_id ) {

        	if ( $project_id && wedevs_pm_has_project_managing_capability( $project_id, $user_id ) ) {
	            return true;
	        }

            $milestone = Milestone::find( $id );

	        if ( $milestone && $milestone->created_by == $user_id ){
	        	return true;
	        }

        }

        return new \WP_Error( 'Milestone', __( "You have no permission.", "wedevs-project-manager" ) );
    }
}