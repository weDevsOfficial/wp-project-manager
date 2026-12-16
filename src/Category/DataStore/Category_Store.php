<?php

namespace WeDevs\PM\Category\DataStore;

use WeDevs\PM\Category\Models\Category;
use WeDevs\PM\Core\Abstracts\Base_Store;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Category persistence (pm_categories, pm_category_project).
 */
class Category_Store extends Base_Store {

    /**
     * @var string
     */
    protected $model = Category::class;

    /**
     * Delete a category and its project links.
     *
     * @param int $id Category id.
     *
     * @return bool
     */
    public function delete( $id ) {
        $this->unlink( 'category_id', [ absint( $id ) ] );

        return parent::delete( $id );
    }

    /**
     * Delete several categories and their project links. A bulk delete has
     * never fired per-category hooks; that stays so.
     *
     * @param int[] $ids Category ids.
     *
     * @return void
     */
    public function delete_many( array $ids ) {
        global $wpdb;

        $ids = array_values( array_filter( array_map( 'absint', $ids ) ) );

        if ( ! $ids ) {
            return;
        }

        $table  = esc_sql( Category::table() );
        $format = implode( ',', array_fill( 0, count( $ids ), '%d' ) );

        $this->unlink( 'category_id', $ids );
        $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE id IN ($format)", $ids ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table escaped, ids prepared.
    }

    /**
     * for_project() of many projects in one query.
     *
     * @param int[] $project_ids Project ids.
     *
     * @return array Project id => Category[]; projects without categories are left out.
     */
    public function for_projects( array $project_ids ) {
        global $wpdb;

        $project_ids = array_values( array_unique( array_filter( array_map( 'absint', $project_ids ) ) ) );
        $categories  = [];

        if ( ! $project_ids ) {
            return [];
        }

        $table = esc_sql( Category::table() );
        $pivot = esc_sql( wedevs_pm_tb_prefix() . 'pm_category_project' );
        $rows  = $wpdb->get_results( "SELECT c.*, cp.project_id AS pm_project_id FROM {$table} c INNER JOIN {$pivot} cp ON cp.category_id = c.id WHERE cp.project_id IN (" . implode( ',', $project_ids ) . ')' ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- tables escaped, absint ids.

        foreach ( (array) $rows as $row ) {
            $project_id = (int) $row->pm_project_id;

            unset( $row->pm_project_id );
            $categories[ $project_id ][] = new Category( $row );
        }

        return $categories;
    }

    /**
     * A project's categories.
     *
     * @param int $project_id Project id.
     *
     * @return Category[]
     */
    public function for_project( $project_id ) {
        global $wpdb;

        $table = esc_sql( Category::table() );
        $pivot = esc_sql( wedevs_pm_tb_prefix() . 'pm_category_project' );
        $rows  = $wpdb->get_results( $wpdb->prepare( "SELECT c.* FROM {$table} c INNER JOIN {$pivot} cp ON cp.category_id = c.id WHERE cp.project_id = %d", $project_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- tables escaped.

        return array_map( function ( $row ) {
            return new Category( $row );
        }, (array) $rows );
    }

    /**
     * Ids of the projects in a category.
     *
     * @param int $category_id Category id.
     *
     * @return int[]
     */
    public function project_ids( $category_id ) {
        global $wpdb;

        $pivot = esc_sql( wedevs_pm_tb_prefix() . 'pm_category_project' );

        return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT project_id FROM {$pivot} WHERE category_id = %d", $category_id ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table escaped.
    }

    /**
     * Link categories to a project.
     *
     * @param int   $project_id   Project id.
     * @param int[] $category_ids Category ids.
     *
     * @return void
     */
    public function attach( $project_id, array $category_ids ) {
        global $wpdb;

        $pivot = wedevs_pm_tb_prefix() . 'pm_category_project';

        foreach ( array_unique( array_filter( array_map( 'absint', $category_ids ) ) ) as $category_id ) {
            $wpdb->insert( $pivot, [ 'project_id' => absint( $project_id ), 'category_id' => $category_id ], [ '%d', '%d' ] );
        }
    }

    /**
     * Make $category_ids the project's categories.
     *
     * @param int   $project_id   Project id.
     * @param int[] $category_ids Category ids.
     *
     * @return void
     */
    public function sync( $project_id, array $category_ids ) {
        $this->detach( $project_id );
        $this->attach( $project_id, $category_ids );
    }

    /**
     * Remove all of a project's category links.
     *
     * @param int $project_id Project id.
     *
     * @return void
     */
    public function detach( $project_id ) {
        $this->unlink( 'project_id', [ absint( $project_id ) ] );
    }

    /**
     * The category with this title and type, created when missing.
     *
     * @param array $data title, description, categorible_type.
     *
     * @return int Category id.
     */
    public function first_or_create( array $data ) {
        $found = $this->query( [
            'where'    => [
                'title'            => $data['title'],
                'categorible_type' => $data['categorible_type'],
            ],
            'per_page' => 1,
        ] );

        return $found ? $found[0]->get_id() : $this->create( $data );
    }

    /**
     * Delete pivot rows where $column is in $ids.
     *
     * @param string $column category_id or project_id.
     * @param int[]  $ids    Ids.
     *
     * @return void
     */
    private function unlink( $column, array $ids ) {
        global $wpdb;

        $ids = array_values( array_filter( $ids ) );

        if ( ! $ids || ! in_array( $column, [ 'category_id', 'project_id' ], true ) ) {
            return;
        }

        $pivot  = esc_sql( wedevs_pm_tb_prefix() . 'pm_category_project' );
        $format = implode( ',', array_fill( 0, count( $ids ), '%d' ) );

        $wpdb->query( $wpdb->prepare( "DELETE FROM {$pivot} WHERE {$column} IN ($format)", $ids ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table escaped, column allow-listed, ids prepared.
    }
}
