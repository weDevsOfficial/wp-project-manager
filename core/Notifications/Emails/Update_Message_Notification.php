<?php 

namespace WeDevs\PM\Core\Notifications\Emails;

/**
* Email Notification When a new project created
*/
use WeDevs\PM\Core\Notifications\Email;

class Update_Message_Notification extends Email {
    
    function __construct() {

        add_action('wedevs_pm_after_update_message_notification', array($this, 'trigger'), 10, 2 );
    }

    public function trigger( $message, $request ) {
        
        if ( empty( $request['notify_users'] ) ){
            return ;
        }
        $message            = wedevs_pm_get_discussions( [ 'id' => $message['data']['id'] ] );
        $message            = $message['data'];
        $project_id         = $message['project_id'];
        $project            = wedevs_pm_get_projects( ['id' => $project_id, 'with' => 'assignees'] );
        $project            = $project['data'];;
        $message['project'] = $project;
        $users              = [];
        $notify_users       = is_array( $request['notify_users'] )
            ? $request['notify_users']
            : explode( ',', (string) $request['notify_users'] );
        $project_users = [];

        foreach ( $project['assignees']['data'] as $key => $project_user ) {
            $project_users[$project_user->id] = $project_user;
        }

        foreach ($notify_users as $u ) {
            if( $this->is_enable_user_notification( $u ) ){
                if( $this->is_enable_user_notification_for_notification_type( $u, '_cpm_email_notification_new_message' ) ){
                    // Members only, and only those who may see the discussion (private ones), as the comment emails.
                    if ( empty( $project_users[ $u ] ) || ! $this->can_user_view_commentable( $u, [ 'commentable_type' => 'discussion_board', 'commentable_id' => $message['id'], 'project_id' => $project_id ] ) ) {
                        continue;
                    }
                    // Read from the user: response emails are blanked for non-managers.
                    $users[] = get_the_author_meta( 'user_email', $project_users[$u]->id );
                }
            }
        }
        
        // if ( $this->notify_manager() ){
        //     foreach ( $project->managers->toArray() as $u ) {
        //         if(!in_array($u['user_email'], $users)){
        //             $users[] = $u['user_email'];
        //         }
        //     }
        // }

        if( !$users ){
            return ; 
        }

        $template_name = apply_filters( 'wedevs_pm_new_message_email_template_path', $this->get_template_path( '/html/update-message.php' ) );
        $this->send_localized( $users, function () use ( $message, $request, $project, $template_name ) {
            /* translators: 1: Blog name, 2: Project title, 3: Message title */
            $subject = sprintf( __( '[%1$s][%2$s] Update Message: %3$s', 'wedevs-project-manager' ), $this->get_blogname(), $project['title'] , $request['title'] );

            return [ $subject, $this->get_content_html( $template_name, $message ) ];
        } );

    }

}
