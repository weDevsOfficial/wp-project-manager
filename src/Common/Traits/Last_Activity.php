<?php

namespace WeDevs\PM\Common\Traits;

use WeDevs\PM\Activity\DataStore\Activity_Store;
use WeDevs\PM\Activity\Controllers\Activity_Controller;

trait Last_Activity {

    function last_activity ( $resource, $resource_id ) {
        $activity = ( new Activity_Store() )->latest( $resource, $resource_id );

        if ( ! $activity ) {
            return [];
        }

        return [ 'data' => Activity_Controller::prepare_activity( $activity ) ];
    }
}
