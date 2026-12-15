<?php

namespace WeDevs\PM\Activity\Controllers;

use WP_REST_Request;
use WeDevs\PM\Common\Privacy;
use League\Fractal;
use League\Fractal\Resource\Item as Item;
use League\Fractal\Resource\Collection as Collection;
use League\Fractal\Pagination\IlluminatePaginatorAdapter;
use WeDevs\PM\Common\Traits\Transformer_Manager;
use WeDevs\PM\Activity\Models\Activity;
use WeDevs\PM\Activity\Transformers\Activity_Transformer;
use Illuminate\Pagination\Paginator;
use Illuminate\Database\Capsule\Manager as DB;
use WeDevs\PM\REST\RestController;

class Activity_Controller extends RestController {

    use Transformer_Manager;

    /**
     * Register this controller's REST routes (pm/v2).
     *
     * @return void
     */
    public function register_routes() {
        $this->route( 'GET', 'projects/{project_id}/activities', 'index', [ \WeDevs\PM\Core\Permissions\Access_Project::class ] );
        $this->route( 'GET', 'activities', [ new \WeDevs\PM\Activity\Helper\Activity(), 'get_activities' ], [ \WeDevs\PM\Core\Permissions\Authentic::class ] );
    }


    public function index( WP_REST_Request $request ) {
        
        $per_page   = intval( $request->get_param( 'per_page' ) );
        $page       = intval( $request->get_param( 'page' ) );
        $project_id = intval( $request->get_param( 'project_id' ) );

        $per_page   = $per_page ? $per_page : 20;
        $page       = $page ? intval($page) : 1;

        Paginator::currentPageResolver(function () use ($page) {
            return $page;
        }); 

        $privacy = '1 = 1' . Privacy::where_activity_visible( esc_sql( wedevs_pm_tb_prefix() . 'pm_activities' ) );

        if ( empty( $project_id ) ) {
            $activities = Activity::whereRaw( $privacy )
                ->orderBy( 'created_at', 'DESC' )
                ->paginate( $per_page );
        } else {
            $activities = Activity::where( wedevs_pm_tb_prefix() .'pm_activities.project_id', $project_id )
                ->whereRaw( $privacy )
                ->orderBy( wedevs_pm_tb_prefix() .'pm_activities.created_at', 'desc' )
                ->paginate( $per_page );
            
        }
        
        $activity_collection = $activities->getCollection();
        $resource = new Collection( $activity_collection, new Activity_Transformer );

        $resource->setPaginator( new IlluminatePaginatorAdapter( $activities ) );

        $response = $this->get_response( $resource );
        $response = apply_filters( 'wedevs_pm_get_task', $response , $request);
        return $response ;
    }
}

            


            
