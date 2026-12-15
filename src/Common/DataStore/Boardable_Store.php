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
}
