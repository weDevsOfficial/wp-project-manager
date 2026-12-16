<?php

namespace WeDevs\PM\Project\DataStore;

use WeDevs\PM\Project\Models\Project;
use WeDevs\PM\Core\Abstracts\Base_Model;
use WeDevs\PM\Core\Abstracts\Base_Store;
use WeDevs\PM\Role\DataStore\Role_Store;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Project persistence: pm_projects rows and the project side of pm_role_user.
 */
class Project_Store extends Base_Store {

    /**
     * @var string
     */
    protected $model = Project::class;

    /**
     * Insert a project, status and est_completion_date stored the way the
     * ORM's mutators stored them.
     *
     * @param array $data   Column values.
     * @param bool  $events See Base_Store::create_item().
     *
     * @return Project|null
     */
    public function create_item( array $data, $events = true ) {
        return parent::create_item( self::normalize( $data ), $events );
    }

    /**
     * @param Base_Model $item Stored project.
     * @param array      $data New column values (status by name or value).
     *
     * @return Project
     */
    public function update_item( Base_Model $item, array $data ) {
        return parent::update_item( $item, self::normalize( $data ) );
    }

    /**
     * Column values as the ORM's mutators stored them: a status name becomes
     * its value (a value stays), est_completion_date becomes 'Y-m-d H:i:s' in
     * the site's timezone (null when not a date).
     *
     * @param array $data Column values.
     *
     * @return array
     */
    public static function normalize( array $data ) {
        if ( array_key_exists( 'status', $data ) ) {
            $value          = is_scalar( $data['status'] ) ? strtolower( (string) $data['status'] ) : '';
            $data['status'] = array_key_exists( $value, Project::$status ) ? $value : array_search( $value, Project::$status ); // phpcs:ignore WordPress.PHP.StrictInArray.MissingTrueStrict -- loose, as the mutator matched.
        }

        if ( array_key_exists( 'est_completion_date', $data ) ) {
            $date                        = is_scalar( $data['est_completion_date'] ) ? wedevs_pm_make_carbon_date( $data['est_completion_date'] ) : null;
            $data['est_completion_date'] = $date ? $date->format( 'Y-m-d H:i:s' ) : null;
        }

        return $data;
    }

    /**
     * Ids of the active roles (the roles a project member counts with).
     *
     * @return int[]
     */
    public static function active_role_ids() {
        return ( new Role_Store() )->active_ids();
    }

