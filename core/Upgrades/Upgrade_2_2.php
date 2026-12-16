<?php
namespace WeDevs\PM\Core\Upgrades;

use WeDevs\PM\Project\DataStore\Project_Store;
use WeDevs\PM\Common\DataStore\Meta_Store;
use WeDevs\PM\Task_List\DataStore\Task_List_Store;

/**
 *   Upgrade project manager 2.0
 */
class Upgrade_2_2 {
    

    /*initialize */
    public function upgrade_init() {
        $this->create_inbox_list();
    }

    public function create_inbox_list() {
        foreach ( ( new Project_Store() )->ids() as $project_id ) {
            // phpcs:disable WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Custom Eloquent model table (pm_meta), not WordPress core meta tables.
            $store = new Meta_Store();
            $meta  = $store->find_or_create([
                'entity_id' => $project_id,
                'entity_type' => 'task_list',
                'meta_key' => 'list-inbox',
                'project_id' => $project_id,
            ]);
            // phpcs:enable WordPress.DB.SlowDBQuery.slow_db_query_meta_key

            if ( empty( $meta->meta_value ) ) {

                $list = ( new Task_List_Store() )->create_item([
                    'title' => __('Inbox', 'wedevs-project-manager'),
                    'description' => __('This is a system default task list. Any task without an assigned tasklist will appear here.', 'wedevs-project-manager'),
                    'order' => 999999,
                    'project_id' => $project_id,
                ]);

                $store->update_item( $meta, [ 'meta_value' => $list->id ] ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- pm_meta column.

            }
        }
        
    }
}
