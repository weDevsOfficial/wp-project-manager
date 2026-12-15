<?php

namespace WeDevs\PM\Task;

/**
 * Stored value => name of the task's enum columns.
 */
trait Task_Model_Trait {
    // Allowed status for a task
    public static $status = [
        0 => 'incomplete',
        1 => 'complete',
        2 => 'pending',
    ];

    public static $priorities = [
        0 => 'low',
        1 => 'medium',
        2 => 'high',
        3 => 'urgent',
    ];

    public static $recurrency = [
        0 => '0', // no repeat
        1 => '1', // weekly
        2 => '2', // Monthly
        3 => '3', // Annually
        4 => '4', // Daily
        9 => '9', // never
    ];

    public static $payability = [
        0 => 'no',
        1 => 'yes'
    ];

    public static $complexity = [
        0 => 'basic',
        1 => 'intermediate',
        2 => 'advance'
    ];
}
