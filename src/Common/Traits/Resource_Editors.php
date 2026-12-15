<?php

namespace WeDevs\PM\Common\Traits;

use WeDevs\PM\User\REST\Users_Controller;

/**
 * creator and updater includes of a Fractal transformer whose model has
 * created_by and updated_by columns.
 */
trait Resource_Editors {

    public function includeCreator( $item ) {
        return $this->primitive( [ 'data' => Users_Controller::prepare_user( $item->created_by, null, $this->getCurrentScope()->getIdentifier( 'creator' ) . '.' ) ] );
    }

    public function includeUpdater( $item ) {
        return $this->primitive( [ 'data' => Users_Controller::prepare_user( $item->updated_by, null, $this->getCurrentScope()->getIdentifier( 'updater' ) . '.' ) ] );
    }
}
