<?php

namespace WeDevs\PM\Common\Models;

use WeDevs\PM\Core\Abstracts\Base_Model;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * A pm_boardables row: an item (task, list, user, ...) linked to a board.
 */
class Boardable extends Base_Model {

    const TABLE = 'pm_boardables';

    const FIELDS = [
        'board_id',
        'board_type',
        'boardable_id',
        'boardable_type',
        'order',
        'created_by',
        'updated_by',
    ];

    /**
     * @param array|object $data Row.
     */
    public function __construct( $data = [] ) {
        parent::__construct( $data );

        if ( isset( $this->data['id'] ) ) {
            $this->data['id'] = (int) $this->data['id'];
        }
    }
}
