<?php

namespace WeDevs\PM\Comment\Observers;

use WeDevs\PM\Core\Database\Model_Observer;
use WeDevs\PM\Comment\Models\Comment;
use WeDevs\PM\Comment\DataStore\Comment_Store;
use WeDevs\PM\Activity\DataStore\Activity_Store;
use WeDevs\PM\Task\DataStore\Task_Store;
use WeDevs\PM\Task\Models\Task;
use WeDevs\PM\Task_List\Models\Task_List;
use WeDevs\PM\Task_List\DataStore\Task_List_Store;
use WeDevs\PM\Project\DataStore\Project_Store;
use WeDevs\PM\Project\Models\Project;
use WeDevs\PM\Discussion_Board\Models\Discussion_Board as Board;
use WeDevs\PM\Milestone\Models\Milestone;
use WeDevs\PM\File\Models\File;
use WeDevs\PM\File\DataStore\File_Store;
use WeDevs\PM\Discussion_Board\DataStore\Discussion_Board_Store;
use WeDevs\PM\Milestone\DataStore\Milestone_Store;
use WeDevs\PM\Core\File_System\File_System;
use Reflection;

class Comment_Observer extends Model_Observer {

    public function created( $comment ) {
        $action_type = 'create';
        $this->log_activity( $comment, $action_type );
    }

    public function deleting( $comment ) {
        $action_type = 'delete';
        $this->log_activity( $comment, $action_type );
    }

    public function updated( $resource, $old = null ) {
        $this->call_attribute_methods( $resource, $old );
    }

    protected function content( Comment $comment, $old_value ) {
        $action_type = 'update';
        $this->log_activity( $comment, $action_type );
    }

    private function log_activity( Comment $comment, $action_type ) {
        $parent_comment = ( new Comment_Store() )->parent_comment( $comment->id );
        if ( ! $parent_comment ) {
            return; // can't resolve the thread root — skip activity logging
        }
        $commentable_type = $parent_comment->commentable_type;
        $commentable = $this->get_commentable( $parent_comment );
        if ( ! $commentable ) {
            return; // commentable (task/discussion/file) gone — skip logging
        }

        switch ( $commentable_type ) {
            case 'task':
                $this->comment_on_task( $comment, $commentable, $action_type );
                break;

            case 'task_list':
                $this->comment_on_task_list( $comment, $commentable, $action_type );
                break;

            case 'discussion_board':
                $this->comment_on_discussion_board( $comment, $commentable, $action_type );
                break;

            case 'milestone':
                $this->comment_on_milestone( $comment, $commentable, $action_type );
                break;

            case 'project':
                $this->comment_on_project( $comment, $commentable, $action_type );
                break;

            case 'file':
                $this->comment_on_file( $comment, $commentable, $action_type );
                break;
        }
    }

    /** Adds the parent comment id to a reply's activity meta, so the feed can open its thread. */
    private function with_parent( Comment $comment, array $meta ) {
        if ( 'comment' === $comment->commentable_type ) {
            $meta['parent_comment_id'] = (int) $comment->commentable_id;
        }

        return $meta;
    }

    /** Flags whether a comment body contains a Drive / Meet link (for activity icons). */
    private function gw_meta( Comment $comment ) {
        $content = (string) $comment->content;
        return [
            'has_drive' => ( strpos( $content, 'drive.google.com' ) !== false || strpos( $content, 'docs.google.com' ) !== false ),
            'has_meet'  => ( strpos( $content, 'meet.google.com' ) !== false ),
        ];
    }

