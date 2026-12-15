<?php

namespace WeDevs\PM\Task_List\Models;

use WeDevs\PM\Core\DB_Connection\Model as Eloquent;
use WeDevs\PM\Common\Traits\Model_Events;
use WeDevs\PM\Task\Models\Task;
use WeDevs\PM\User\Models\User;
use WeDevs\PM\Common\Traits\Board_Status;

class Task_List extends Eloquent {
    use Model_Events, Board_Status;

    protected $table = 'pm_boards';

    protected $fillable = [
        'title',
        'description',
        'order',
        'status',
        'is_private',
        'project_id',
        'created_by',
        'updated_by',
    ];

    protected $attributes = ['type' => 'task_list'];



    public function newQuery( $except_deleted = true ) {
        return parent::newQuery( $except_deleted )->where( 'type', '=', 'task_list' );
    }

    public function tasks( $project_id = false ) {
        $tasks = $this->belongsToMany( 'WeDevs\PM\Task\Models\Task', wedevs_pm_tb_prefix() . 'pm_boardables', 'board_id', 'boardable_id' )
            ->where( wedevs_pm_tb_prefix() . 'pm_boardables.boardable_type', 'task' )
            ->where( wedevs_pm_tb_prefix() . 'pm_boardables.board_type', 'task_list' )
            ->withPivot( 'order' );

        if ( $project_id ) {
            $tasks = apply_filters( 'wedevs_pm_filter_task_permission', $tasks,  $project_id );
        }

        return $tasks;
    }

    public function assignees() {
        return $this->belongsToMany( 'WeDevs\PM\User\Models\User', wedevs_pm_tb_prefix() . 'pm_boardables', 'board_id', 'boardable_id')
            ->where( 'board_type', 'task_list' )
            ->where( 'boardable_type', 'user' );
    }

    /**
     * Lists without a list meta row, as doesntHave('metas', 'and', $where) read them.
     *
     * @param \Illuminate\Database\Eloquent\Builder $query Query.
     * @param callable|null                         $where Narrows the pm_meta row.
     *
     * @return \Illuminate\Database\Eloquent\Builder
     */
    public function scopeWithoutMeta( $query, $where = null ) {
        $lists = $this->getTable();
        $meta  = wedevs_pm_tb_prefix() . 'pm_meta';

        return $query->whereNotExists( function ( $q ) use ( $lists, $meta, $where ) {
            $q->from( $meta )->whereColumn( "{$lists}.id", "{$meta}.entity_id" )->where( 'entity_type', 'task_list' );

            if ( $where ) {
                $where( $q );
            }
        } );
    }

    /**
     * Lists with a list meta row, as has('metas', '>=', 1, 'and', $where) read them.
     *
     * @param \Illuminate\Database\Eloquent\Builder $query Query.
     * @param callable|null                         $where Narrows the pm_meta row.
     *
     * @return \Illuminate\Database\Eloquent\Builder
     */
    public function scopeHasMeta( $query, $where = null ) {
        $lists = $this->getTable();
        $meta  = wedevs_pm_tb_prefix() . 'pm_meta';

        return $query->whereExists( function ( $q ) use ( $lists, $meta, $where ) {
            $q->from( $meta )->whereColumn( "{$lists}.id", "{$meta}.entity_id" )->where( 'entity_type', 'task_list' );

            if ( $where ) {
                $where( $q );
            }
        } );
    }

    public static function latest_order($project_id) {
        return  self::where( 'type', 'task_list' )
            ->where('project_id', $project_id)
            ->whereNotIn('order', array('99999999', '999999'))
            ->max('order');
    }

}
