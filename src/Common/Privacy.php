<?php

namespace WeDevs\PM\Common;

use WeDevs\PM\Core\Abstracts\Base_Model;
use WeDevs\PM\Common\DataStore\Meta_Store;
use WeDevs\PM\Settings\DataStore\Settings_Store;
use WeDevs\PM\User\DataStore\User_Role_Store;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * One place for "who may see private items".
 *
 * Tasks, lists, milestones, discussions and files can be private. A project
 * member who lacks the matching view_private_* capability in that project
 * (clients by default) must not receive them from any query, unless they
 * made the item or, for a task, are assigned to it. Sub-tasks of a hidden
 * task and what a hidden folder holds are hidden with it, and so are the
 * comments, replies and files attached to a hidden item.
 *
 * An item counts as private when its is_private column is set, or when the
 * older pm_meta `privacy` flag is set (lists and files only had the meta).
 *
 * The private ids are looked up once per request, only inside the projects
 * where the user may not see them, and queries filter with a plain id list:
 * correlated "NOT IN ( SELECT ... UNION ... )" subqueries made large sites
 * take tens of seconds per request.
 */
class Privacy {

    /**
     * Resource type => [ capability, table with is_private or null ].
     *
     * @var array
     */
    const TYPES = [
        'task'             => [ 'view_private_task', 'pm_tasks' ],
        'task_list'        => [ 'view_private_list', 'pm_boards' ],
        'milestone'        => [ 'view_private_milestone', 'pm_boards' ],
        'discussion_board' => [ 'view_private_message', 'pm_boards' ],
        'file'             => [ 'view_private_file', null ],
    ];

    /**
     * Per-request caches.
     *
     * @var array
     */
    private static $hidden = [];
    private static $ids    = [];

    /**
     * Forget the per-request lists after a write (privacy, roles, settings).
     *
     * @return void
     */
    public static function flush() {
        self::$hidden = [];
        self::$ids    = [];
    }

    /**
     * Projects of the user where they may NOT see private items of $type.
     *
     * Empty for PM managers and admins, who see everything.
     *
     * @param string $type    A key of TYPES.
     * @param int    $user_id Defaults to the current user.
     *
     * @return int[]
     */
    public static function hidden_projects( $type, $user_id = 0 ) {
        $user_id = $user_id ? (int) $user_id : get_current_user_id();
        $key     = $type . ':' . $user_id;

        if ( isset( self::$hidden[ $key ] ) ) {
            return self::$hidden[ $key ];
        }

        if ( ! isset( self::TYPES[ $type ] ) || wedevs_pm_has_manage_capability( $user_id ) ) {
            return self::$hidden[ $key ] = [];
        }

        $project_ids = array_keys( ( new User_Role_Store() )->role_ids( $user_id ) );
        $cap         = self::TYPES[ $type ][0];

        // The role capabilities of every member project in one query, not one per project and type.
        ( new Settings_Store() )->prime( $project_ids, 'capabilities' );

        return self::$hidden[ $key ] = array_values( array_filter( $project_ids, function ( $project_id ) use ( $cap, $user_id ) {
            return ! wedevs_pm_user_can( $cap, $project_id, $user_id );
        } ) );
    }

    /**
     * Ids of private items of $type the user may not see: neither made by
     * them nor, for tasks, assigned to them. For files also those attached to
     * a hidden item or comment.
     *
     * @param string $type    A key of TYPES.
     * @param int    $user_id Defaults to the current user.
     *
     * @return int[]
     */
    public static function hidden_ids( $type, $user_id = 0 ) {
        $user_id = $user_id ? (int) $user_id : get_current_user_id();
        $key     = $type . ':' . $user_id;

        if ( isset( self::$ids[ $key ] ) ) {
            return self::$ids[ $key ];
        }

        $ids = self::flagged_ids( $type, $user_id );

        return self::$ids[ $key ] = 'file' === $type ? self::with_attached( $ids, $user_id ) : $ids;
    }

