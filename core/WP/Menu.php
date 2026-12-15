<?php

namespace WeDevs\PM\Core\WP;

use WeDevs\PM\Core\WP\Output as Output;
use WeDevs\PM\Core\WP\Enqueue_Scripts as Enqueue_Scripts;
use WeDevs\PM\User\Models\User_Role;

class Menu {

	private static $capability = 'read';

    public static function admin_menu() {
        global $submenu, $wedevs_pm_pro, $wedevs_license_progress;

        $slug = wedevs_pm_admin_slug();

        $home = add_menu_page( __( 'Project Manager', 'wedevs-project-manager' ), __( 'Project Manager', 'wedevs-project-manager' ), self::$capability, $slug, array( new Output, 'home_page' ), self::pm_svg(), 3 );

        // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Intentionally adding custom submenu items to WordPress admin menu
        // 1. Dashboard (landing page)
        $submenu[$slug][] = [ __( 'Dashboard', 'wedevs-project-manager' ), self::$capability, "admin.php?page={$slug}#/dashboard" ];

        // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Intentionally adding custom submenu items to WordPress admin menu
        // 2. Projects
        $submenu[$slug][] = [ __( 'Projects', 'wedevs-project-manager' ), self::$capability, "admin.php?page={$slug}#/projects" ];

        // 2. My Tasks
        $active_task = self::my_task_count();
        // translators: %s: pending task count number
        $mytask_text = sprintf( __( 'My Tasks %s', 'wedevs-project-manager' ), '<span class="awaiting-mod count-1"><span class="pending-count">' . $active_task . '</span></span>' );
        // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Intentionally adding custom submenu items to WordPress admin menu
        $submenu[$slug][] = [ $mytask_text, self::$capability, "admin.php?page={$slug}#/my-tasks" ];

        // 3. Views + Modules: Calendar, Progress, Reports, Modules, Sprints, Woo Project
        //    — added by pro plugin via wedevs_pm_menu_before_load_scripts
        do_action( 'wedevs_pm_menu_before_load_scripts', $home );

        add_action( 'admin_print_styles-' . $home, array( 'WeDevs\\PM\\Core\\WP\\Menu', 'scripts' ) );

        do_action( 'wedevs_cpm_admin_menu', self::$capability, $home );

        // 3b. G Workspace — placed directly under Sprints (or in the views group
        //     when Sprints isn't present). Shown when any Google feature is on.
        if ( class_exists( '\WeDevs\PM\Google_Workspace\Google_Service' ) ) {
            $gw = '\WeDevs\PM\Google_Workspace\Google_Service';
            $gw_on = $gw::drive_enabled() || $gw::calendar_master_enabled() || $gw::meet_master_enabled();
            if ( $gw_on ) {
                $gw_item = [ __( 'G Workspace', 'wedevs-project-manager' ), self::$capability, "admin.php?page={$slug}#/google-workspace" ];
                $list    = isset( $submenu[ $slug ] ) ? $submenu[ $slug ] : [];

                // Find the integer POSITION of the Sprints entry (its array key may
                // be a string, so never do arithmetic on the key itself).
                $pos = -1; $i = 0;
                foreach ( $list as $it ) {
                    if ( isset( $it[2] ) && strpos( $it[2], '#/sprints' ) !== false ) { $pos = $i; break; }
                    $i++;
                }

                // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Intentionally adding custom submenu items to WordPress admin menu
                if ( $pos >= 0 ) {
                    $submenu[ $slug ] = array_merge(
                        array_slice( $list, 0, $pos + 1 ),
                        [ $gw_item ],
                        array_slice( $list, $pos + 1 )
                    );
                } else {
                    $submenu[ $slug ][] = $gw_item;
                }
            }
        }

        // 4. Upgrade to Pro (free only)
        if ( ! $wedevs_pm_pro ) {
            // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Intentionally adding custom submenu items to WordPress admin menu
            $submenu[$slug][] = [ __( 'Premium', 'wedevs-project-manager' ), self::$capability, "admin.php?page={$slug}#/premium" ];
        }

        // 5. Administration: Categories, Settings, Tools
        if ( wedevs_pm_user_can_access( wedevs_pm_manager_cap_slug() ) ) {
            // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Intentionally adding custom submenu items to WordPress admin menu
            $submenu[$slug][] = [ __( 'Categories', 'wedevs-project-manager' ), self::$capability, "admin.php?page={$slug}#/categories" ];
        }

        if ( wedevs_pm_has_admin_capability() ) {
            // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Intentionally adding custom submenu items to WordPress admin menu
            $submenu[$slug][] = [ __( 'Settings', 'wedevs-project-manager' ), self::$capability, "admin.php?page={$slug}#/settings" ];
        }

        if ( wedevs_pm_user_can_access( wedevs_pm_manager_cap_slug() ) ) {
            // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Intentionally adding custom submenu items to WordPress admin menu
            $submenu[$slug]['importtools'] = [ __( 'Tools', 'wedevs-project-manager' ), self::$capability, "admin.php?page={$slug}#/importtools" ];
        }

        // 6. License — added by pm-pro via wedevs_pm_menu_after_load_scripts
        do_action( 'wedevs_pm_menu_after_load_scripts', $home );
    }

