<?php
namespace WeDevs\PM\Imports\Controllers;

use WP_REST_Request;
use WeDevs\PM\Imports\Helpers\Trello_helper ;
use WeDevs\PM\Imports\Helpers\Import_helper as Import_helper ;
use WeDevs\PM\REST\RestController;


class Trello_Controller extends RestController {

    /**
     * Register this controller's REST routes (pm/v2).
     *
     * @return void
     */
    public function register_routes() {
        $this->route( 'GET', 'trello', 'index', [ \WeDevs\PM\Core\Permissions\Settings_Page_Access::class ] );
        $this->route( 'POST', 'trello', 'index', [ \WeDevs\PM\Core\Permissions\Settings_Page_Access::class ] );
        $this->route( 'GET', 'trello/test', 'test', [ \WeDevs\PM\Core\Permissions\Settings_Page_Access::class ] );
        $this->route( 'POST', 'trello/test', 'test', [ \WeDevs\PM\Core\Permissions\Settings_Page_Access::class ] );
        $this->route( 'GET', 'trello/get_user', 'get_user', [ \WeDevs\PM\Core\Permissions\Settings_Page_Access::class ] );
        $this->route( 'POST', 'trello/get_user', 'get_user', [ \WeDevs\PM\Core\Permissions\Settings_Page_Access::class ] );
        $this->route( 'GET', 'trello/get_boards', 'get_boards', [ \WeDevs\PM\Core\Permissions\Settings_Page_Access::class ] );
        $this->route( 'POST', 'trello/get_boards', 'get_boards', [ \WeDevs\PM\Core\Permissions\Settings_Page_Access::class ] );
        $this->route( 'GET', 'trello/get_lists', 'get_lists', [ \WeDevs\PM\Core\Permissions\Settings_Page_Access::class ] );
        $this->route( 'POST', 'trello/get_lists', 'get_lists', [ \WeDevs\PM\Core\Permissions\Settings_Page_Access::class ] );
        $this->route( 'GET', 'trello/get_cards', 'get_cards', [ \WeDevs\PM\Core\Permissions\Settings_Page_Access::class ] );
        $this->route( 'POST', 'trello/get_cards', 'get_cards', [ \WeDevs\PM\Core\Permissions\Settings_Page_Access::class ] );
        $this->route( 'GET', 'trello/get_subcards', 'get_subcards', [ \WeDevs\PM\Core\Permissions\Settings_Page_Access::class ] );
        $this->route( 'POST', 'trello/get_subcards', 'get_subcards', [ \WeDevs\PM\Core\Permissions\Settings_Page_Access::class ] );
        $this->route( 'GET', 'trello/get_users', 'get_users', [ \WeDevs\PM\Core\Permissions\Settings_Page_Access::class ] );
        $this->route( 'POST', 'trello/get_users', 'get_users', [ \WeDevs\PM\Core\Permissions\Settings_Page_Access::class ] );
    }



    public function __construct(){
        set_time_limit(0);
    }

    public function index( WP_REST_Request $request ) {

    }

    public function test( WP_REST_Request $request ) {

        $app_key = trim(sanitize_text_field($request->get_param('app_key')));
        $app_token = trim(sanitize_text_field($request->get_param('app_token')));
        $trello_helper = new Trello_helper($app_key,$app_token,'dev');

        $trello_tree = [];
        $trello_user = $trello_helper->get_trello_user();
        $trello_tree['user_id'] = isset( $trello_user->idMember ) ? $trello_user->idMember : null;

        $trello_boards = $trello_helper->get_trello_boards($trello_user);

        $trello_boards = is_array( $trello_boards ) ? $trello_boards : [];
        $trello_tree['user_boards'] = array_chunk($trello_boards,5);

        $trello_lists = $trello_helper->get_trello_lists($trello_boards);
        $trello_tree['user_boards_lists'] = $trello_lists;

        $trello_cards = $trello_helper->get_trello_cards($trello_lists);
        $trello_tree['user_boards_lists_cards'] = $trello_cards;

        $trello_users = $trello_helper->get_trello_users($trello_cards);
        $trello_tree['user_boards_lists_cards_users'] = $trello_users;

        $trello_users = $trello_helper->get_trello_checklist($trello_cards);
        $trello_tree['user_boards_lists_cards_checklists'] = $trello_users;

        return $trello_tree ;
    }

    public function get_user(WP_REST_Request $request){
        $app_key = trim(sanitize_text_field($request->get_param('app_key')));
        $app_token = trim(sanitize_text_field($request->get_param('app_token')));
        $trello_helper = new Trello_helper($app_key,$app_token,'dev');
        $trello_user = $trello_helper->get_trello_user();
        return $trello_user ;
    }

    /**
     * Decodes an import step's body: the credentials sent as formData plus
     * the data of the previous step. Missing credentials end the step with a 400.
     *
     * @return array|\WP_Error [ payload object, Trello_helper ]
     */
    private function step_payload( WP_REST_Request $request ) {
        $payload   = json_decode( wp_json_encode( $request->get_params() ) );
        $form      = isset( $payload->formData ) && is_object( $payload->formData ) ? $payload->formData : null;
        $app_key   = $form && isset( $form->app_key ) && is_scalar( $form->app_key ) ? trim( sanitize_text_field( $form->app_key ) ) : '';
        $app_token = $form && isset( $form->app_token ) && is_scalar( $form->app_token ) ? trim( sanitize_text_field( $form->app_token ) ) : '';

        if ( '' === $app_key || '' === $app_token ) {
            return new \WP_Error( 'missing_credentials', __( 'The Trello API key and token are required.', 'wedevs-project-manager' ), [ 'status' => 400 ] );
        }

        return [ $payload, new Trello_helper( $app_key, $app_token, 'dev' ) ];
    }

    public function get_boards(WP_REST_Request $request){
        $step = $this->step_payload( $request );
        if ( is_wp_error( $step ) ) {
            return $step;
        }
        list( $payload, $trello_helper ) = $step;
        $data = $payload;
        return Import_helper::save_imported_boards( $trello_helper->get_trello_boards( $data ) );
    }

    public function get_lists(WP_REST_Request $request){
        $step = $this->step_payload( $request );
        if ( is_wp_error( $step ) ) {
            return $step;
        }
        list( $payload, $trello_helper ) = $step;
        $data = isset( $payload->boards_data ) ? $payload->boards_data : [];
        return Import_helper::save_imported_lists( $trello_helper->get_trello_lists( $data ) );
    }

    public function get_cards(WP_REST_Request $request){
        $step = $this->step_payload( $request );
        if ( is_wp_error( $step ) ) {
            return $step;
        }
        list( $payload, $trello_helper ) = $step;
        $data = isset( $payload->lists_data ) ? $payload->lists_data : [];
        return Import_helper::save_imported_cards( $trello_helper->get_trello_cards( $data ) );
    }

    public function get_users(WP_REST_Request $request){
        $step = $this->step_payload( $request );
        if ( is_wp_error( $step ) ) {
            return $step;
        }
        list( $payload, $trello_helper ) = $step;
        $data = isset( $payload->cards_data ) ? $payload->cards_data : [];
        return Import_helper::save_imported_user( $trello_helper->get_trello_users( $data ) );
    }

    public function get_subcards(WP_REST_Request $request){
        $step = $this->step_payload( $request );
        if ( is_wp_error( $step ) ) {
            return $step;
        }
        list( $payload, $trello_helper ) = $step;
        $data = isset( $payload->cards_data ) ? $payload->cards_data : [];
        return Import_helper::save_imported_checklists( $trello_helper->get_trello_checklist( $data ) );
    }


}
