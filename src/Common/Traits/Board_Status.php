<?php 

namespace WeDevs\PM\Common\Traits;

trait Board_Status {
        // Allowed status for a task list
        public static $status = [
            0 => 'archived',
            1 => 'current',
            2 => 'complete',
        ];
}
