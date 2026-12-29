<?php 

namespace WeDevs\PM\Core\Notifications\Emails;

/**
* Email Notification When a new project created
*/
use WeDevs\PM\Core\Notifications\Email;

class Update_Project_Notification extends Email {
    
    function __construct() {

        add_action('wedevs_pm_after_update_project_notification', array($this, 'trigger'), 10, 2 );
    }

    public function trigger( $project, $data ) {

        $project = empty( $project['data'] ) ? [] : $project['data'];
        
        if ( isset( $data['notify_users'] ) && 'false' === $data['notify_users'] ){
            return ;
        }

        $template_name = apply_filters( 'wedevs_pm_new_project_email_template_path', $this->get_template_path( '/html/update-project.php' ) );
        $assignees     = $project['assignees']['data'];
        $users         = array();


        foreach ($assignees as $assignee ) {
            // if( $this->is_enable_user_notification( $assignee['id'] ) ) {
            //     if (  !$this->notify_manager()  && $assignee['roles']['data'][0]['slug'] == 'manager' ) {
            //         if( $this->is_enable_user_notification_for_notification_type( $assignee['id'] , '_cpm_email_notification_update_project' ) ){
            //             continue;
            //         }
            //     }

            //     $users[] = $assignee['email'];
            // }

            if ( ! $this->is_enable_user_notification( $assignee['id'] ) ) {
                continue;
            }

            if ( $assignee['id'] == get_current_user_id() ) {
                //continue;
            }

            if ( ! $this->is_enable_user_notification_for_notification_type( $assignee['id'] , '_cpm_email_notification_new_project' ) ) {
                continue;
            }

            // Read from the user: response emails are blanked for non-managers.
            $users[] = get_the_author_meta( 'user_email', $assignee['id'] );
        }

        if ( ! $users ) {
            return ; 
        }
        
        $this->send_localized( $users, function () use ( $project, $template_name ) {
            /* translators: 1: Blog name, 2: Project title */
            $subject = sprintf( __( '[%1$s] Updated Project: %2$s', 'wedevs-project-manager' ), $this->get_blogname(), $project['title'] );

            return [ $subject, $this->get_content_html( $template_name, $project ) ];
        } );

    }

}
