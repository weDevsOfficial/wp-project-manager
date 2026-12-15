<?php

namespace WeDevs\PM\Common;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * One place for "who may see private items".
 *
 * Tasks, lists, milestones, discussions and files can be private. A project
 * member who lacks the matching view_private_* capability in that project
 * (clients by default) must not receive them from any query. Every list query
 * builds its privacy condition from here instead of repeating the rule.
 *
 * An item counts as private when its is_private column is set, or when the
 * older pm_meta `privacy` flag is set (lists and files only had the meta).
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
     * Per-request cache of hidden_projects().
     *
     * @var array
     */
    private static $hidden = [];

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
        global $wpdb;

        $user_id = $user_id ? (int) $user_id : get_current_user_id();
        $key     = $type . ':' . $user_id;

        if ( isset( self::$hidden[ $key ] ) ) {
            return self::$hidden[ $key ];
        }

        if ( ! isset( self::TYPES[ $type ] ) || wedevs_pm_has_manage_capability( $user_id ) ) {
            return self::$hidden[ $key ] = [];
        }

        $tb_role_user = esc_sql( wedevs_pm_tb_prefix() . 'pm_role_user' );
        $project_ids  = array_map( 'absint', (array) $wpdb->get_col( $wpdb->prepare(
            "SELECT DISTINCT project_id FROM {$tb_role_user} WHERE user_id = %d",
            $user_id
        ) ) );

        $cap = self::TYPES[ $type ][0];

        return self::$hidden[ $key ] = array_values( array_filter( $project_ids, function ( $project_id ) use ( $cap, $user_id ) {
            return ! wedevs_pm_user_can( $cap, $project_id, $user_id );
        } ) );
    }

    /**
     * SQL subquery returning the ids of private items of $type.
     *
     * @param string $type A key of TYPES.
     *
     * @return string
     */
    public static function private_ids_sql( $type ) {
        global $wpdb;

        $tb_meta = esc_sql( wedevs_pm_tb_prefix() . 'pm_meta' );
        $meta    = $wpdb->prepare(
            "SELECT entity_id FROM {$tb_meta} WHERE entity_type = %s AND meta_key = 'privacy' AND meta_value = '1'",
            $type
        );
        $table   = self::TYPES[ $type ][1];

        if ( ! $table ) {
            return $meta;
        }

        $table = esc_sql( wedevs_pm_tb_prefix() . $table );

        return "SELECT id FROM {$table} WHERE is_private = 1 UNION {$meta}";
    }

    /**
     * Condition that drops private items of $type the user may not see.
     *
     * Returns '' when nothing is hidden, otherwise " AND ( ... )".
     *
     * @param string $type        A key of TYPES.
     * @param string $id_col      Column holding the item id, e.g. "wp_pm_boards.id".
     * @param string $project_col Column holding the item's project id.
     * @param string $owner_sql   Prepared condition under which the user keeps the
     *                            item anyway (creator, assignee), or ''.
     * @param int    $user_id     Defaults to the current user.
     *
     * @return string
     */
    public static function where_visible( $type, $id_col, $project_col, $owner_sql = '', $user_id = 0 ) {
        global $wpdb;

        $user_id = $user_id ? (int) $user_id : get_current_user_id();
        $hidden  = self::hidden_projects( $type, $user_id );

        if ( ! $hidden ) {
            return '';
        }

        $format = implode( ',', array_fill( 0, count( $hidden ), '%d' ) );
        $sql    = $wpdb->prepare( "{$project_col} NOT IN ($format)", $hidden );
        $sql   .= ' OR ' . $id_col . ' NOT IN ( ' . self::private_ids_sql( $type ) . ' )';

        if ( $owner_sql ) {
            $sql .= " OR ( {$owner_sql} )";
        }

        return " AND ( {$sql} )";
    }

    /**
     * SQL subquery returning the ids of comments made on private items of $type.
     *
     * @param string $type A key of TYPES.
     *
     * @return string
     */
    public static function comments_on_private_sql( $type ) {
        global $wpdb;

        $tb_comments = esc_sql( wedevs_pm_tb_prefix() . 'pm_comments' );

        return $wpdb->prepare( "SELECT id FROM {$tb_comments} WHERE commentable_type = %s", $type )
            . ' AND commentable_id IN ( ' . self::private_ids_sql( $type ) . ' )';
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
        global $wpdb;

        $sql = '';

        foreach ( array_keys( self::TYPES ) as $type ) {
            $hidden = self::hidden_projects( $type, $user_id );

            if ( ! $hidden ) {
                continue;
            }

            $format = implode( ',', array_fill( 0, count( $hidden ), '%d' ) );
            $sql   .= $wpdb->prepare(
                " AND NOT ( {$comments_table}.commentable_type = %s AND {$comments_table}.project_id IN ($format)",
                array_merge( [ $type ], $hidden )
            ) . " AND {$comments_table}.commentable_id IN ( " . self::private_ids_sql( $type ) . ' ) )';
        }

        return $sql;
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

        $sql = '';

        foreach ( array_keys( self::TYPES ) as $type ) {
            $hidden = self::hidden_projects( $type, $user_id );

            if ( ! $hidden ) {
                continue;
            }

            $format  = implode( ',', array_fill( 0, count( $hidden ), '%d' ) );
            $project = $wpdb->prepare( "{$activity_table}.project_id IN ($format)", $hidden );

            $sql .= $wpdb->prepare( " AND NOT ( {$activity_table}.resource_type = %s", $type )
                . " AND {$project} AND {$activity_table}.resource_id IN ( " . self::private_ids_sql( $type ) . ' ) )';
            $sql .= " AND NOT ( {$activity_table}.resource_type = 'comment'"
                . " AND {$project} AND {$activity_table}.resource_id IN ( " . self::comments_on_private_sql( $type ) . ' ) )';
        }

        return $sql;
    }
}
