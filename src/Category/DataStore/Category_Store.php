<?php

namespace WeDevs\PM\Category\DataStore;

use WeDevs\PM\Category\Models\Category;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Category persistence.
 *
 * Writes go through the Category model so the wedevs_pm_created/updated/
 * deleting/deleted hooks and the activity log keep firing for add-ons; the
 * model is replaced here, in one place, when the ORM is removed.
 */
class Category_Store {

    /**
     * A page of categories, optionally of one type.
     *
     * @param string $type     categorible_type, or '' for all.
     * @param int    $per_page Rows per page; -1 for all.
     * @param int    $page     1-based page.
     *
     * @return \Illuminate\Contracts\Pagination\LengthAwarePaginator
     */
    public function paginate( $type, $per_page, $page ) {
        $query = $type ? Category::where( 'categorible_type', $type ) : Category::query();

        if ( -1 === (int) $per_page ) {
            $per_page = max( 1, $query->count() );
        }

        return $query->paginate( $per_page, [ '*' ], 'page', $page );
    }

    /**
     * @param int $id Category id.
     *
     * @return Category|null
     */
    public function find( $id ) {
        return Category::find( $id );
    }

    /**
     * @param array $data title, description, categorible_type.
     *
     * @return Category
     */
    public function create( array $data ) {
        return Category::create( $data );
    }

    /**
     * @param Category $category Category.
     * @param array    $data     Changed fields.
     *
     * @return Category
     */
    public function update( Category $category, array $data ) {
        $category->update( $data );

        return $category;
    }

    /**
     * Delete a category and its project links.
     *
     * @param Category $category Category.
     *
     * @return void
     */
    public function delete( Category $category ) {
        $category->projects()->detach();
        $category->delete();
    }

    /**
     * Delete several categories and their project links in two queries.
     *
     * A bulk delete has never fired per-category events or activity entries;
     * that stays so.
     *
     * @param int[] $ids Category ids.
     *
     * @return void
     */
    public function delete_many( array $ids ) {
        global $wpdb;

        $ids    = array_values( array_filter( array_map( 'absint', $ids ) ) );
        $format = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
        $pivot  = esc_sql( wedevs_pm_tb_prefix() . 'pm_category_project' );

        if ( ! $ids ) {
            return;
        }

        $wpdb->query( $wpdb->prepare( "DELETE FROM {$pivot} WHERE category_id IN ($format)", $ids ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name escaped, ids prepared.
        Category::whereIn( 'id', $ids )->delete();
    }
}
