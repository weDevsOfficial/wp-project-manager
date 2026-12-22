<?php

namespace WeDevs\PM\Core\Notifications\Emails;

/**
* Email Notification When a new project created
*/
use WeDevs\PM\Core\Notifications\Email;
use WeDevs\PM\Project\DataStore\Project_Store;

class Complete_Task_Notification extends Email {

    function __construct() {

        add_action('wedevs_pm_changed_task_status_notification', array($this, 'trigger'), 10, 2 );
    }

    public function trigger( $task, $old_value ) {

        $task_raw = wedevs_pm_get_tasks( [ 'id' => $task->id ] );
        $task_raw = $task_raw['data'];
        $task_raw['completed_by'] = wp_get_current_user(); 

        $project = ( new Project_Store() )->read( $task->project_id );
        $users = array();
        
        foreach ( ( new \WeDevs\PM\Common\DataStore\Assignee_Store() )->query( [ 'where' => [ 'task_id' => $task->id ] ] ) as $row ) {
            $assignee = $row->to_array();

            if( $this->is_enable_user_notification( $assignee['assigned_to'] ) ){
                if( $this->is_enable_user_notification_for_notification_type( $assignee['assigned_to'], '_cpm_email_notification_complete_task' ) ){
                    $user    = get_userdata( (int) $assignee['assigned_to'] );
                    $users[] = $user ? $user->user_email : null;
                }
            }
        }

        if ( $this->notify_manager() ) {
            foreach ( ( $project ? ( new Project_Store() )->manager_emails( $project->id ) : [] ) as $email ) {
                if( !in_array( $email, $users ) ){
                    $users[] = $email;
                }
            }
        }

        if ( !$users ) {
            return ;
        }

        $template_name = apply_filters( 'wedevs_pm_complete_task_email_template_path', $this->get_template_path( '/html/complete-task.php' ) );
        $this->send_localized( $users, function () use ( $task, $task_raw, $project, $template_name ) {
            /* translators: 1: Blog name, 2: Task title, 3: Task status, 4: Project title */
            $subject = sprintf( __( '[%1$s] %2$s Task mark as %3$s in %4$s', 'wedevs-project-manager' ), $this->get_blogname(), $task->title, $task->status, $project ? $project->title : '' );

            return [ $subject, $this->get_content_html( $template_name, $task_raw ) ];
        } );

    }

}