    /**
     * The hidden files plus the files attached to a hidden item, or to a
     * comment on one, that the user did not upload.
     *
     * @param int[] $files   Files hidden by their own flag or folder.
     * @param int   $user_id User id.
     *
     * @return int[]
     */
    private static function with_attached( array $files, $user_id ) {
        global $wpdb;

        $table  = esc_sql( wedevs_pm_tb_prefix() . 'pm_files' );
        $hidden = [ 'comment' => self::comments_on( 'file', $files ) ];

        foreach ( array_diff( array_keys( self::TYPES ), [ 'file' ] ) as $type ) {
            $hidden[ $type ]   = self::hidden_ids( $type, $user_id );
            $hidden['comment'] = array_merge( $hidden['comment'], self::hidden_comment_ids( $type, $user_id ) );
        }

        // A hidden file can have comments, which can have files again.
        // shortcut: follows 10 levels; raise the bound if deeper chains appear.
        for ( $depth = 0; $depth < 10; $depth++ ) {
            $attached = [];

            foreach ( array_filter( $hidden ) as $type => $ids ) {
                $attached[] = "( fileable_type = '{$type}' AND fileable_id IN (" . self::in( $ids ) . ') )';
            }

            if ( ! $attached ) {
                break;
            }

            $found  = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$table} WHERE ( created_by IS NULL OR created_by != %d ) AND ( " . implode( ' OR ', $attached ) . ' )', $user_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- table escaped, types from TYPES, lists of ints.
            $found  = array_values( array_diff( array_map( 'absint', $found ), $files ) );
            $files  = array_merge( $files, $found );
            $hidden = [ 'comment' => self::comments_on( 'file', $found ) ];
        }

        return $files;
    }

