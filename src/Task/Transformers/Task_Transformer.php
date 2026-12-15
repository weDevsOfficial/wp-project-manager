<?php

namespace WeDevs\PM\Task\Transformers;

use WeDevs\PM\Task\Models\Task;
use League\Fractal\TransformerAbstract;
use WeDevs\PM\Task_List\Transformers\Task_List_Transformer;
use WeDevs\PM\Comment\Controllers\Comment_Controller;
use WeDevs\PM\Comment\DataStore\Comment_Store;
use WeDevs\PM\File\Controllers\File_Controller;
use WeDevs\PM\File\DataStore\File_Store;
use WeDevs\PM\User\Models\User;
use WeDevs\PM\User\Transformers\User_Transformer;
use WeDevs\PM\Activity\Controllers\Activity_Controller;
use WeDevs\PM\Activity\DataStore\Activity_Store;
use WeDevs\PM\Common\Traits\Resource_Editors;
use WeDevs\PM\Common\DataStore\Assignee_Store;
use WeDevs\PM\Common\DataStore\Board_Store;
use WeDevs\PM\Common\DataStore\Boardable_Store;
use WeDevs\PM\Common\DataStore\Meta_Store;
use WeDevs\PM\REST\RestController;
use WeDevs\PM\User\Helper\User_Response;
use WeDevs\PM\Core\Router\WP_Router;


class Task_Transformer extends TransformerAbstract {

    use Resource_Editors;

    /**
     * List of resources to automatically include
     *
     * @var array
     */
    protected $defaultIncludes = [
        'creator', 'updater', 'task_list', 'assignees'
    ];

    /**
     * List of resources possible to include
     *
     * @var array
     */
    protected $availableIncludes = [
        'boards', 'comments', 'files', 'completer', 'activities'
    ];

    /**
     * Turn this item object into a generic array
     *
     * @return array
     */
    public function transform( Task $item ) {
        if ( $item->pivot ) {
            $order = $item->pivot->order;
        } else {
            $orderObj = ( new Boardable_Store() )->find_first( [ 'boardable_id' => $item->id, 'boardable_type' => 'task' ] );
            if ( $orderObj ) {
                $order = $orderObj->order;
            } else {
                $order = 0;
            }
        }

        return apply_filters(
            'wedevs_pm_task_transform',
            [
                'id'           => (int) $item->id,
                'title'        => html_entity_decode( $item->title, ENT_QUOTES, 'UTF-8' ),
                'description'  => [ 'html' => wedevs_pm_get_content( wedevs_pm_kses( $item->description ) ), 'content' => wedevs_pm_kses( $item->description ) ],
                'estimation'   => $item->estimation,
                'start_at'     => wedevs_pm_format_date( $item->start_at ),
                'due_date'     => wedevs_pm_format_date( $item->due_date ),
                'complexity'   => $item->complexity,
                'priority'     => $item->priority,
                'order'        => (int) $order,
                'payable'      => $item->payable,
                'recurrent'    => $item->recurrent,
                'parent_id'    => $item->parent_id,
                'status'       => $item->status,
                'project_id'   => $item->project_id,
                'category_id'  => $item->category_id,
                'created_at'   => wedevs_pm_format_date( $item->created_at ),
                'completed_at' => wedevs_pm_format_date( $item->completed_at ),
                'updated_at'   => wedevs_pm_format_date( $item->updated_at ),
                'task_list_id' => $item->task_list,
                'meta'         => $this->meta( $item ),
                'type'         => $this->get_type( $item->id )
            ],
            $item
        );
    }

