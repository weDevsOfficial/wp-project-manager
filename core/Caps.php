<?php

namespace WeDevs\PM\Core;

use WeDevs\PM\Task\Models\Task;
use WeDevs\PM\Task\DataStore\Task_Store;
use WeDevs\PM\Task_List\Models\Task_List;
use WeDevs\PM\Task_List\DataStore\Task_List_Store;
use WeDevs\PM\Core\Abstracts\Base_Store;
use WeDevs\PM\Milestone\DataStore\Milestone_Store;
use WeDevs\PM\Discussion_Board\DataStore\Discussion_Board_Store;
use WeDevs\PM\Comment\DataStore\Comment_Store;
use WeDevs\PM\File\DataStore\File_Store;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Project Manager meta capabilities, mapped through WordPress core's map_meta_cap.
 *
 * One place decides object access. Callers ask WordPress:
 *
 *     current_user_can( 'pm_view_project', $project_id )
 *     current_user_can( 'pm_edit_task', $task_id, $project_id )
 *
 * Object capabilities load the object and require it to belong to the given
 * project, so an id from another project is refused (cross-project IDOR).
 * The rules match the permission classes in core/Permissions they replace.
 */
class Caps {

    /**
     * Meta capability => method deciding it.
     *
     * @var array
     */
    const MAP = [
        'pm_view_project'       => 'view_project',
        'pm_manage_project'     => 'manage_project',
        'pm_create_task'        => 'create_task',
        'pm_sort_tasks'         => 'sort_tasks',
        'pm_create_list'        => 'create_list',
        'pm_create_milestone'   => 'create_milestone',
        'pm_create_discussion'  => 'create_discussion',
        'pm_create_file'        => 'create_file',
        'pm_edit_task'          => 'edit_task',
        'pm_complete_task'      => 'complete_task',
        'pm_delete_task'        => 'delete_task',
        'pm_edit_list'          => 'edit_list',
        'pm_edit_milestone'     => 'edit_milestone',
        'pm_edit_discussion'    => 'edit_discussion',
        'pm_edit_comment'       => 'edit_comment',
        'pm_edit_file'          => 'edit_file',
        'pm_view_user'          => 'view_user',
        'pm_list_users'         => 'list_users',
    ];

    /**
     * Hook the map into WordPress.
     *
     * @return void
     */
    public static function register() {
        add_filter( 'map_meta_cap', [ __CLASS__, 'map_meta_cap' ], 10, 4 );
    }

    /**
     * Resolve a pm_* meta capability to `exist` (allowed) or `do_not_allow`.
     *
     * @param string[] $caps    Primitive caps WordPress would check.
     * @param string   $cap     Capability being checked.
     * @param int      $user_id User being checked.
     * @param array    $args    Object id, then project id.
     *
     * @return string[]
     */
    public static function map_meta_cap( $caps, $cap, $user_id, $args ) {
        if ( ! isset( self::MAP[ $cap ] ) ) {
            return $caps;
        }

        $user_id = (int) $user_id;
        $first   = isset( $args[0] ) && is_scalar( $args[0] ) ? absint( $args[0] ) : 0;
        $second  = isset( $args[1] ) && is_scalar( $args[1] ) ? absint( $args[1] ) : 0;

        if ( ! $user_id ) {
            return [ 'do_not_allow' ];
        }

        $method = self::MAP[ $cap ];

        return self::$method( $user_id, $first, $second ) ? [ 'exist' ] : [ 'do_not_allow' ];
    }

    // ---------------------------------------------------------------- projects

    private static function is_pm_manager( $user_id ) {
        return wedevs_pm_user_can_access( wedevs_pm_manager_cap_slug(), $user_id );
    }

    private static function view_project( $user_id, $project_id ) {
        return self::is_pm_manager( $user_id )
            || ( $project_id && wedevs_pm_user_can( 'view_project', $project_id, $user_id ) );
    }

    /**
     * Project manager of $project_id, or a PM manager/admin.
     *
     * @param int $user_id    User.
     * @param int $project_id Project.
     *
     * @return bool
     */
    public static function manage_project( $user_id, $project_id ) {
        return $project_id && ( self::is_pm_manager( $user_id ) || wedevs_pm_is_manager( $project_id, $user_id ) );
    }

    /**
     * Create rights: a project member, then Pro's per-role setting via the
     * long-standing wedevs_pm_check_permission filter.
     */
    private static function can_create( $user_id, $project_id, $action ) {
        return self::view_project( $user_id, $project_id )
            && (bool) apply_filters( 'wedevs_pm_check_permission', true, $project_id, $action );
    }

