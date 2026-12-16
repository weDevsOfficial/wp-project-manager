<?php

namespace WeDevs\PM\Kanban\Permissions;

use WeDevs\PM\Core\Permissions\Abstract_Permission;
use Reflection;
use WP_REST_Request;
use WeDevs\PM\Common\DataStore\Boardable_Store;

class Kanboard_Permission extends Abstract_Permission {

    public function check() {

    	$board_id   = $this->request->get_param( 'board_id' );
        $project_id = $this->request->get_param( 'project_id' );
        $task_id    = $this->request->get_param( 'task_id' );

        $has_task = ( new Boardable_Store() )->find_first( [
            'board_id'     => $board_id,
            'board_type'   => 'kanboard',
            'boardable_id' => $task_id,
        ] );

        if ( $has_task ) {

            return new \WP_Error( 'time_status', __( "This task already exist in this board", 'wedevs-project-manager' ) );
        }

        return true;
    }
}