    private function comment_on_task( Comment $comment, Task $task, $action_type ) {
        $meta = [
            'comment_id' => $comment->id,
            'task_title' => $task->title,
        ];
        // Don't mark a deleted comment with Drive/Meet icons.
        if ( $action_type !== 'delete' ) {
            $meta = array_merge( $meta, $this->gw_meta( $comment ) );
        }

        if ( $action_type == 'create' && $comment->commentable_type == 'comment' ) {
            $action = 'reply_comment_on_task';
        } else if ( $action_type == 'update' && $comment->commentable_type == 'comment' ) {
            $action = 'update_reply_comment_on_task';
        } else if ( $action_type == 'delete' && $comment->commentable_type == 'comment' ) {
            $action = 'delete_reply_comment_on_task';
        } else if ( $action_type == 'create' ) {
            $action = 'comment_on_task';
        } else if ( $action_type == 'delete' ) {
            $action = 'delete_comment_on_task';
        }
        else if ( $action_type == 'update' ) {
            $action = 'update_comment_on_task';
        }

        ( new Activity_Store() )->create_item([
            'actor_id'      => get_current_user_id(),
            'action'        => $action,
            'action_type'   => $action_type,
            'resource_id'   => $task->id,
            'resource_type' => 'task',
            'meta'          => $this->with_parent( $comment, $meta ),
            'project_id'    => $comment->project_id,
        ]);
    }

    private function comment_on_task_list( Comment $comment, Task_List $list, $action_type ) {
        $meta = [
            'comment_id' => $comment->id,
            'task_list_title' => $list->title,
        ];

        if ( $action_type == 'create' && $comment->commentable_type == 'comment' ) {
            $action = 'reply_comment_on_task_list';
        } elseif ( $action_type == 'update' && $comment->commentable_type == 'comment' ) {
            $action = 'update_reply_comment_on_task_list';
        } elseif ( $action_type == 'delete' && $comment->commentable_type == 'comment' ) {
            $action = 'delete_reply_comment_on_task_list';
        } elseif ( $action_type == 'create' ) {
            $action = 'comment_on_task_list';
        } elseif ( $action_type == 'update' ) {
            $action = 'update_comment_on_task_list';
        } elseif ( $action_type == 'delete' ) {
            $action = 'delete_comment_on_task_list';
        }

        ( new Activity_Store() )->create_item([
            'actor_id'      => get_current_user_id(),
            'action'        => $action,
            'action_type'   => $action_type,
            'resource_id'   => $list->id,
            'resource_type' => 'task_list',
            'meta'          => $this->with_parent( $comment, $meta ),
            'project_id'    => $comment->project_id,
        ]);
    }

    private function comment_on_discussion_board( Comment $comment, Board $board, $action_type ) {
        $meta = [
            'comment_id' => $comment->id,
            'discussion_board_title' => $board->title,
        ];

        if ( $action_type == 'create' && $comment->commentable_type == 'comment' ) {
            $action = 'reply_comment_on_discussion_board';
        } elseif ( $action_type == 'update' && $comment->commentable_type == 'comment' ) {
            $action = 'update_reply_comment_on_discussion_board';
        } elseif ( $action_type == 'delete' && $comment->commentable_type == 'comment' ) {
            $action = 'delete_reply_comment_on_discussion_board';
        } elseif ( $action_type == 'create' ) {
            $action = 'comment_on_discussion_board';
        } elseif ( $action_type == 'update' ) {
            $action = 'update_comment_on_discussion_board';
        } elseif ( $action_type == 'delete' ) {
            $action = 'delete_comment_on_discussion_board';
        }

        ( new Activity_Store() )->create_item([
            'actor_id'      => get_current_user_id(),
            'action'        => $action,
            'action_type'   => $action_type,
            'resource_id'   => $board->id,
            'resource_type' => 'discussion_board',
            'meta'          => $this->with_parent( $comment, $meta ),
            'project_id'    => $comment->project_id,
        ]);
    }

    private function comment_on_milestone( Comment $comment, Milestone $milestone, $action_type ) {
        $meta = [
            'comment_id' => $comment->id,
            'milestone_title' => $milestone->title,
        ];

        if ( $action_type == 'create' && $comment->commentable_type == 'comment' ) {
            $action = 'reply_comment_on_milestone';
        } elseif ( $action_type == 'update' && $comment->commentable_type == 'comment' ) {
            $action = 'update_reply_comment_on_milestone';
        }  elseif ( $action_type == 'delete' && $comment->commentable_type == 'comment' ) {
            $action = 'delete_reply_comment_on_milestone';
        } elseif ( $action_type == 'create' ) {
            $action = 'comment_on_milestone';
        } elseif ( $action_type == 'update' ) {
            $action = 'update_comment_on_milestone';
        } elseif ( $action_type == 'delete' ) {
            $action = 'delete_comment_on_milestone';
        }

        ( new Activity_Store() )->create_item([
            'actor_id'      => get_current_user_id(),
            'action'        => $action,
            'action_type'   => $action_type,
            'resource_id'   => $milestone->id,
            'resource_type' => 'milestone',
            'meta'          => $this->with_parent( $comment, $meta ),
            'project_id'    => $comment->project_id,
        ]);
    }