    public function get_type( $item_id ) {
        global $wpdb;

        $tb_task_types     = esc_sql( wedevs_pm_tb_prefix() . 'pm_task_types' );
        $tb_task_type_task = esc_sql( wedevs_pm_tb_prefix() . 'pm_task_type_task' );
        $tb_tasks          = esc_sql( wedevs_pm_tb_prefix() . 'pm_tasks' );

        $result = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT DISTINCT typ.id as type_id, typ.title, typ.description, tk.id as task_id
                FROM {$tb_task_types} as typ
                LEFT JOIN {$tb_task_type_task} as typt ON typ.id = typt.type_id
                LEFT JOIN {$tb_tasks} as tk ON tk.id = typt.task_id
                WHERE tk.id = %d",
                absint( $item_id )
            )
        );

        if ( $result ) {
            $result->id = (int) $result->type_id;

            unset( $result->type_id );
        }

        return $result;

    }


    public function meta( Task $item ) {
        $meta = ( new Meta_Store() )->meta_values( 'task', $item->id );

        $metas = array_merge( $meta, [
            'total_comment'     => ( new Comment_Store() )->count( [ 'where' => [ 'commentable_type' => 'task', 'commentable_id' => $item->id ] ] ),
            'total_files'       => ( new File_Store() )->count( [ 'where' => [ 'fileable_type' => 'task', 'fileable_id' => $item->id ] ] ),
            'total_board'       => ( new Board_Store() )->of_task( $item->id )['total'],
            'total_assignee'    => ( new Assignee_Store() )->count( [ 'where' => [ 'task_id' => $item->id ] ] ),
            'total_sub_task'    => 0,
            'can_complete_task' => wedevs_pm_user_can_complete_task( $item ),
        ] );
        
	    return $metas;
    }


    /**
     * Getter for defaultIncludes.
     *
     * @return array
     */
    public function getDefaultIncludes()
    {
        return apply_filters( "wedevs_pm_task_transformer_default_includes", $this->defaultIncludes );
    }
    /**
     * Include task list
     *
     * @param Task $item
     * @return \League\Fractal\Resource\Item
     */
    public function includeTaskList( Task $item ) { 
        $task_list = $item->task_lists->first();
        
        if ( ! empty( $task_list ) ) {
            return $this->item( $task_list, new Task_List_Transformer );
        }

        return null;
    }

    /**
     * Include boards in which the task is atttached
     *
     * @param Task $item
     * @return \League\Fractal\Resource\Collection
     */
    public function includeBoards( Task $item ) {
        $request = WP_Router::$request;
        $page    = $request ? ( $request->get_param( 'board_page' ) ?? 1 ) : 1;

        $page   = is_scalar( $page ) ? max( 1, (int) $page ) : 1;
        $boards = ( new Board_Store() )->of_task( $item->id, 10, $page );

        return $this->primitive( [
            'data' => array_map( function ( $board ) {
                return [
                    'id'          => $board->get_id(),
                    'title'       => html_entity_decode( (string) $board->title, ENT_QUOTES, 'UTF-8' ),
                    'description' => $board->description,
                    'board_type'  => $board->type,
                    'created_at'  => wedevs_pm_format_date( $board->created_at ),
                    'creator'     => User_Response::item( $board->created_by ),
                    'updater'     => User_Response::item( $board->updated_by ),
                ];
            }, $boards['items'] ),
            'meta' => [ 'pagination' => RestController::pagination( $boards['total'], count( $boards['items'] ), 10, $page ) ],
        ] );
    }

    public function includeComments( Task $item ) {
        $request = WP_Router::$request;
        $page    = $request ? ( $request->get_param( 'comment_page' ) ?? 1 ) : 1;
        $scope   = $this->getCurrentScope()->getIdentifier( 'comments' ) . '.';

        return $this->primitive( Comment_Controller::thread( 'task', $item->id, $scope, (int) wedevs_pm_config( 'app.comment_per_page' ), is_scalar( $page ) ? $page : 1 ) );
    }

    public function includeAssignees( Task $item ) {
        $users = $item->user;
        //pmpr(wedevs_pm_get_response($this->collection( $users, new User_Transformer ))); die();
        return $this->collection( $users, new User_Transformer );
    }

    public function includeActivities( Task $item ) {
        $request = WP_Router::$request;
        $page    = $request ? ( $request->get_param( 'activitie_page' ) ?? 1 ) : 1;

        $scope      = $this->getCurrentScope()->getIdentifier( 'activities' ) . '.';
        $activities = ( new Activity_Store() )->paginate( [ 'resource_type' => 'task', 'resource_id' => $item->id ], 10, is_scalar( $page ) ? $page : 1, 'created_at DESC' );

        return $this->primitive( [ 'data' => Activity_Controller::prepare_activities( $activities['items'], $scope ) ] );
    }

    public function includeFiles( Task $item ) {
        $request = WP_Router::$request;
        $page    = $request ? ( $request->get_param( 'file_page' ) ?? 1 ) : 1;

        return $this->primitive( File_Controller::attached_page( 'task', $item->id, 10, $page ) );
    }

    public function includeCompleter( $item ) {
        $completer = $item->completer;
        return $this->item( $completer, new User_Transformer );
    }
}