	public static function pm_svg() {
		return 'data:image/svg+xml;base64,PD94bWwgdmVyc2lvbj0iMS4wIiBlbmNvZGluZz0iVVRGLTgiPz4KPHN2ZyB3aWR0aD0iMThweCIgaGVpZ2h0PSIxOXB4IiB2aWV3Qm94PSIwIDAgMTggMTkiIHZlcnNpb249IjEuMSIgeG1sbnM9Imh0dHA6Ly93d3cudzMub3JnLzIwMDAvc3ZnIiB4bWxuczp4bGluaz0iaHR0cDovL3d3dy53My5vcmcvMTk5OS94bGluayI+CiAgICA8IS0tIEdlbmVyYXRvcjogU2tldGNoIDUyLjMgKDY3Mjk3KSAtIGh0dHA6Ly93d3cuYm9oZW1pYW5jb2RpbmcuY29tL3NrZXRjaCAtLT4KICAgIDx0aXRsZT5JY29uIHdoaXRlPC90aXRsZT4KICAgIDxkZXNjPkNyZWF0ZWQgd2l0aCBTa2V0Y2guPC9kZXNjPgogICAgPGcgaWQ9IlBhZ2UtMSIgc3Ryb2tlPSJub25lIiBzdHJva2Utd2lkdGg9IjEiIGZpbGw9Im5vbmUiIGZpbGwtcnVsZT0iZXZlbm9kZCI+CiAgICAgICAgPGcgaWQ9IjQtUHJvamVjdC1MaXN0LVBhZ2UtRGVzaWduLVByb2plY3QtRmlsdGVyaW5nIiB0cmFuc2Zvcm09InRyYW5zbGF0ZSgtOTYuMDAwMDAwLCAtMTI3LjAwMDAwMCkiIGZpbGw9IiNGRkZGRkYiIGZpbGwtcnVsZT0ibm9uemVybyI+CiAgICAgICAgICAgIDxnIGlkPSJJY29uLXdoaXRlIiB0cmFuc2Zvcm09InRyYW5zbGF0ZSg5Ni4wMDAwMDAsIDEyNy4wMDAwMDApIj4KICAgICAgICAgICAgICAgIDxnIGlkPSJJY29uIj4KICAgICAgICAgICAgICAgICAgICA8cGF0aCBkPSJNNS4wNywxNC4wNDk3Mjk3IEM1LjM2MTc1Mjg2LDE0LjI5Nzg1NTggNS41NDE4MjA0NCwxNC42NTc4ODA1IDUuNTY4MjcxNjMsMTUuMDQ1OTY3NSBDNS41OTQ3MjI4MiwxNS40MzQwNTQ1IDUuNDY1MjQ5MDUsMTUuODE2MzMyOCA1LjIxLDE2LjEwMzc4MzggQzQuNzA4MTE2MywxNi42NzA2NyAzLjg1OTIxNDY1LDE2LjcyNzQzMDcgMy4yOSwxNi4yMzIxNjIyIEMwLjg0MDQ0MjU4NSwxNC4wOTIxODQyIC0wLjMxNzc0MDA0MywxMC43NzY4MDk0IDAuMjQ4NDc0OTc4LDcuNTI1NTk0MzkgQzAuODE0NjksNC4yNzQzNzkzOSAzLjAyMDA0NTQxLDEuNTc2ODcyNjcgNi4wNCwwLjQ0MTYyMTYyMiBMNy43MzUsMi44ODA4MTA4MSBMOC42MTUsNC4yMDU2NzU2OCBMNi44MTUsNi42NSBMNS4xNDUsNC4xOTAyNzAyNyBDMy43MTI5MzE1MSw1LjQwMTM1MjU1IDIuODc3MDk0NzEsNy4yMDE5NzE3NyAyLjg2MjYxNzM0LDkuMTA3MTQxNzMgQzIuODQ4MTM5OTcsMTEuMDEyMzExNyAzLjY1NjUxMDgzLDEyLjgyNjEwOTcgNS4wNywxNC4wNiBMNS4wNywxNC4wNDk3Mjk3IFoiIGlkPSJTaGFwZSI+PC9wYXRoPgogICAgICAgICAgICAgICAgICAgIDxwYXRoIGQ9Ik0xNC43NiwxNi40NjMyNDMyIEMxNC4zODMwODQ4LDE2Ljc5MDcyMDcgMTMuODY0NjkxMiwxNi44ODY4MDU4IDEzLjQwMDA5MzEsMTYuNzE1MzA0MiBDMTIuOTM1NDk1LDE2LjU0MzgwMjcgMTIuNTk1Mjc1OSwxNi4xMzA3Njk2IDEyLjUwNzU5MzEsMTUuNjMxNzkwNiBDMTIuNDE5OTEwMiwxNS4xMzI4MTE3IDEyLjU5ODA4NDcsMTQuNjIzNjkzNiAxMi45NzUsMTQuMjk2MjE2MiBDMTQuMzc0Mzc5MSwxMy4wNjY4OTQ1IDE1LjE3NjI4OTIsMTEuMjY3NTM0MSAxNS4xNjc2MjEzLDkuMzc2MzE4MzkgQzE1LjE1ODk1MzQsNy40ODUxMDI2OSAxNC4zNDA1ODU0LDUuNjkzNTc1MjYgMTIuOTMsNC40Nzc4Mzc4NCBMMTAuNjgsNy43MDI3MDI3IEwxMC4zMiw4LjIxNjIxNjIyIEwxMC4zMiwxNy4yMDc4Mzc4IEMxMC4zMjI3OTEyLDE4LjAxMjEzNjEgOS42OTMwOTQyLDE4LjY2ODAyNTIgOC45MSwxOC42NzY0ODY1IEw4Ljg4LDE4LjY3NjQ4NjUgQzguMDk2OTA1OCwxOC42NjgwMjUyIDcuNDY3MjA4ODEsMTguMDEyMTM2MSA3LjQ3LDE3LjIwNzgzNzggTDcuNDcsOS42OSBMNy40Nyw4LjEwODM3ODM4IEw3LjQ3LDcuMzIyNzAyNyBMMTIuMDY1LDAuNzEzNzgzNzg0IEMxNS4wNjkwMjc4LDEuODU4MzcyIDE3LjI1NzUyODksNC41NTIxNDY5MyAxNy44MTU5Mzc1LDcuNzkyNDc4MzQgQzE4LjM3NDM0NiwxMS4wMzI4MDk4IDE3LjIxOTAyOTUsMTQuMzM0Mzk2MiAxNC43OCwxNi40NjgzNzg0IEwxNC43NiwxNi40NjMyNDMyIFoiIGlkPSJTaGFwZSI+PC9wYXRoPgogICAgICAgICAgICAgICAgPC9nPgogICAgICAgICAgICA8L2c+CiAgICAgICAgPC9nPgogICAgICAgIDxnIGlkPSJQYWdlIj48L2c+CiAgICA8L2c+Cjwvc3ZnPgoK';
	}

