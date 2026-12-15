<?php

namespace WeDevs\PM\Imports\Helpers;


class Trello_helper {

        private $api_key ;
        private $token ;
        private $api ;
        private $key_bind ;


        public function __construct($api_key,$token,$mode){
            $this->setup_trello($api_key,$token,$mode);
        }

        private function setup_trello($api_key,$token,$mode){
            $this->api_key = $api_key ;
            $this->token = $token ;
            $this->api= 'https://api.trello.com/1/';
            $this->key_bind = 'key='. $this->api_key .'&token='. $this->token ;
        }

        public function remote_addr($source,$querystring){
            $query = is_array( $querystring ) ? $querystring : [];
            $query['key']   = $this->api_key;
            $query['token'] = $this->token;
            return $this->api . $source . '?' . http_build_query( $query, '', '&', PHP_QUERY_RFC3986 );
        }

        public function make_request($source,$querystring,$calback){
        // Ids in the path come from the request: only Trello-style
        // alphanumeric segments may reach the API URL.
        if ( ! preg_match( '#^[A-Za-z0-9]+(/[A-Za-z0-9]+)*$#', (string) $source ) ) {
            return $calback( wp_json_encode( [ 'error' => 'invalid_request' ] ) );
        }
        $url = $this->remote_addr($source,$querystring);

        // Make the request using wp_remote_get
        $response = wp_remote_get($url, [
            'timeout' => 30,
            'sslverify' => true
        ]);

        // Check for errors
        if (is_wp_error($response)) {
            return $calback(json_encode(['error' => $response->get_error_message()]));
        }

        // Get the response body
        $resp = wp_remote_retrieve_body($response);

        return $calback($resp);
    }

        public function get_trello_user(){
            return $this->make_request('token/'.$this->token ,[],function($data){
                return json_decode($data) ;
            });
        }

        public function get_trello_boards($trello_user){
            return $this->make_request(
                'members/' . ( isset( $trello_user->idMember ) && is_scalar( $trello_user->idMember ) ? $trello_user->idMember : '' ) . '/boards',
                [
                    'fields' => 'id,name,desc,closed,dateLastActivity,memberships'
                ],
                function($data){
                    return json_decode($data) ;
                }) ;
        }

        public function get_trello_lists($trello_boards){
            $trello_lists = [];
            if(!empty($trello_boards)){
                foreach( (array) $trello_boards as $tb){
                    $trello_lists[$tb->id] =$this->make_request(
                        'boards/' . $tb->id . '/lists',
                        [],
                        function($data){
                            return json_decode($data) ;
                        }) ;
                }
            }
            return $trello_lists;
        }

        public function get_trello_cards($trello_lists){
            $trello_cards = [];
            if(!empty($trello_lists)){
                foreach( (array) $trello_lists as $trlst){
                    foreach( (array) $trlst as $tl) {
                         $card_res = $this->make_request(
                                'lists/' . $tl->id . '/cards',
                                [
                                    /*'fields' => 'name,desc,closed,id,dateLastActivity,idBoard,idList'*/
                                ],
                                function ($data) {
                                    return json_decode($data);
                                });
                         if(!empty($card_res)){
                             $trello_cards[$tl->id] = $card_res ;
                         }
                    }
                }
            }
            return $trello_cards;
        }

        public function get_trello_checklist($trello_cards){
        $trello_checklists_arr = [];
        foreach( (array) $trello_cards as $tcs){
            if(!empty($tcs)){
                foreach( (array) $tcs as $tc){
                    $checklists_res = $this->make_request(
                        'cards/' . $tc->id . '/checklists',
                        [
                            'fields' => 'all'
                        ],
                        function ($data) {
                            return json_decode($data);
                        });
                    if(!empty($checklists_res)){
                        $checkItem = [];
                        foreach( (array) $checklists_res as $checklists_re){
                            foreach( (array) $checklists_re->checkItems as $checkItems){
                                $curcheckItems = new \stdClass();
                                $curcheckItems->id = $checkItems->id ;
                                $curcheckItems->idBoard = $checklists_re->idBoard ;
                                $curcheckItems->idCard = $checklists_re->idCard ;
                                $curcheckItems->name = $checkItems->name ;
                                $checkItem[] = $curcheckItems ;
                            }
                        }
                        //$trello_checklists_arr[$tc->id] = $checklists_res ;
                        $trello_checklists_arr[$tc->id] = array_merge($checklists_res,$checkItem) ;
                    }
                }
            }
        }
        return $trello_checklists_arr ;
    }

        public function get_trello_users($trello_cards){
            $trello_users_arr = [];
            foreach( (array) $trello_cards as $tcs){
                if(!empty($tcs)){
                    foreach( (array) $tcs as $tc){
                        $user_res = $this->make_request(
                            'cards/' . $tc->id . '/members',
                            [
                                'fields' => 'all'
                            ],
                            function ($data) {
                                return json_decode($data);
                            });
                        if(!empty($user_res)){
                            $trello_users_arr[$tc->id] = [
                                'user_res' => $user_res,
                                'project_id' => $tc->idBoard,
                                'list_id' => $tc->idList,
                                'task_id' => $tc->id
                            ] ;
                        }
                    }
                }
            }
            return $trello_users_arr ;
        }

}