    private function comment_on_project( Comment $comment, Project $project, $action_type ) {
        $meta = [
            'comment_id' => $comment->id,
            'project_title' => $project->title,
        ];

        if ( $action_type == 'create' && $comment->commentable_type == 'comment' ) {
            $action = 'reply_comment_on_project';
        } elseif ( $action_type == 'update' && $comment->commentable_type == 'comment' ) {
            $action = 'update_reply_comment_on_project';
        } elseif ( $action_type == 'create' ) {
            $action = 'comment_on_project';
        } elseif ( $action_type == 'update' ) {
            $action = 'update_comment_on_project';
        }

        ( new Activity_Store() )->create_item([
            'actor_id'      => get_current_user_id(),
            'action'        => $action,
            'action_type'   => $action_type,
            'resource_id'   => $project->id,
            'resource_type' => 'project',
            'meta'          => $this->with_parent( $comment, $meta ),
            'project_id'    => $comment->project_id,
        ]);
    }

    private function comment_on_file( Comment $comment, File $file, $action_type ) {
        $physical_file = File_System::get_file( $file->attachment_id );
        // The attachment can be gone (deleted from Media): log the comment without a file link.
        $physical_file = is_array( $physical_file ) ? $physical_file : [ 'url' => '', 'name' => '', 'file_extension' => '' ];

        $meta = [
            'comment_id'    => $comment->id,
            'parent'        => $file->parent,
            // No nonce in stored meta: each viewer gets their own at response time.
            'file_url'      => $physical_file['url'] ? remove_query_arg( '_wpnonce', $physical_file['url'] ) : '',
            'file_title'    => $physical_file['name'] ? $physical_file['name'] . '.' . $physical_file['file_extension'] : '',
            'attachment_id' => $file->attachment_id,
        ];

        if ( $action_type == 'create' && $comment->commentable_type == 'comment' ) {
            $action = 'reply_comment_on_file';
        } elseif ( $action_type == 'update' && $comment->commentable_type == 'comment' ) {
            $action = 'update_reply_comment_on_file';
        } elseif ( $action_type == 'delete' && $comment->commentable_type == 'comment' ) {
            $action = 'delete_reply_comment_on_file';
        } elseif ( $action_type == 'create' ) {
            $action = 'comment_on_file';
        } elseif ( $action_type == 'update' ) {
            $action = 'update_comment_on_file';
        } elseif ( $action_type == 'delete' ) {
            $action = 'delete_comment_on_file';
        }

        ( new Activity_Store() )->create_item([
            'actor_id'      => get_current_user_id(),
            'action'        => $action,
            'action_type'   => $action_type,
            'resource_id'   => $file->id,
            'resource_type' => 'file',
            'meta'          => $this->with_parent( $comment, $meta ),
            'project_id'    => $comment->project_id,
        ]);
    }

    private function get_commentable( Comment $comment ) {
        $commentable = null;

        switch ( $comment->commentable_type ) {
            case 'task':
                $commentable = ( new Task_Store() )->read( $comment->commentable_id );
                break;

            case 'task_list':
                $commentable = ( new Task_List_Store() )->read( $comment->commentable_id );
                break;

            case 'discussion_board':
                $commentable = ( new Discussion_Board_Store() )->read( $comment->commentable_id );
                break;

            case 'milestone':
                $commentable = ( new Milestone_Store() )->read( $comment->commentable_id );
                break;

            case 'project':
                $commentable = ( new Project_Store() )->read( $comment->commentable_id );
                break;

            case 'file':
                $commentable = ( new File_Store() )->read( $comment->commentable_id );
                break;
        }

        return $commentable;
    }
}
