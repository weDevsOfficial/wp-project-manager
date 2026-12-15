<?php

namespace WeDevs\PM\Role\DataStore;

use WeDevs\PM\Role\Models\Role;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Role persistence. Writes go through the Role model so model events and the
 * activity log keep firing (see Category_Store).
 */
class Role_Store {

    /**
     * Active roles, one page.
     *
     * @return \Illuminate\Contracts\Pagination\LengthAwarePaginator
     */
    public function paginate_active() {
        return Role::where( 'status', 1 )->paginate();
    }

    /**
     * An active role.
     *
     * @param int $id Role id.
     *
     * @return Role|null
     */
    public function find_active( $id ) {
        return Role::where( 'status', 1 )->find( $id );
    }

    /**
     * @param int $id Role id.
     *
     * @return Role|null
     */
    public function find( $id ) {
        return Role::find( $id );
    }

    /**
     * @param string $slug Role slug.
     *
     * @return Role|null
     */
    public function find_by_slug( $slug ) {
        return Role::where( 'slug', $slug )->first();
    }

    /**
     * @param array $data Role fields.
     *
     * @return Role
     */
    public function create( array $data ) {
        return Role::create( $data );
    }

    /**
     * @param Role  $role Role.
     * @param array $data Changed fields.
     *
     * @return Role
     */
    public function update( Role $role, array $data ) {
        $role->update( $data );

        return $role;
    }

    /**
     * @param Role $role Role.
     *
     * @return void
     */
    public function delete( Role $role ) {
        $role->delete();
    }
}