    private static function create_task( $user_id, $project_id ) {
        return self::can_create( $user_id, $project_id, 'create_task' );
    }

    /**
     * Reorder or move tasks in the project's lists: a project manager, or a
     * member who may create tasks there.
     */
    private static function sort_tasks( $user_id, $project_id ) {
        return self::manage_project( $user_id, $project_id ) || self::create_task( $user_id, $project_id );
    }

    private static function create_list( $user_id, $project_id ) {
        return self::can_create( $user_id, $project_id, 'create_list' );
    }

    private static function create_milestone( $user_id, $project_id ) {
        return self::can_create( $user_id, $project_id, 'create_milestone' );
    }

    private static function create_discussion( $user_id, $project_id ) {
        return self::can_create( $user_id, $project_id, 'create_message' );
    }

    private static function create_file( $user_id, $project_id ) {
        return self::can_create( $user_id, $project_id, 'create_file' );
    }

    // ---------------------------------------------------------------- objects

    /**
     * Load an object of $model that belongs to $project_id, or null.
     *
     * Public so add-ons (Pro) bind their own objects the same way.
     *
     * @param string|Base_Store $model Eloquent model class with id and project_id, Task::class,
     *                                Task_List::class, or a data store.
     * @param int    $id         Object id.
     * @param int    $project_id Project id from the route.
     *
     * @return object|null
     */
    public static function in_project( $model, $id, $project_id ) {
        if ( ! $id || ! $project_id ) {
            return null;
        }

        // Task and Task_List are data-store rows now; Pro still passes their class names.
        $stores = [ Task::class => Task_Store::class, Task_List::class => Task_List_Store::class ];

        if ( is_string( $model ) && isset( $stores[ ltrim( $model, '\\' ) ] ) ) {
            $model = new $stores[ ltrim( $model, '\\' ) ]();
        }

        if ( $model instanceof Base_Store ) {
            return $model->in_project( $id, $project_id );
        }

        return $model::where( 'id', $id )->where( 'project_id', $project_id )->first();
    }

    /**
     * Edit rule shared by tasks, lists, milestones, discussions, comments and
     * files: the project's manager, or the object's creator while still in the project.
     */
    private static function edit_object( $model, $user_id, $id, $project_id ) {
        $object = self::in_project( $model, $id, $project_id );

        if ( ! $object || ! self::view_project( $user_id, $project_id ) ) {
            return false;
        }

        return self::manage_project( $user_id, $project_id ) || (int) $object->created_by === $user_id;
    }

    private static function edit_task( $user_id, $task_id, $project_id ) {
        return self::edit_object( Task::class, $user_id, $task_id, $project_id );
    }

    private static function complete_task( $user_id, $task_id, $project_id ) {
        $task = self::in_project( Task::class, $task_id, $project_id );

        // A creator or assignee removed from the project loses the task with it.
        if ( ! $task || ! self::view_project( $user_id, $project_id ) ) {
            return false;
        }

        return self::manage_project( $user_id, $project_id )
            || (int) $task->created_by === $user_id
            || wedevs_pm_user_can_complete_task( $task, $user_id );
    }

    private static function delete_task( $user_id, $task_id, $project_id ) {
        return self::edit_object( Task::class, $user_id, $task_id, $project_id );
    }

    private static function edit_list( $user_id, $id, $project_id ) {
        return self::edit_object( Task_List::class, $user_id, $id, $project_id );
    }

    private static function edit_milestone( $user_id, $id, $project_id ) {
        return self::edit_object( new Milestone_Store(), $user_id, $id, $project_id );
    }

    private static function edit_discussion( $user_id, $id, $project_id ) {
        return self::edit_object( new Discussion_Board_Store(), $user_id, $id, $project_id );
    }

    private static function edit_comment( $user_id, $id, $project_id ) {
        return self::edit_object( new Comment_Store(), $user_id, $id, $project_id );
    }

    private static function edit_file( $user_id, $id, $project_id ) {
        return self::edit_object( new File_Store(), $user_id, $id, $project_id );
    }

    // ---------------------------------------------------------------- users

    /**
     * A user may read their own record; PM managers may read anyone's.
     */
    private static function view_user( $user_id, $target_id ) {
        return $target_id === $user_id || wedevs_pm_user_can_access( false, $user_id );
    }

    private static function list_users( $user_id ) {
        return user_can( $user_id, 'list_users' ) || self::is_pm_manager( $user_id );
    }
}
