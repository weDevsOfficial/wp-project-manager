<?php
namespace WeDevs\PM\Core\Upgrades;

use WeDevs\PM\Task\DataStore\Task_Store;
use WP_Background_Process;

/**
 *   Upgrade project manager 2.0
 */
class Upgrade_2_1 extends WP_Background_Process {
    /**
     * @var string
     */
    protected $action = 'pm_db_migration_2_1';

    /*initialize */
    public function upgrade_init() {
        $funcions = [
            'alter_task_table',
            'migrate_complete_tasks',
            'alter_broad_table',
        ];
        foreach ($funcions as $func) {
            $this->push_to_queue($func);
        }

        $this->save()->dispatch();
    }

    public function task($func) {
        
        if (method_exists($this, $func)) {
            $this->{$func}();
        }

        return false;
    }

    
    function complete() {
        parent::complete();        
        // upgrade complete function
    }

    public function alter_task_table() {
        global $wpdb;
        $table = $wpdb->prefix . 'pm_tasks';
        $result = $wpdb->get_results ( $wpdb->prepare( "SHOW COLUMNS FROM {$wpdb->prefix}pm_tasks LIKE %s ", 'completed_by' ) );
        if( empty( $result ) ) {
            $wpdb->query( "ALTER TABLE {$wpdb->prefix}pm_tasks ADD `completed_by` int(11) unsigned NULL AFTER `parent_id`" );
        }

        $result = $wpdb->get_results ( $wpdb->prepare( "SHOW COLUMNS FROM {$wpdb->prefix}pm_tasks LIKE %s", 'completed_at' ) );
        if( !$result ) {
            $wpdb->query( "ALTER TABLE {$wpdb->prefix}pm_tasks ADD `completed_at` timestamp NULL AFTER `completed_by`" );
        }
    }

    public function migrate_complete_tasks() {
        $store = new Task_Store();

        foreach ( $store->query( [ 'where' => [ 'status' => 1 ] ] ) as $task ) {
            $completed_by = ( new \WeDevs\PM\Common\DataStore\Assignee_Store() )->find_first( [ 'task_id' => $task->id ], 'id', 'ASC', ' AND completed_at IS NOT NULL' );
            
            if ( ! empty($completed_by) ) {
                $store->update_item( $task, [ 'completed_by' => $completed_by->assigned_to, 'completed_at' => $completed_by->completed_at ] );
            } else {
                $store->update_item( $task, [ 'completed_by' => $task->updated_by, 'completed_at' => $task->updated_at ] );
            }
        }

    }

    public function alter_broad_table() {
        global $wpdb;
        $table = $wpdb->prefix . 'pm_boards';
        $result = $wpdb->get_results ( $wpdb->prepare( "SHOW COLUMNS FROM {$wpdb->prefix}pm_boards LIKE %s", 'status' ) );
        if( empty( $result ) ) {
            $wpdb->query( "ALTER TABLE {$wpdb->prefix}pm_boards ADD `status` TINYINT(2) NOT NULL DEFAULT '1'");
        }
    }
}
