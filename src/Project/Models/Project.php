<?php

namespace WeDevs\PM\Project\Models;

use WeDevs\PM\Core\DB_Connection\Model as Eloquent;
use WeDevs\PM\Project\Project_Status;
use WeDevs\PM\Common\Traits\Model_Events;
use WeDevs\PM\Task_List\Models\Task_List;
use WeDevs\PM\Task\Models\Task;
use WeDevs\PM\User\Models\User;
use WeDevs\PM\Role\DataStore\Role_Store;

class Project extends Eloquent {

	use Project_Status, Model_Events;

	const INCOMPLETE = 0;
	const COMPLETE   = 1;
    const PENDING    = 2;
    const ARCHIVED   = 3;

    protected $table = 'pm_projects';

    protected $fillable = [
		'title',
		'description',
		'status',
		'budget',
		'pay_rate',
		'est_completion_date',
		'color_code',
		'order',
        'projectable_type',
        'completed_at',
		'created_by',
		'updated_by',
    ];

    protected $dates = [
    	'est_completion_date'
    ];

    public function scopeSearch( $query, $search ) { 
        $query->where('title',  'LIKE', '%'.$search.'%' )->orWhere( 'description', 'LIKE', '%'.$search.'%');
    }

    /**
     *  we join pm_roles table with pm_role_user 
     */
    public function assignees() {
        $role_id = array_map( function ( $role ) {
            return $role->get_id();
        }, ( new Role_Store() )->query( [ 'where' => [ 'status' => 1 ] ] ) );
        
        return $this->belongsToMany( 'WeDevs\PM\User\Models\User', wedevs_pm_tb_prefix() . 'pm_role_user', 'project_id', 'user_id' )
            ->whereIn( 'role_id', $role_id)
            ->withPivot( 'project_id', 'role_id' ); 
    }

    public function task_lists() {
        return $this->hasMany( 'WeDevs\PM\Task_List\Models\Task_List', 'project_id' );
    }

    public function tasks() {
        return $this->hasMany( 'WeDevs\PM\Task\Models\Task', 'project_id' );
    }

    /**
     * Projects with a pm_meta row of theirs (project_id), as
     * whereHas('meta', $where) read them.
     *
     * @param \Illuminate\Database\Eloquent\Builder $query Query.
     * @param callable|null                         $where Narrows the pm_meta row.
     *
     * @return \Illuminate\Database\Eloquent\Builder
     */
    public function scopeWhereMeta( $query, $where = null ) {
        $projects = $this->getTable();
        $meta     = wedevs_pm_tb_prefix() . 'pm_meta';

        return $query->whereExists( function ( $q ) use ( $projects, $meta, $where ) {
            $q->from( $meta )->whereColumn( "{$projects}.id", "{$meta}.project_id" );

            if ( $where ) {
                $where( $q );
            }
        } );
    }

    public function managers() {
        $role    = ( new Role_Store() )->find_by_slug( 'manager' );
        $role_id = $role ? $role->get_id() : 0;
        return $this->assignees()->where('role_id', $role_id);
    }

    public function co_workers() {
        $role    = ( new Role_Store() )->find_by_slug( 'co_worker' );
        $role_id = $role ? $role->get_id() : 0;
        return $this->assignees()->where('role_id', $role_id);
    }

    public function getFavouriteAttribute(  ) {
        $user_id = get_current_user_id();
        $favourite = ( new \WeDevs\PM\Common\DataStore\Meta_Store() )->find_first( [
            'project_id'  => $this->id,
            'meta_key'    => 'favourite_project', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- pm_meta column.
            'entity_type' => 'project',
            'entity_id'   => $user_id,
        ] );
        

        return empty($favourite) ? null: $favourite;
    }

    public function labels() {
        return  apply_filters( 'wedevs_pm_task_label', $this );
    }
}
