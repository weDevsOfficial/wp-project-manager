<?php 

namespace WeDevs\PM\Core\Notifications\Emails;

/**
* Email Notification When a new project created
*/
use WeDevs\PM\Core\Notifications\Email;
use WeDevs\PM\Project\DataStore\Project_Store;
use WeDevs\PM\Task_List\DataStore\Task_List_Store;
use WeDevs\PM\Task\DataStore\Task_Store;
use WeDevs\PM\Discussion_Board\DataStore\Discussion_Board_Store;
use WeDevs\PM\Common\DataStore\Meta_Store;
use WeDevs\PM\Comment\DataStore\Comment_Store;
use WeDevs\PM\File\DataStore\File_Store;
use WeDevs\PM\Milestone\DataStore\Milestone_Store;

class New_Comment_Notification extends Email {
    
    function __construct() {

        add_action('wedevs_pm_after_new_comment_notification', array($this, 'trigger'), 10, 2 );
    }

    public function trigger( $commentData, $request ) {

        $notify_users = empty( $request['notify_users'] ) ? [] : $request['notify_users'];
        $notify_users = is_array( $notify_users ) ? $notify_users : explode( ',', (string) $notify_users );

        if ( isset( $request['commentable_type'] ) && 'comment' === $request['commentable_type'] ) {
            $comments = new Comment_Store();
            $parent   = $comments->read( intval( $request['commentable_id'] ) );
            $root     = $parent ? $comments->parent_comment( $parent->id ) : null;

            if ( ! $root ) {
                return;
            }

            // A reply is titled, linked and access-checked by the task, list or
            // discussion its thread is on, and also tells the parent's author.
            $request['commentable_type'] = $root->commentable_type;
            $request['commentable_id']   = $root->commentable_id;

            if ( intval( $parent->created_by ) !== get_current_user_id() ) {
                $notify_users[] = $parent->created_by;
            }
        }

        $notify_users = array_unique( array_filter( array_map( 'intval', $notify_users ) ) );

        if ( empty( $notify_users ) ){
            return ;
        }
        
        $projects     = new Project_Store();
        $project      = $projects->read( $request['project_id'] );
        $members      = $project ? $projects->user_ids( $project->id ) : [];
        $users        = array();

        foreach ( $notify_users as $u ) {
            if( $this->is_enable_user_notification( $u ) ){
                if( $this->is_enable_user_notification_for_notification_type( $u, '_cpm_email_notification_new_comment' ) ){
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

        if( $this->notify_manager() ){
            foreach ( ( $project ? $projects->manager_emails( $project->id ) : [] ) as $email ) {
                if ( ! in_array( $email, $users ) ) {
                    $users[] = $email;
                }
            }
        }

        if ( !$users ){
            return ; 
        }

        if ( $request['commentable_type'] == 'discussion_board' ) {
            $type = __( 'Message', 'wedevs-project-manager' );
            $comment_link = $this->pm_link() . '#/projects/'.$project->id.'/discussions/'.$request['commentable_id'];
            $board = ( new Discussion_Board_Store() )->read( $request['commentable_id'] );
            $title = $board ? $board->title : '';

        } else if ( $request['commentable_type'] == 'task_list' ) {
            $type = __( 'Task List', 'wedevs-project-manager' );
            $comment_link = $this->pm_link() . '#/projects/'.$project->id.'/task-lists/'.$request['commentable_id'];
            $title = ( new Task_List_Store() )->read( $request['commentable_id'] )->title;

        } else if ( $request['commentable_type'] == 'task' ) {
            $type        = __( 'Task', 'wedevs-project-manager' );
            $comment_link = $this->pm_link() . '#/projects/'.$project->id. '/task-lists/tasks/'.$request['commentable_id'];
            $title = ( new Task_Store() )->read( $request['commentable_id'] )->title;

        } else if ( $request['commentable_type'] == 'file' ) {
            $type        = __( 'File', 'wedevs-project-manager' );
            $file = ( new File_Store() )->read( $request['commentable_id'] );
            $comment_link = $this->pm_link() . '#/projects/'. $project->id .'/files/'. $file->parent .'/'. $file->type .'/'. $request['commentable_id'];
            $filemeta = ( new Meta_Store() )->find_first( [
                'project_id'  => $request['project_id'],
                'entity_type' => 'file',
                'entity_id'   => $request['commentable_id'],
                'meta_key'    => 'title', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- pm_meta column.
            ] );
                            
            $title = $filemeta->meta_value ?? '';
        } else if ( $request['commentable_type'] == 'milestone' ) {
            $type         = __( 'Milestone', 'wedevs-project-manager' );
            $comment_link = $this->pm_link() . '#/projects/' . $project->id . '/milestones';
            $milestone    = ( new Milestone_Store() )->read( $request['commentable_id'] );
            $title        = $milestone ? $milestone->title : '';
        } else {
            // No title or link for any other type: send nothing rather than a blank mail.
            return;
        }

        $template_name = apply_filters( 'wedevs_pm_new_comment_email_template_path', $this->get_template_path( '/html/new-comment.php' ) );
        /* translators: 1: Blog name, 2: Project title, 3: Commentable title */
        $subject       = sprintf( __( '[%1$s][%2$s] New Comment on: %3$s', 'wedevs-project-manager' ), $this->get_blogname(), $project->title , $title );       
        
        $message = $this->get_content_html( $template_name, [
            'id'                => $commentData['data']['id'],
            'content'           => $request['content'],
            'updater'           => $commentData['data']['updater']['data']['display_name'],
            'commnetable_title' => $title,
            'commnetable_type'  => $type,
            'comment_link'      => $comment_link,
            'created_at'        => $commentData['data']['created_at']['date'],
            'creator'           => $commentData['data']['creator'],
        ] );

        $this->send( $users, $subject, $message );
    }

}
