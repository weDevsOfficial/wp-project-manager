<?php

namespace WeDevs\PM\Core\Contracts;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Persistence for one plugin table: the only place its SQL lives.
 */
interface Data_Store {

    /**
     * @param array $data Column values.
     *
     * @return int New id, or 0 on failure.
     */
    public function create( array $data );

    /**
     * @param int $id Row id.
     *
     * @return \WeDevs\PM\Core\Abstracts\Base_Model|null
     */
    public function read( $id );

    /**
     * @param int   $id   Row id.
     * @param array $data Changed column values.
     *
     * @return bool
     */
    public function update( $id, array $data );

    /**
     * @param int $id Row id.
     *
     * @return bool
     */
    public function delete( $id );

    /**
     * @param array $args where (column => value|array|null), orderby, order, per_page (-1 for all), page.
     *
     * @return \WeDevs\PM\Core\Abstracts\Base_Model[]
     */
    public function query( array $args = [] );

    /**
     * @param array $args Same where as query().
     *
     * @return int
     */
    public function count( array $args = [] );
}