	public static function scripts() {
		Enqueue_Scripts::scripts();
		Enqueue_Scripts::styles();
	}

	public static function my_task_count () {
		$today = gmdate( 'Y-m-d', strtotime( current_time( 'mysql' ) ) );
		$user_id = get_current_user_id();

		$project_ids = User_Role::where( 'user_id', $user_id)->get(['project_id'])->toArray();
        $project_ids = wp_list_pluck( $project_ids, 'project_id' );

        $project_ids = array_values( array_filter( array_map( 'absint', $project_ids ) ) );

        if ( ! $project_ids ) {
            return 0;
        }

        global $wpdb;

        $tasks      = esc_sql( wedevs_pm_tb_prefix() . 'pm_tasks' );
        $assignees  = esc_sql( wedevs_pm_tb_prefix() . 'pm_assignees' );
        $boards     = esc_sql( wedevs_pm_tb_prefix() . 'pm_boards' );
        $boardables = esc_sql( wedevs_pm_tb_prefix() . 'pm_boardables' );
        $meta       = esc_sql( wedevs_pm_tb_prefix() . 'pm_meta' );
        // One row per assignment, as the user's tasks relation counted them.
        $sql        = $wpdb->prepare( "SELECT COUNT(*) FROM {$tasks} t INNER JOIN {$assignees} a ON t.id = a.task_id WHERE a.assigned_to = %d AND t.parent_id = 0 AND t.status = 0", $user_id ) . ' AND t.project_id IN (' . implode( ',', $project_ids ) . ')'; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- tables escaped.

        if ( wedevs_pm_has_manage_capability() ){
            $sql .= " AND EXISTS ( SELECT 1 FROM {$boards} b INNER JOIN {$boardables} l ON b.id = l.board_id WHERE t.id = l.boardable_id AND l.boardable_type = 'task' )";
        }else{
            // Not private, and not in a private list.
            $sql .= " AND NOT EXISTS ( SELECT 1 FROM {$meta} m WHERE t.id = m.entity_id AND m.entity_type = 'task' AND m.meta_key = 'privacy' AND m.meta_value != '0' )"
                . " AND NOT EXISTS ( SELECT 1 FROM {$boards} b INNER JOIN {$boardables} l ON b.id = l.board_id WHERE t.id = l.boardable_id AND l.board_type = 'task_list' AND l.boardable_type = 'task' AND b.type = 'task_list'"
                . " AND EXISTS ( SELECT 1 FROM {$meta} m WHERE b.id = m.entity_id AND m.entity_type = 'task_list' AND m.meta_key = 'privacy' AND m.meta_value != '0' ) )";
        }

        return (int) $wpdb->get_var( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- prepared above, ints and escaped tables.
	}
}
