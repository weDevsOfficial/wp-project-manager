<?php 

namespace WeDevs\PM\Core\Notifications;

use WeDevs\PM\Common\Privacy;


class Email {
    private static $_instance;

    public static function getInstance() {
        if ( !self::$_instance ) {
            self::$_instance = new self();
        }

        return self::$_instance;
    }

    /**
     * Get content html.
     *
     * @access public
     * @return string
     */
    public function get_content_html( $template, $args ) {
        
        ob_start();
        //$this->email_header();
        $this->load_templae( $template, $args );
        //$this->email_footer();
        return ob_get_clean(); 
    }


    public function load_templae( $file, $args = null ) {
        if ( $args && is_array( $args ) ) {
            extract( $args );
        }

        $link = $this->pm_link();

        if ( file_exists( $file ) ) {
            include( $file );
        }
    }

    public function get_template_path( $template_name, $module = null ) {

        $child_theme_dir  = get_stylesheet_directory() . '/pm/emails';
        $parent_theme_dir = get_template_directory() . '/pm/emails';
        $mail_dir         = wedevs_pm_config('frontend.view_path'). '/emails';

        if ( function_exists('wedevs_pm_pro_config') ) {
            $pro_dir      = wedevs_pm_pro_config('define.view_path').'/emails';
            if ( $module != null ) {
                $module_path      = wedevs_pm_pro_config('define.module_path').'/'. $module . 'views/emails';
            }
        }
        
        if ( file_exists( $child_theme_dir . $template_name ) ) {
            return $child_theme_dir . $template_name;
        } else if ( file_exists( $parent_theme_dir . $template_name ) ) {
            return $parent_theme_dir . $template_name;
        } else if ( file_exists( $mail_dir . $template_name ) ) {
            return $mail_dir . $template_name;
        }else if ( isset($pro_dir) && file_exists( $pro_dir . $template_name ) ){
            return  $pro_dir . $template_name;
        }else if ( isset($module_path) &&  file_exists( $module_path . $template_name ) ){
            return  $module_path . $template_name;
        }
    }

    /**
     * Get email header
     *
     * @param  string $action
     *
     * @since 2.0
     *
     * @return void
     */
    function email_header() {
        $header_file = apply_filters( 'wedevs_pm_email_header_file', $this->get_template_path( '/html/header.php' ) );
        $this->load_templae( $header_file );
    }

    /**
     * Get email footer
     *
     * @param  string $action
     *
     * @since 2.0
     *
     * @return void
     */
    public function email_footer() {
        $footer_file = apply_filters( 'wedevs_pm_email_footer_file', $this->get_template_path( '/html/footer.php' ) );
        $this->load_templae( $footer_file );
    }

    /**
     * Whether a recipient may get mail about a commentable item: they can open
     * the project and the item is not hidden from them by the privacy rule
     * (Privacy), so the creator and the assignees of a private task get it.
     *
     * @param int   $user_id
     * @param array $request  Must carry commentable_type, commentable_id, project_id.
     * @return bool
     */
    public function can_user_view_commentable( $user_id, $request ) {
        $type       = isset( $request['commentable_type'] ) ? $request['commentable_type'] : '';
        $project_id = isset( $request['project_id'] ) ? intval( $request['project_id'] ) : 0;
        $entity_id  = isset( $request['commentable_id'] ) ? intval( $request['commentable_id'] ) : 0;

        // A reply is judged by the item its thread is on; a broken thread mails nobody.
        if ( 'comment' === $type ) {
            $thread = $entity_id ? ( new \WeDevs\PM\Comment\DataStore\Comment_Store() )->parent_comment( $entity_id ) : null;

            if ( ! $thread || 'comment' === $thread->commentable_type ) {
                return false;
            }

            $type      = $thread->commentable_type;
            $entity_id = intval( $thread->commentable_id );
        }

        // Recipients must be able to open the project; otherwise any user id in
        // the request was mailed the project, the item title and the comment.
        if ( $project_id && ! wedevs_pm_user_can( 'view_project', $project_id, $user_id ) ) {
            return false;
        }

        if ( ! isset( Privacy::TYPES[ $type ] ) || ! $entity_id ) {
            return true;
        }

        return ! in_array( $entity_id, Privacy::hidden_ids( $type, $user_id ), true );
    }

    public function is_enable_user_notification( $user_id ) {
        if ( !is_numeric( $user_id ) ) {
            return false;
        }

        $user_email_notification = get_user_meta( $user_id, '_cpm_email_notification', true );

        if ( $user_email_notification == 'off' ) {
            return false;
        }

        return true;
    }

    public function is_enable_user_notification_for_notification_type( $user_id, $notification_type) {

        if (!is_numeric( $user_id ) ) {
            return false;
        }

        $user_email_notification = get_user_meta( $user_id, $notification_type, true );

        if ( $user_email_notification == 'off' ) {
            return false;
        }

        return true;
    }