    /**
     * Ids of the comments on these items, and of the replies under them.
     *
     * @param string $type Commentable type.
     * @param int[]  $ids  Item ids.
     *
     * @return int[]
     */
    private static function comments_on( $type, array $ids ) {
        global $wpdb;

        $table    = esc_sql( wedevs_pm_tb_prefix() . 'pm_comments' );
        $comments = [];

        // shortcut: follows 10 levels of replies (new ones are one level deep); raise the bound if deeper threads appear.
        for ( $depth = 0; $ids && $depth < 10; $depth++ ) {
            $ids      = array_map( 'absint', $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$table} WHERE commentable_type = %s AND commentable_id IN (" . self::in( $ids ) . ')', $type ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- table escaped, list of ints.
            $ids      = array_values( array_diff( $ids, $comments ) );
            $comments = array_merge( $comments, $ids );
            $type     = 'comment';
        }

        return $comments;
    }

    /**
     * Ids of $type the user may not see because of a private flag: their own,
     * or that of the list, parent task or folder that holds them.
     *
     * @param string $type    A key of TYPES.
     * @param int    $user_id User id.
     *
     * @return int[]
     */
    private static function flagged_ids( $type, $user_id ) {
        global $wpdb;

        $projects = self::hidden_projects( $type, $user_id );

        if ( ! $projects ) {
            return [];
        }

        $in      = self::in( $projects );
        $tb_meta = esc_sql( wedevs_pm_tb_prefix() . 'pm_meta' );
        // Files keep their flag under 'private' (any truthy value), the others under 'privacy' = '1'.
        $flag    = 'file' === $type
            ? "meta_key = 'private' AND meta_value NOT IN ( '0', '', 'false' )"
            : "meta_key = 'privacy' AND meta_value = '1'";
        $ids     = $wpdb->get_col( $wpdb->prepare(
            "SELECT entity_id FROM {$tb_meta} WHERE entity_type = %s AND {$flag} AND project_id IN ({$in})", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $flag is a constant, $in is a list of ints.
            $type
        ) );

        $table = self::TYPES[ $type ][1];

        if ( $table ) {
            $table = esc_sql( wedevs_pm_tb_prefix() . $table );
            $ids   = array_merge( $ids, $wpdb->get_col( "SELECT id FROM {$table} WHERE is_private = 1 AND project_id IN ({$in})" ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- table escaped, $in is a list of ints.
        }

        // A task inside a private list is private too.
        if ( 'task' === $type ) {
            $lists = self::hidden_ids( 'task_list', $user_id );

            if ( $lists ) {
                $tb_boardables = esc_sql( wedevs_pm_tb_prefix() . 'pm_boardables' );
                $ids           = array_merge( $ids, $wpdb->get_col( "SELECT boardable_id FROM {$tb_boardables} WHERE board_type = 'task_list' AND boardable_type = 'task' AND board_id IN (" . self::in( $lists ) . ')' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- table escaped, list of ints.
            }
        }

        return self::not_own( $type, array_values( array_unique( array_map( 'absint', $ids ) ) ), $projects, $user_id );
    }

    /**
     * Drop from $ids the items the user made and, for tasks, the ones they are
     * assigned to. Then add the sub-tasks of the hidden tasks and the content
     * of the hidden folders, which are hidden with them.
     *
     * @param string $type     A key of TYPES.
     * @param int[]  $ids      Private ids in $projects.
     * @param int[]  $projects Projects where the user may not see them.
     * @param int    $user_id  User id.
     *
     * @return int[]
     */
    private static function not_own( $type, array $ids, array $projects, $user_id ) {
        global $wpdb;

        if ( ! $ids ) {
            return [];
        }

        $tables = [ 'task' => 'pm_tasks', 'file' => 'pm_files' ];
        $table  = esc_sql( wedevs_pm_tb_prefix() . ( isset( $tables[ $type ] ) ? $tables[ $type ] : 'pm_boards' ) );
        $in     = self::in( $projects );
        $sql    = $wpdb->prepare( "SELECT id FROM {$table} WHERE project_id IN ({$in}) AND created_by = %d", $user_id ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table escaped, list of ints.

        if ( 'task' === $type ) {
            $assignees = esc_sql( wedevs_pm_tb_prefix() . 'pm_assignees' );
            $sql      .= $wpdb->prepare( " UNION SELECT a.task_id FROM {$assignees} a INNER JOIN {$table} t ON t.id = a.task_id WHERE t.project_id IN ({$in}) AND a.assigned_to = %d", $user_id ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- tables escaped, list of ints.
        }

        $own    = array_map( 'absint', $wpdb->get_col( $sql ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- prepared above.
        $hidden = array_values( array_diff( $ids, $own ) );

        if ( ! isset( $tables[ $type ] ) ) {
            return $hidden;
        }

        $children = 'task' === $type
            ? 'SELECT id FROM ' . esc_sql( wedevs_pm_tb_prefix() . 'pm_tasks' ) . ' WHERE parent_id IN '
            : 'SELECT id FROM ' . esc_sql( wedevs_pm_tb_prefix() . 'pm_files' ) . ' WHERE parent IN ';
        $level    = $hidden;

        // shortcut: follows 10 levels of sub-tasks and nested folders; raise the bound if deeper trees appear.
        for ( $depth = 0; $level && $depth < 10; $depth++ ) {
            $level  = array_values( array_diff( array_map( 'absint', $wpdb->get_col( $children . '(' . self::in( $level ) . ')' ) ), $own, $hidden ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- tables escaped, list of ints.
            $hidden = array_merge( $hidden, $level );
        }

        return $hidden;
    }

    /**
     * Whether a stored item is private and hidden from the user, as the lists
     * show it: its creator (and a task's assignees) still see it.
     *
     * @param string     $type    A key of TYPES.
     * @param Base_Model $item    Stored row.
     * @param int        $user_id Defaults to the current user.
     *
     * @return bool
     */
    public static function hides( $type, Base_Model $item, $user_id = 0 ) {
        $user_id = $user_id ? (int) $user_id : get_current_user_id();

        return in_array( $item->get_id(), self::hidden_ids( $type, $user_id ), true );
    }

    /**
     * Ids of comments, and their replies, on private items of $type the user
     * may not see.
     *
     * @param string $type    A key of TYPES.
     * @param int    $user_id Defaults to the current user.
     *
     * @return int[]
     */
    public static function hidden_comment_ids( $type, $user_id = 0 ) {
        $user_id = $user_id ? (int) $user_id : get_current_user_id();
        $key     = 'comment:' . $type . ':' . $user_id;

        if ( isset( self::$ids[ $key ] ) ) {
            return self::$ids[ $key ];
        }

        $items = self::hidden_ids( $type, $user_id );
        $ids   = self::comments_on( $type, $items );

        // A task's automatic "marked as done" notes are comments of their own type.
        if ( 'task' === $type ) {
            $ids = array_merge( $ids, self::comments_on( 'task_activity', $items ) );
        }

        return self::$ids[ $key ] = $ids;
    }

    /**
     * Ids of comments on any private item the user may not see.
     *
     * @param int $user_id Defaults to the current user.
     *
     * @return int[]
     */
    public static function hidden_comments( $user_id = 0 ) {
        $ids = [];

        foreach ( array_keys( self::TYPES ) as $type ) {
            $ids = array_merge( $ids, self::hidden_comment_ids( $type, $user_id ) );
        }

        return $ids;
    }

    /**
     * Condition that drops private items of $type the user may not see.
     *
     * @param string $type      A key of TYPES.
     * @param string $id_col    Column holding the item id, e.g. "wp_pm_boards.id".
     * @param string $owner_sql Prepared condition under which the user keeps the
     *                          item anyway (creator, assignee), or ''.
     * @param int    $user_id   Defaults to the current user.
     *
     * @return string " AND ( ... )" or ''.
     */
    public static function where_visible( $type, $id_col, $owner_sql = '', $user_id = 0 ) {
        $ids = self::hidden_ids( $type, $user_id );

        if ( ! $ids ) {
            return '';
        }

        $sql = "{$id_col} NOT IN (" . self::in( $ids ) . ')';

        return $owner_sql ? " AND ( {$sql} OR ( {$owner_sql} ) )" : " AND {$sql}";
    }

    /**
     * Condition that drops comments on private items the user may not see.
     *
     * @param string $comments_table Comments table name (or alias) in the query.
     * @param int    $user_id        Defaults to the current user.
     *
     * @return string " AND ..." or ''.
     */
    public static function where_comment_visible( $comments_table, $user_id = 0 ) {
        $ids = self::hidden_comments( $user_id );

        return $ids ? " AND {$comments_table}.id NOT IN (" . self::in( $ids ) . ')' : '';
    }

    /**
     * Condition that drops activities about private items, and about comments
     * on private items, that the user may not see.
     *
     * @param string $activity_table Activities table name (or alias) in the query.
     * @param int    $user_id        Defaults to the current user.
     *
     * @return string " AND ..." or ''.
     */
    public static function where_activity_visible( $activity_table, $user_id = 0 ) {
        global $wpdb;

        $sql      = '';
        $comments = [];

        foreach ( array_keys( self::TYPES ) as $type ) {
            $ids = self::hidden_ids( $type, $user_id );

            if ( $ids ) {
                $sql .= $wpdb->prepare( " AND NOT ( {$activity_table}.resource_type = %s", $type ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from code.
                    . " AND {$activity_table}.resource_id IN (" . self::in( $ids ) . ') )';
            }

            $comments = array_merge( $comments, self::hidden_comment_ids( $type, $user_id ) );
        }

        if ( $comments ) {
            $sql .= " AND NOT ( {$activity_table}.resource_type = 'comment' AND {$activity_table}.resource_id IN (" . self::in( $comments ) . ') )';
        }

        return $sql;
    }

    /**
     * 1 when a request's privacy value means private ('true', '1', true, 1, 'on'), else 0.
     *
     * @param mixed $value Request value.
     *
     * @return int
     */
    public static function flag( $value ) {
        return filter_var( $value, FILTER_VALIDATE_BOOLEAN ) ? 1 : 0;
    }

    /**
     * Keep the older pm_meta `privacy` flag equal to the is_private column of
     * tasks, lists, milestones and discussions, for add-ons that read either.
     * Runs on wedevs_pm_created, and on wedevs_pm_updated when the column changed.
     *
     * @param mixed $item Stored row.
     * @param mixed $old  The row before an update, if any.
     *
     * @return void
     */
    public static function sync_flag( $item, $old = null ) {
        if ( ! $item instanceof Base_Model || null === $item->get_prop( 'is_private' ) ) {
            return;
        }

        $table = $item::TABLE;
        $type  = 'pm_tasks' === $table ? 'task' : ( 'pm_boards' === $table ? (string) $item->get_prop( 'type' ) : '' );

        if ( ! in_array( $type, [ 'task', 'task_list', 'milestone', 'discussion_board' ], true ) ) {
            return;
        }

        $value = (int) $item->get_prop( 'is_private' ) ? 1 : 0;

        if ( $old instanceof Base_Model && $value === ( (int) $old->get_prop( 'is_private' ) ? 1 : 0 ) ) {
            return;
        }

        $store = new Meta_Store();
        $where = [
            'entity_id'   => $item->get_id(),
            'entity_type' => $type,
            'meta_key'    => 'privacy', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- pm_meta column, not a WP meta query.
        ];
        $meta  = $store->find_first( $where );

        if ( $meta ) {
            $store->update_item( $meta, [ 'meta_value' => $value ] ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- pm_meta column, not a WP meta query.
        } elseif ( $value ) {
            $store->create_item( $where + [ 'project_id' => (int) $item->get_prop( 'project_id' ), 'meta_value' => $value ] ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- pm_meta column, not a WP meta query.
        }
    }

    /**
     * Comma-separated list of ints for an IN ().
     *
     * @param int[] $ids Ids.
     *
     * @return string
     */
    private static function in( array $ids ) {
        return implode( ',', array_map( 'absint', $ids ) );
    }
}
