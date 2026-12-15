<?php

namespace WeDevs\PM\Project;

trait Project_Status {
    // Allowed project statuses and their keys
    public static $status = [
        0 => 'incomplete',
        1 => 'complete',
        2 => 'pending',
        3 => 'archived'
    ];
}