    public function from_email() {
        $email = wedevs_pm_get_setting( 'from_email' );
        $email = empty( $email ) ? get_bloginfo('admin_email'): $email; 
        return apply_filters('wedevs_pm_from_email', $email);
    }

    public function is_bcc_enable() {
        $enable_bcc = wedevs_pm_get_setting( 'enable_bcc' );
        $enable_bcc = isset( $enable_bcc ) ? $enable_bcc == "true" : false;
        return apply_filters( 'wedevs_pm_enable_bcc', $enable_bcc  ) ;
    }

    public function email_type() {
        $email_type = wedevs_pm_get_setting('email_type');
        $email_type = isset( $email_type ) ? $email_type : 'text/html';
        return apply_filters( 'wedevs_pm_email_type', $email_type );
    }

    public function link_to_backend() {
        $link_to_backend = wedevs_pm_get_setting('link_to_backend');

        if ( $link_to_backend === null ) {
            $pages = get_option('pm_pages', []);
            $link_to_backend = empty( $pages['project'] );
        } else {
            $link_to_backend = filter_var( $link_to_backend, FILTER_VALIDATE_BOOLEAN );
        }

        return apply_filters('wedevs_pm_email_link_to_backend', $link_to_backend ) ;
    }

    public function pm_link() {
        if( !$this->link_to_backend() ) {
            $pages   = get_option('pm_pages', []);
            $project = isset( $pages['project'] ) ? intval( $pages['project'] ) : '';

            if ( $project ) {
                return get_permalink( $project );
            }
        }
        return admin_url( 'admin.php?page=pm_projects' );
    }

    function notify_manager() {
        return apply_filters( 'wedevs_notify_project_managers', false );
    }
    /**
     * Get WordPress blog name.
     *
     * @return string
     */
    public function get_blogname() {
        return wp_specialchars_decode( get_option( 'blogname' ), ENT_QUOTES );
    }
    
    /**
     * Send one mail per recipient language, each built in that language.
     *
     * @since WP_PM_SINCE
     *
     * @param string[] $emails Recipient addresses; one with no account gets the site language.
     * @param callable $build  Returns [ subject, message ]; runs once per language, so translate inside it.
     *
     * @return void
     */
    public function send_localized( array $emails, callable $build ) {
        $groups = [];

        foreach ( array_filter( $emails ) as $email ) {
            $user   = get_user_by( 'email', $email );
            $locale = $user ? get_user_locale( $user ) : get_locale();

            $groups[ $locale ][] = $email;
        }

        foreach ( $groups as $locale => $to ) {
            $switched = switch_to_locale( $locale );

            try {
                list( $subject, $message ) = $build();
                $this->send( $to, $subject, $message );
            } finally {
                if ( $switched ) {
                    restore_previous_locale();
                }
            }
        }
    }

    /**
     * Name of a commentable type in the current language.
     *
     * @since WP_PM_SINCE
     *
     * @param string $type Commentable type.
     *
     * @return string
     */
    protected function commentable_label( $type ) {
        switch ( $type ) {
            case 'discussion_board':
                return __( 'Message', 'wedevs-project-manager' );
            case 'task_list':
                return __( 'Task List', 'wedevs-project-manager' );
            case 'file':
                return __( 'File', 'wedevs-project-manager' );
            case 'milestone':
                return __( 'Milestone', 'wedevs-project-manager' );
            default:
                return __( 'Task', 'wedevs-project-manager' );
        }
    }

    public static function send( $to, $subject, $message, $headers = [], $attachments = null ) {

        $blogname     = self::getInstance()->get_blogname();
        $server_name = isset( $_SERVER['SERVER_NAME'] ) ? sanitize_text_field( wp_unslash( $_SERVER['SERVER_NAME'] ) ): '';
        $no_reply     = 'no-reply@' . preg_replace( '#^www\.#', '', strtolower( $server_name  ) );
        $content_type = 'Content-Type: text/html';
        $charset      = 'Charset: UTF-8';
        $from_email   = self::getInstance()->from_email();
        $from         = "From: $blogname <$from_email>";
        $reply_to     = "Reply-To: $no_reply";

        if ( self::getInstance()->is_bcc_enable() ) {

            if ( is_array( $to ) ) {
                $bcc     = 'Bcc: ' . implode(',', $to);
            } else {
                $bcc     = 'Bcc: ' . $to;
            }

            $headers = array(
                $from,
                $bcc,
                $reply_to,
                $content_type,
                $charset,
            );

            return wp_mail( $from_email, $subject, wp_kses_post( htmlspecialchars_decode( $message ) ), $headers, $attachments );
            
        } else {
            
            $headers = array(
                $reply_to,
                $content_type,
                $charset,
                $from,
            );
            
            return wp_mail( $to, $subject, wp_kses_post( htmlspecialchars_decode( $message ) ), $headers, $attachments );
        }
    }
}