    /**
     * Condition: the user holds an active role in the project of $column, as
     * whereHas('assignees') read it.
     *
     * @param int    $user_id User id.
     * @param string $column  Project id column from code; the projects table's id by default.
     *
     * @return string Prepared "EXISTS ( ... )".
     */
    public static function member_sql( $user_id, $column = '' ) {
        global $wpdb;

        $column    = '' === $column ? esc_sql( Project::table() ) . '.id' : $column;
        $role_user = esc_sql( wedevs_pm_tb_prefix() . 'pm_role_user' );
        $roles     = self::active_role_ids();
        $roles     = $roles ? implode( ',', array_map( 'absint', $roles ) ) : '0';

        return $wpdb->prepare( "EXISTS ( SELECT 1 FROM {$role_user} ru WHERE {$column} = ru.project_id AND ru.role_id IN ({$roles}) AND ru.user_id = %d )", $user_id ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table escaped, ints, column from code.
    }

    /**
     * user_ids() of many projects in one query (any active role).
     *
     * @param int[] $project_ids Project ids.
     *
     * @return array Project id => user ids; projects without members are left out.
     */
    public function user_ids_of( array $project_ids ) {
        global $wpdb;

        $project_ids = array_values( array_unique( array_filter( array_map( 'absint', $project_ids ) ) ) );

        if ( ! $project_ids ) {
            return [];
        }

        $users     = esc_sql( $wpdb->users );
        $role_user = esc_sql( wedevs_pm_tb_prefix() . 'pm_role_user' );
        $roles     = self::active_role_ids();
        $roles     = $roles ? implode( ',', array_map( 'absint', $roles ) ) : '0';
        $ids       = [];
        // By role row, the order the one-project query reads them in (project_id index).
        $rows      = $wpdb->get_results( "SELECT {$role_user}.project_id, {$users}.ID FROM {$users} INNER JOIN {$role_user} ON {$users}.ID = {$role_user}.user_id WHERE {$role_user}.project_id IN (" . implode( ',', $project_ids ) . ") AND role_id IN ({$roles}) ORDER BY {$role_user}.id" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- tables escaped, ints.

        foreach ( (array) $rows as $row ) {
            $ids[ (int) $row->project_id ][] = (int) $row->ID;
        }

        return $ids;
    }

    /**
     * Members of a project holding an active role (one per role row, as the
     * assignees relation listed them), optionally only those of one role.
     *
     * @param int      $project_id Project id.
     * @param int|null $role_id    Role id, or null for any active role.
     *
     * @return int[] User ids.
     */
    public function user_ids( $project_id, $role_id = null ) {
        global $wpdb;

        $users     = esc_sql( $wpdb->users );
        $role_user = esc_sql( wedevs_pm_tb_prefix() . 'pm_role_user' );
        $roles     = self::active_role_ids();
        $roles     = $roles ? implode( ',', array_map( 'absint', $roles ) ) : '0';
        $sql       = $wpdb->prepare( "SELECT {$users}.ID FROM {$users} INNER JOIN {$role_user} ON {$users}.ID = {$role_user}.user_id WHERE {$role_user}.project_id = %d AND role_id IN ({$roles})", $project_id ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- tables escaped, ints.

        if ( null !== $role_id ) {
            $sql .= $wpdb->prepare( ' AND role_id = %d', $role_id );
        }

        return array_map( 'intval', (array) $wpdb->get_col( $sql ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared above.
    }

    /**
     * The projects list of the projects screen: a page of projects, the
     * user's favourites first, with the total.
     *
     * @param array $args {
     *     @type int        $user_id          Current user.
     *     @type bool       $all              All projects (admins), else the user's.
     *     @type int[]|null $ids              Only these projects (a category's), or null.
     *     @type bool       $favourite        Only the user's favourites.
     *     @type int|null   $status           Only this status value.
     *     @type bool       $exclude_archived Leave archived projects out.
     *     @type string     $title            Title contains this, or ''.
     *     @type string     $orderby          Column from code.
     *     @type string     $order            ASC or DESC.
     *     @type int        $per_page         Page size, -1 for all.
     *     @type int        $page             1-based page.
     * }
     *
     * @return array { items: Project[], total: int }
     */
    public function listing( array $args ) {
        global $wpdb;

        $projects = esc_sql( Project::table() );
        $meta     = esc_sql( wedevs_pm_tb_prefix() . 'pm_meta' );
        $where    = self::listing_sql( $args['user_id'], $args['all'], $args['ids'] );

        if ( $args['favourite'] ) {
            $where .= ' AND ' . self::favourite_sql( $args['user_id'] );
        }

        if ( null !== $args['status'] ) {
            $where .= $wpdb->prepare( " AND {$projects}.status = %d", $args['status'] ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table escaped.
        }

        if ( $args['exclude_archived'] ) {
            $where .= $wpdb->prepare( " AND {$projects}.status <> %d", Project::ARCHIVED ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table escaped.
        }

        if ( '' !== $args['title'] ) {
            $where .= $wpdb->prepare( " AND {$projects}.title LIKE %s", '%' . $wpdb->esc_like( $args['title'] ) . '%' ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table escaped.
        }

        // The user's favourite_project row, to put favourites first.
        $join    = $wpdb->prepare( " LEFT JOIN {$meta} ON {$projects}.id = {$meta}.project_id AND {$meta}.meta_key = 'favourite_project' AND {$meta}.entity_id = %d", $args['user_id'] ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- tables escaped.
        $total   = (int) $wpdb->get_var( "SELECT COUNT( DISTINCT {$projects}.id ) FROM {$projects}{$join} WHERE {$where}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- tables escaped, conditions prepared.
        $orderby = in_array( $args['orderby'], [ 'id', 'title', 'status', 'created_at', 'updated_at' ], true ) ? $args['orderby'] : 'created_at';
        $order   = 'ASC' === $args['order'] ? 'ASC' : 'DESC';

        if ( ! $total ) {
            return [ 'items' => [], 'total' => 0 ];
        }

        $per_page = -1 === (int) $args['per_page'] ? $total : (int) $args['per_page'];
        $limit    = $per_page > 0 ? $wpdb->prepare( ' LIMIT %d OFFSET %d', $per_page, ( max( 1, (int) $args['page'] ) - 1 ) * $per_page ) : '';

        $rows = $wpdb->get_results( "SELECT {$projects}.* FROM {$projects}{$join} WHERE {$where} GROUP BY {$projects}.id ORDER BY ({$meta}.meta_value IS NULL) ASC, {$projects}.`{$orderby}` {$order}{$limit}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- tables escaped, conditions and limit prepared, order allow-listed.

        return [
            'items' => array_map( function ( $row ) {
                return new Project( $row );
            }, (array) $rows ),
            'total' => $total,
        ];
    }

    /**
     * Counts of the projects list by status, and of the user's favourites.
     *
     * @param int        $user_id          Current user.
     * @param bool       $all              All projects (admins), else the user's.
     * @param int[]|null $ids              Only these projects, or null.
     * @param bool       $exclude_archived Leave archived projects out of the favourites.
     *
     * @return array { total, 0, 1, 2, 3 (by status value), favourite }
     */
    public function listing_counts( $user_id, $all, $ids, $exclude_archived ) {
        global $wpdb;

        $projects = esc_sql( Project::table() );
        $where    = self::listing_sql( $user_id, $all, $ids );
        $counts   = [ 'total' => 0, 0 => 0, 1 => 0, 2 => 0, 3 => 0 ];

        foreach ( (array) $wpdb->get_results( "SELECT status, COUNT(*) AS total FROM {$projects} WHERE {$where} GROUP BY status" ) as $row ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- table escaped, conditions prepared.
            $counts['total'] += (int) $row->total;

            if ( isset( $counts[ (int) $row->status ] ) ) {
                $counts[ (int) $row->status ] = (int) $row->total;
            }
        }

        $favourite = $where . ' AND ' . self::favourite_sql( $user_id ) . ( $exclude_archived ? $wpdb->prepare( ' AND status <> %d', Project::ARCHIVED ) : '' );

        $counts['favourite'] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$projects} WHERE {$favourite}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- table escaped, conditions prepared.

        return $counts;
    }

    /**
     * Base condition of the projects list on pm_projects by its full name.
     *
     * @param int        $user_id User id.
     * @param bool       $all     All projects, else the user's.
     * @param int[]|null $ids     Only these projects, or null.
     *
     * @return string
     */
    private static function listing_sql( $user_id, $all, $ids ) {
        $projects = esc_sql( Project::table() );
        $where    = '1 = 1';

        if ( null !== $ids ) {
            $ids    = array_values( array_filter( array_map( 'absint', $ids ) ) );
            $where .= $ids ? " AND {$projects}.id IN (" . implode( ',', $ids ) . ')' : ' AND 0 = 1';
        }

        if ( ! $all ) {
            $where .= ' AND ' . self::member_sql( $user_id, "{$projects}.id" );
        }

        return $where;
    }

    /**
     * Condition: the project is one of the user's favourites.
     *
     * @param int $user_id User id.
     *
     * @return string
     */
    private static function favourite_sql( $user_id ) {
        global $wpdb;

        $projects = esc_sql( Project::table() );
        $meta     = esc_sql( wedevs_pm_tb_prefix() . 'pm_meta' );

        return $wpdb->prepare( "EXISTS ( SELECT 1 FROM {$meta} fm WHERE {$projects}.id = fm.project_id AND fm.meta_key = 'favourite_project' AND fm.entity_id = %d AND fm.meta_value IS NOT NULL )", $user_id ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- tables escaped.
    }

    /**
     * A user's projects, one per pm_role_user row (any role), as the user's
     * projects relation listed them.
     *
     * @param int    $user_id User id.
     * @param string $extra   Prepared condition from code on the projects table
     *                        by its full name (" AND ..."), or ''.
     *
     * @return Project[]
     */
    public function for_user( $user_id, $extra = '' ) {
        global $wpdb;

        $projects  = esc_sql( Project::table() );
        $role_user = esc_sql( wedevs_pm_tb_prefix() . 'pm_role_user' );
        $rows      = $wpdb->get_results( $wpdb->prepare( "SELECT {$projects}.* FROM {$projects} INNER JOIN {$role_user} ON {$projects}.id = {$role_user}.project_id WHERE {$role_user}.user_id = %d", $user_id ) . $extra ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- tables escaped, extra prepared from code.

        return array_map( function ( $row ) {
            return new Project( $row );
        }, (array) $rows );
    }

    /**
     * How many pm_role_user rows of a user point at an existing project.
     *
     * @param int $user_id User id.
     *
     * @return int
     */
    public function count_for_user( $user_id ) {
        global $wpdb;

        $projects  = esc_sql( Project::table() );
        $role_user = esc_sql( wedevs_pm_tb_prefix() . 'pm_role_user' );

        return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$projects} INNER JOIN {$role_user} ON {$projects}.id = {$role_user}.project_id WHERE {$role_user}.user_id = %d", $user_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- tables escaped.
    }

    /**
     * Members of a project holding the role with this slug (manager,
     * co_worker, client), as the managers and co_workers relations read them.
     *
     * @param int    $project_id Project id.
     * @param string $slug       Role slug.
     *
     * @return int[] User ids.
     */
    public function role_user_ids( $project_id, $slug ) {
        $role = ( new Role_Store() )->find_by_slug( $slug );

        return $this->user_ids( $project_id, $role ? $role->get_id() : 0 );
    }

    /**
     * Email addresses of a project's managers, as the managers relation listed them.
     *
     * @param int $project_id Project id.
     *
     * @return string[]
     */
    public function manager_emails( $project_id ) {
        return array_map( function ( $user_id ) {
            $user = get_userdata( $user_id );

            return $user ? $user->user_email : '';
        }, $this->role_user_ids( $project_id, 'manager' ) );
    }

    /**
     * Incomplete projects, the user's favourites (by their order) first, then
     * the newest: the search box's suggestions.
     *
     * @param int  $user_id Current user.
     * @param bool $all     All projects (PM managers), else the user's.
     * @param int  $limit   Most results.
     *
     * @return Project[]
     */
    public function open_favourites_first( $user_id, $all, $limit ) {
        global $wpdb;

        $projects = esc_sql( Project::table() );
        $meta     = esc_sql( wedevs_pm_tb_prefix() . 'pm_meta' );
        $where    = $wpdb->prepare( "{$projects}.status = %d", Project::INCOMPLETE ) . ( $all ? '' : ' AND ' . self::member_sql( $user_id, "{$projects}.id" ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table escaped.
        $join     = $wpdb->prepare( " LEFT JOIN {$meta} ON {$projects}.id = {$meta}.project_id AND {$meta}.meta_key = 'favourite_project' AND {$meta}.entity_id = %d", $user_id ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- tables escaped.
        $rows     = $wpdb->get_results( "SELECT {$projects}.* FROM {$projects}{$join} WHERE {$where} GROUP BY {$projects}.id ORDER BY {$meta}.meta_value DESC, {$projects}.created_at DESC" . $wpdb->prepare( ' LIMIT %d', $limit ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- tables escaped, conditions prepared.

        return array_map( function ( $row ) {
            return new Project( $row );
        }, (array) $rows );
    }

    /**
     * Projects with extra columns, such as correlated counts.
     *
     * @param int[]|null $ids     Only these projects, or null for all.
     * @param string[]   $columns Column SQL from code ("( SELECT ... ) AS name"),
     *                            on the projects table by its full name.
     * @param string     $extra   Prepared condition from code (" AND ..."), or ''.
     *
     * @return Project[]
     */
    public function with_columns( $ids, array $columns, $extra = '' ) {
        global $wpdb;

        $projects = esc_sql( Project::table() );
        $where    = '';

        if ( null !== $ids ) {
            $ids   = array_map( 'absint', $ids );
            $where = $ids ? " AND {$projects}.id IN (" . implode( ',', $ids ) . ')' : ' AND 0 = 1';
        }

        $select = $columns ? ', ' . implode( ', ', $columns ) : '';
        $rows   = $wpdb->get_results( "SELECT {$projects}.*{$select} FROM {$projects} WHERE 1 = 1{$where}{$extra}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- table escaped, ints, columns and conditions from code.

        return array_map( function ( $row ) {
            return new Project( $row );
        }, (array) $rows );
    }

    /**
     * Ids of every project.
     *
     * @return int[]
     */
    public function ids() {
        global $wpdb;

        $table = esc_sql( Project::table() );

        return array_map( 'intval', (array) $wpdb->get_col( "SELECT id FROM {$table}" ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table escaped.
    }

    /**
     * Titles of these projects by id.
     *
     * @param int[] $ids Project ids.
     *
     * @return array Id => title.
     */
    public function titles( array $ids ) {
        $titles = [];

        foreach ( $this->query( [ 'where' => [ 'id' => array_values( array_map( 'absint', $ids ) ) ] ] ) as $project ) {
            $titles[ $project->get_id() ] = $project->title;
        }

        return $titles;
    }
}
