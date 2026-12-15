<?php

namespace WeDevs\PM\Task\Models;

use WeDevs\PM\Core\DB_Connection\Model as Eloquent;
use WeDevs\PM\Common\Traits\Model_Events;
use WeDevs\PM\Task\Task_Model_Trait;
use WeDevs\PM\Task_List\Models\Task_List;
use WeDevs\PM\Project\Models\Project;
use Carbon\Carbon;


class Task extends Eloquent {
    use Model_Events, Task_Model_Trait;

    protected $table = 'pm_tasks';

    const INCOMPLETE = 0;
    const COMPLETE   = 1;
    const PENDING    = 2;

    protected $fillable = [
        'title',
        'description',
        'estimation',
        'start_at',
        'due_date',
        'complexity',
        'priority',
        'payable',
        'recurrent',
        'status',
        'is_private',
        'project_id',
        'completed_by',
        'completed_at',
        'parent_id',
        'created_by',
        'updated_by'
    ];

    protected $dates = ['start_at', 'due_date', 'completed_at'];

    protected $attributes = [
        'priority' => 1,
    ];

    public function scopeCompleted($query) {
        return $query->where('status', Task::COMPLETE);
    }

    public function scopeIncomplete($query) {
        return $query->where('status', Task::INCOMPLETE);
    }

    public function scopeOverdue( $query ) {
        $today = Carbon::now();
        return $query->whereDate('due_date', '<', $today);
    }

    public function scopeParent( $query ){
        return $query->where('parent_id', 0);
    }

    public function task_lists() {
        return $this->belongsToMany( 'WeDevs\PM\Task_List\Models\Task_List', wedevs_pm_tb_prefix() . 'pm_boardables', 'boardable_id', 'board_id' )
            ->where( wedevs_pm_tb_prefix() . 'pm_boardables.board_type', 'task_list')
            ->where( wedevs_pm_tb_prefix() . 'pm_boardables.boardable_type', 'task');
    }

    public function scopeSubTasks( $query ) {
        return $query->where( 'parent_id', $this->id );
    }

    /**
     * Tasks linked to at least one board, as whereHas('boards', $where) read them.
     *
     * @param \Illuminate\Database\Eloquent\Builder $query Query.
     * @param callable|null                         $where Narrows the pm_boards row.
     *
     * @return \Illuminate\Database\Eloquent\Builder
     */
    public function scopeOnBoard( $query, $where = null ) {
        $tasks      = $this->getTable();
        $boards     = wedevs_pm_tb_prefix() . 'pm_boards';
        $boardables = wedevs_pm_tb_prefix() . 'pm_boardables';

        return $query->whereExists( function ( $q ) use ( $tasks, $boards, $boardables, $where ) {
            $q->from( $boards )
                ->join( $boardables, "{$boards}.id", '=', "{$boardables}.board_id" )
                ->whereColumn( "{$tasks}.id", "{$boardables}.boardable_id" )
                ->where( "{$boardables}.boardable_type", 'task' );

            if ( $where ) {
                $where( $q );
            }
        } );
    }

    /**
     * Tasks with an assignee row, as whereHas('assignees', $where) read them.
     *
     * @param \Illuminate\Database\Eloquent\Builder $query Query.
     * @param callable|null                         $where Narrows the pm_assignees row.
     * @param bool                                  $not   True for tasks without such a row.
     *
     * @return \Illuminate\Database\Eloquent\Builder
     */
    public function scopeWhereAssignee( $query, $where = null, $not = false ) {
        $tasks     = $this->getTable();
        $assignees = wedevs_pm_tb_prefix() . 'pm_assignees';

        return $query->whereExists( function ( $q ) use ( $tasks, $assignees, $where ) {
            $q->from( $assignees )->whereColumn( "{$tasks}.id", "{$assignees}.task_id" );

            if ( $where ) {
                $where( $q );
            }
        }, 'and', $not );
    }

    /**
     * Tasks without a task meta row, as doesntHave('metas', 'and', $where) read them.
     *
     * @param \Illuminate\Database\Eloquent\Builder $query Query.
     * @param callable|null                         $where Narrows the pm_meta row.
     *
     * @return \Illuminate\Database\Eloquent\Builder
     */
    public function scopeWithoutMeta( $query, $where = null ) {
        $tasks = $this->getTable();
        $meta  = wedevs_pm_tb_prefix() . 'pm_meta';

        return $query->whereNotExists( function ( $q ) use ( $tasks, $meta, $where ) {
            $q->from( $meta )->whereColumn( "{$tasks}.id", "{$meta}.entity_id" )->where( 'entity_type', 'task' );

            if ( $where ) {
                $where( $q );
            }
        } );
    }

    /**
     * Items of a board as the board's ORM relation read them, pivot row
     * included (milestone lists and tasks, kanban column tasks).
     *
     * @param int    $board_id       Board id.
     * @param string $board_type     Board type.
     * @param string $class          Item model class (Task or Task_List).
     * @param string $boardable_type Item type.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsToMany
     */
    public static function board_relation( $board_id, $board_type, $class = self::class, $boardable_type = 'task' ) {
        return ( new $class() )->forceFill( [ 'id' => (int) $board_id ] )
            ->belongsToMany( $class, wedevs_pm_tb_prefix() . 'pm_boardables', 'board_id', 'boardable_id' )
            ->where( 'boardable_type', $boardable_type )
            ->where( 'board_type', $board_type );
    }

    public function user() {
        return $this->belongsToMany( 'WeDevs\PM\User\Models\User', wedevs_pm_tb_prefix() . 'pm_assignees', 'task_id', 'assigned_to' )
            ->withPivot('completed_at', 'assigned_at', 'started_at', 'status');
    }

    public function projects() {
        return $this->belongsTo( 'WeDevs\PM\Project\Models\Project', 'project_id');
    }

    public function task_model( $key = '' ) {
        return apply_filters( 'wedevs_task_model', $this, $key );
    }

    public function completer() {
        return $this->belongsTo( 'WeDevs\PM\User\Models\User', 'completed_by' );
    }

    public function labels() {
        return apply_filters( 'wedevs_pm_task_model_labels', $this );
    }

}
