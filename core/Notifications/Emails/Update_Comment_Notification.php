<?php 

namespace WeDevs\PM\Core\Notifications\Emails;

/**
* Email Notification When a new project created
*/
use WeDevs\PM\Core\Notifications\Email;
use WeDevs\PM\Project\DataStore\Project_Store;
use WeDevs\PM\Comment\DataStore\Comment_Store;

class Update_Comment_Notification extends Email {
    
    function __construct() {

        add_action('wedevs_pm_after_update_comment_notification', array($this, 'trigger'), 10, 2 );
    }

    public function trigger( $commentData, $request ) {
        
        if ( empty( $request['notify_users'] ) ){
            return ;
        }

        // The edit request carries no commentable_type, so read it from the stored
        // comment; a reply takes the task, list or discussion of its thread.
        $thread = ( new Comment_Store() )->parent_comment( intval( $commentData['data']['id'] ) );

        if ( ! $thread ) {
            return;
        }

        $request['commentable_type'] = $thread->commentable_type;
        $request['commentable_id']   = $thread->commentable_id;

        $projects     = new Project_Store();
        $project      = $projects->read( $request['project_id'] );
        $members      = $project ? $projects->user_ids( $project->id ) : [];
        $users        = array();
        $notify_users = is_array( $request['notify_users'] )
            ? $request['notify_users']
            : explode( ',', (string) $request['notify_users'] );

        foreach ($notify_users as $u ) {
            if( $this->is_enable_user_notification( $u ) ){
                if( $this->is_enable_user_notification_for_notification_type( $u , '_cpm_email_notification_update_comment' ) ){
                    if ( ! $this->can_user_view_commentable( $u, $request ) ) {
                        continue;
                    }
                    $member = in_array( $u, $members ) ? get_userdata( (int) $u ) : false; // phpcs:ignore WordPress.PHP.StrictInArray.MissingTrueStrict -- loose, as the collection matched.
                    if ( $member ) {
                        $users[] = $member->user_email;
                    }
                }
            }
        }

        if(  $this->notify_manager() ){
            foreach ( ( $project ? $projects->manager_emails( $project->id ) : [] ) as $email ) {
                if ( ! in_array( $email, $users ) ) {
                    $users[] = $email;
                }
            }
        }

        if( !$users ){
            return ; 
        }
        $commentable   = method_exists( $thread, $request['commentable_type'] ) ? $thread->{ $request['commentable_type'] } : null;
        $title         = $commentable ? $commentable->title : '';
        $template_name = apply_filters( 'wedevs_pm_update_comment_email_template_path', $this->get_template_path( '/html/update-comment.php' ) );
        
        if( $request['commentable_type'] == 'discussion_board' ){
            $comment_link = $this->pm_link() . '#/projects/'.$project->id.'/discussions/'.$request['commentable_id'];
        }elseif ( $request['commentable_type'] == 'task_list' ) {
            $comment_link = $this->pm_link() . '#/projects/'.$project->id.'/task-lists/'.$request['commentable_id'];
        }else{
            $comment_link = $this->pm_link() . '#/projects/'.$project->id. '/task-lists/tasks/' . $request['commentable_id'];
        }

        
        $this->send_localized( $users, function () use ( $commentData, $request, $project, $title, $comment_link, $template_name ) {
            /* translators: 1: Blog name, 2: Project title, 3: Commentable title */
            $subject = sprintf( __( '[%1$s][%2$s] Update Comment on: %3$s', 'wedevs-project-manager' ), $this->get_blogname(), $project->title , $title );

            return [ $subject, $this->get_content_html( $template_name, [
                'id'                => $commentData['data']['id'],
                'content'           => $request['content'],
                'updater'           => $commentData['data']['updater']['data']['display_name'],
                'commnetable_title' => $title,
                'commnetable_type'  => $this->commentable_label( $request['commentable_type'] ),
                'comment_link'      => $comment_link,
                'updated_at'        => $commentData['data']['updated_at']['date'],
                'updater'           => $commentData['data']['updater'],
            ] ) ];
        } );

    }

}
