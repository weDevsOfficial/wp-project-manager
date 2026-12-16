<?php

namespace WeDevs\PM\Milestone\Observers;

use WeDevs\PM\Core\Database\Model_Observer;
use WeDevs\PM\Activity\DataStore\Activity_Store;
use WeDevs\PM\Milestone\Models\Milestone;
use Reflection;

class Milestone_Observer extends Model_Observer {

    public function created( $resource ) {
        $meta = [
            'milestone_title' => $resource->title,
        ];

        $this->log_activity( $resource, 'create_milestone', 'create', $meta );
    }
    public function deleting( $resource ) {
        $meta = [
            'deleted_milestone_title' => $resource->title,
        ];

        $this->log_activity( $resource, 'delete_milestone', 'delete', $meta );
    }

    public function updated( $resource, $old = null ) {
        $this->call_attribute_methods( $resource, $old );
    }

    public function title( Milestone $item, $old_value ) {
        $meta = [
            'milestone_title_old' => $old_value,
            'milestone_title_new' => $item->title,
        ];
        $this->log_activity( $item, 'update_milestone_title', 'update', $meta );
    }

    public function description( Milestone $item, $old_value ) {
        $meta = [
            'milestone_title' => $item->title,
        ];

        $this->log_activity( $item, 'update_milestone_description', 'update', $meta );
    }

    public function order( Milestone $item, $old_value ) {
        $meta = [
            'milestone_title'     => $item->title,
            'milestone_order_old' => $old_value,
            'milestone_order_new' => $item->order,
        ];

        $this->log_activity( $item, 'update_milestone_order', 'update', $meta );
    }

    private function log_activity( Milestone $item, $action, $action_type, $meta = null ) {
        ( new Activity_Store() )->create_item([
            'actor_id'      => get_current_user_id(),
            'action'        => $action,
            'action_type'   => $action_type,
            'resource_id'   => $item->id,
            'resource_type' => 'milestone',
            'meta'          => $meta,
            'project_id'    => $item->project_id,
        ]);
    }
}
