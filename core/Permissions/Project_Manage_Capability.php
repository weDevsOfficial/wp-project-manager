<?php

namespace WeDevs\PM\Core\Permissions;

use WeDevs\PM\Core\Permissions\Abstract_Permission;
use WP_REST_Request;

class Project_Manage_Capability extends Abstract_Permission {
    public function check() {
        $user_id    = get_current_user_id();
        // The route's own project id wins, so a query param cannot name another project.
        $url_params = $this->request->get_url_params();
        $project_id = isset( $url_params['project_id'] ) ? self::to_id( $url_params['project_id'] ) : ( isset( $url_params['id'] ) ? self::to_id( $url_params['id'] ) : null );

        if ( null === $project_id ) {
            $project_id = $this->id_param( 'id' );

            if ( empty( $project_id ) ) {
                $project_id = $this->id_param( 'project_id' );
            }
        }

        if ( empty( $user_id ) || empty( $project_id ) ) {
            return new \WP_Error( 'project', __( "You have no permission.", "wedevs-project-manager" ) );
        }

        if ( wedevs_pm_user_can_access( wedevs_pm_manager_cap_slug() ) )  {
            return true;
        }

        if ( wedevs_pm_is_manager( $project_id, $user_id ) ) {
            return true;
        }

        return new \WP_Error( 'project', __( "You have no permission.", "wedevs-project-manager" ) );
    }
}
