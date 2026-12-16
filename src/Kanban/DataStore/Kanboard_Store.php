<?php

namespace WeDevs\PM\Kanban\DataStore;

use WeDevs\PM\Kanban\Models\Kanboard;
use WeDevs\PM\Core\Abstracts\Base_Store;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Kanban columns: pm_boards rows of type kanboard.
 */
class Kanboard_Store extends Base_Store {

    /**
     * @var string
     */
    protected $model = Kanboard::class;

    /**
     * @var array
     */
    protected $scope = [ 'type' => 'kanboard' ];

    /**
     * Highest column order in a project, or 0.
     *
     * @param int $project_id Project id.
     *
     * @return int|string The stored order, as the ORM read it.
     */
    public function latest_order( $project_id ) {
        $board = $this->find_first( [ 'project_id' => $project_id ], 'order', 'DESC' );

        return $board ? $board->order : 0;
    }
}
