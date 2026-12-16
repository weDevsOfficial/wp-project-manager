<?php

namespace WeDevs\PM\Common\DataStore;

use WeDevs\PM\Common\Models\Boardable;
use WeDevs\PM\Core\Abstracts\Base_Store;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * pm_boardables persistence: items linked to boards, with their order.
 */
class Boardable_Store extends Base_Store {

    /**
     * @var string
     */
    protected $model = Boardable::class;

    /**
     * Highest order of the items of a type on a board, or 0.
     *
     * @param int    $board_id       Board id.
     * @param string $board_type     Board type.
     * @param string $boardable_type Item type.
     *
     * @return int|string The stored order, as the ORM read it.
     */
    public function latest_order( $board_id, $board_type, $boardable_type ) {
        $link = $this->find_first( [
            'board_id'       => $board_id,
            'board_type'     => $board_type,
            'boardable_type' => $boardable_type,
        ], 'order', 'DESC' );

        return $link ? $link->order : 0;
    }

    /**
     * Order of the first link (by id) of each item, as find_first() reads one.
     *
     * @param int[]  $boardable_ids  Item ids.
     * @param string $boardable_type Item type.
     *
     * @return array Item id => order; items without a link are left out.
     */
    public function first_orders( array $boardable_ids, $boardable_type ) {
        $orders = [];

        foreach ( $this->query( [ 'where' => [ 'boardable_id' => array_values( array_filter( array_map( 'absint', $boardable_ids ) ) ), 'boardable_type' => $boardable_type ] ] ) as $link ) {
            if ( ! array_key_exists( (int) $link->boardable_id, $orders ) ) {
                $orders[ (int) $link->boardable_id ] = $link->order;
            }
        }

        return $orders;
    }
}
