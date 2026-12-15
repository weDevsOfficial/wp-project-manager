<?php
/**
 * Created by PhpStorm.
 * User: wedevs-macbook-2
 * Date: 18/12/18
 * Time: 5:48 PM
 */

namespace WeDevs\PM\Tools\Helpers;
use Carbon\Carbon;
use WP_Background_Process;
use WP_Query;
use WeDevs\PM\Project\Models\Project;
use WeDevs\PM\Project\DataStore\Project_Store;
use WeDevs\PM\Task\Models\Task;
use WeDevs\PM\Task\DataStore\Task_Store;
use WeDevs\PM\User\DataStore\User_Role_Store;
use WeDevs\PM\Common\DataStore\Board_Store;
use WeDevs\PM\Common\DataStore\Boardable_Store;
use WeDevs\PM\Common\DataStore\Assignee_Store;

use WeDevs\PM\Tools\Library\PM_ActiveCol;

class ImportActivecollab extends WP_Background_Process
{
    /**
     * @var string
     */
    protected $action = 'activecol_import';
    private $credentials; //= wedevs_pm_get_settings('activecol_credentials');
    private $activecol;
    private $imported;
    private $importing;
    private $projectDetails;
    private $taskLists;
    private $members;

    public function __construct()
    {
        parent::__construct();
        add_action('init', [$this, 'after_load_wp'] );
//        $this->after_load_wp();
    }

    public function after_load_wp() {
        $this->credentials = wedevs_pm_get_setting('activecol_credentials');
        if(!$this->credentials){
            wedevs_pm_set_settings('activecol_credentials', array('token' => '', 'url' => '', 'accID' => ''));
        } else {
            if(array_key_exists('token', $this->credentials)) {
                $this->activecol = new PM_ActiveCol($this->credentials['url'],$this->credentials['token']);

            }
            $this->imported = get_option('imported_from_activecol');
            $this->importing = get_option('importing_from_activecol');
            if(!$this->imported){
                add_option('imported_from_activecol', array());
            }
            if(!$this->importing){
                add_option('importing_from_activecol', array());
            }
        }

        new FormatActiveCollab();

    }

    /**
     * Task
     *
     * Override this method to perform any actions required on each
     * queue item. Return the modified item for further processing
     * in the next pass through. Or, return false to remove the
     * item from the queue.
     *
     * @param mixed $item Queue item to iterate over
     *
     * @return mixed
     */
    protected function task( $item ) {
        // Actions to perform
        if(!in_array($item, $this->imported)) {
            $this->fetchAndSaveactivecol($item);
            array_push($this->imported, $item);
            if (in_array($item, $this->importing)) {
                $key = array_search($item, $this->importing);
                unset($this->importing[$key]);
                update_option('importing_from_activecol', $this->importing);
            }
            update_option('imported_from_activecol', $this->imported);
        }
        return false;
    }

    /**
     * Complete
     *
     * Override if applicable, but ensure that the below actions are
     * performed, or, call parent::complete().
     */
    protected function complete() {
        parent::complete();

        // Show notice to user or perform some other arbitrary task...
    }

    /**
     * Handle cron healthcheck
     *
     * Restart the background process if not already running
     * and data exists in the queue.
     */
    public function handle_cron_healthcheck() {
        if ( $this->is_process_running() ) {
            // Background process already running.
            return;
        }

        if ( $this->is_queue_empty() ) {
            // No data to process.
            $this->clear_scheduled_event();
            return;
        }

        $this->handle();
    }

    /**
     * takes activecol board id and fetch all boards
     * from API
     * @param $project_id
     */

    public function fetchAndSaveactivecol($project_id) {
        $fr = new FileData();
        $this->projectDetails = $fr->get_content('acl/active_collab_project_'.$project_id.'.wppm');
        $this->migrateProjectMembers($this->projectDetails['members'], $project_id);
        // The ORM stamped the current user over created_by and updated_by; the calls still create the imported users.
        $this->getOrCreateUserId($this->makeUname($this->projectDetails['created_by']), $this->projectDetails['created_by']);
        $this->getOrCreateUserId('xyz123', $this->projectDetails['created_by']);
        $pm_project = ( new Project_Store() )->create_item( [
            'title'               => $this->projectDetails['title'],
            'description'         => $this->projectDetails['description'],
            'status'              => $this->projectDetails['status'],
            'budget'              => $this->projectDetails['budget'],
            'pay_rate'            => $this->projectDetails['pay_rate'],
            'est_completion_date' => $this->projectDetails['est_completion_date'],
            'color_code'          => $this->projectDetails['color_code'],
            'order'               => $this->projectDetails['order'],
            'projectable_type'    => $this->projectDetails['projectable_type'],
            'completed_at'        => $this->projectDetails['completed_at'],
        ] );
        // The import's own timestamps, which the model's save kept.
        $GLOBALS['wpdb']->update( Project::table(), [ 'created_at' => $this->projectDetails['created_at'], 'updated_at' => $this->projectDetails['updated_at'] ], [ 'id' => $pm_project->id ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- one import row.
        $this->fetchAndSaveLists($this->projectDetails['tasks_lists'], $project_id, $pm_project->id);

        error_log($this->projectDetails['title']);

    }

    /**
     * converting activecol lists to cpm boards
     * fetching all lists from activecol API against its board
     * activecol lists to cpm boards
     * @param $project_id
     * @param $pm_project_id
     */

    public function fetchAndSaveLists( $taskLists, $aclPID, $pm_project_id ){

        $pm_board = ( new Board_Store() )->create_item( [
            'title'       => "inbox",
            'description' => "",
            'order'       => "1",
            'type'        => "task_list",
            'status'      => 1, // $list['closed']
            'project_id'  => $pm_project_id,
        ] );
        $this->taskLists['inbox'] = $pm_board->id;


            foreach ($taskLists as $taskList) {
                // The ORM stamped the current user over this; the call still creates the imported user.
                $this->getOrCreateUserId($this->makeUname($taskList['created_by']),$taskList['created_by']);
                $pm_board_pre = ( new Board_Store() )->create_item( [
                    'title'       => $taskList['title'],
                    'description' => "",
                    'order'       => "1",
                    'type'        => "task_list",
                    'status'      => 1, // $list['closed']
                    'project_id'  => $pm_project_id,
                ] );
                $this->taskLists[$taskList['id']] = $pm_board_pre->id;
            }

            $this->fetchAndSaveTasks($this->projectDetails['tasks'], $pm_project_id);

    }

    /**
     * Converting activecol cards to pm tasks
     * @param $list_id
     * @param $pm_board_id
     */
    public function fetchAndSaveTasks($tasks, $pm_project_id){

        foreach ($tasks as $task) {
            $pm_taks = ( new Task_Store() )->create_item( [
                'title'        => $task['title'],
                'description'  => $task['description'],
                'estimation'   => 0,
                'start_at'     => $task['start_at'],
                'due_date'     => $task['due_date'],
                'complexity'   => 0,
                'priority'     => 1,
                'payable'      => null,
                'recurrent'    => 0,
                'status'       => 0,
                'project_id'   => $pm_project_id,
                'completed_by' => null,
                'completed_at' => null,
                'parent_id'    => 0,
            ] );
            // The import's own timestamps, which the model's save kept.
            $GLOBALS['wpdb']->update( Task::table(), [ 'created_at' => $task['created_at'], 'updated_at' => $task['updated_at'] ], [ 'id' => $pm_taks->id ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- one import row.

            $boardid = $this->makeBoardable(
                $this->taskLists[$task['task_list_id']],
                $pm_taks->id
            );
            $this->setAssignee($task['assignee_id'], $pm_taks->id, $pm_project_id);

            $this->migrateTaskComments($task['comments'], $pm_project_id, $pm_taks->id);

            $this->migrateTaskSubs($task['subtasks'], $boardid, $pm_project_id, $pm_taks->id);

        }
    }

    public function migrateTaskSubs($tasksubs,$pm_board_id, $pm_project_id, $pm_task_id){

        foreach ($tasksubs as $tasksub) {

            $subtask = array(
                'title' => $tasksub['title'],
                'description' => "",
                'estimation' => "0",
                'start_at' => null,
                'due_date' => null,
                'complexity' => 0,
                'priority' => 1,
                'payable' => 0,
                'recurrent' => 9,
                'status' => $tasksub['status'] == false ? '0' : '1' ,
                'project_id' => $pm_project_id,
                'completed_by' => null,
                'completed_at' => null,
                'parent_id' => $pm_task_id,
                'created_at' => $tasksub['created_at'],
                'updated_at' => $tasksub['updated_at']
            );
            $__sub_task = ( new Task_Store() )->create_item($subtask);

            $boardable = array(
                'board_id' => $pm_board_id,
                'board_type' => "task_list",
                'boardable_id' => $__sub_task->id,
                'boardable_type' => "sub_task",
                'order' => "1",
                'created_by' => 0,
                'updated_by' => 0,
            );
            ( new Boardable_Store() )->create_item($boardable);

            $this->setAssignee($tasksub['assignee_id'], $__sub_task->id, $pm_project_id);
        }

    }

    public function makeBoardable($board_id, $pm_task_id){

        // created_by/updated_by: the ORM stamped the current user over any given value.
        ( new Boardable_Store() )->create_item( [
            'board_id'       => $board_id,
            'board_type'     => "task_list",
            'boardable_id'   => $pm_task_id,
            'boardable_type' => "task",
            'order'          => 1,
        ] );
        return $board_id;
    }

    public function setAssignee($user_id,$pm_task_id,$pm_project_id){
        if(array_key_exists($user_id, $this->members)){
            $assignee = array(
                'task_id' => $pm_task_id,
                'assigned_to' => $this->members[$user_id],
                'status' => '0',
                'project_id' => $pm_project_id
            );
            ( new Assignee_Store() )->create_item($assignee);
        }
    }
    /**
     * @param $username
     * @param $email
     * @return int|\WP_Error
     */
    public function getOrCreateUserId($username, $email){
        $email = sanitize_email( $email );
//        error_log('entered create user email : '.$email);
//        $hasUser = get_user_by( 'email', $email);

        $username_exists = username_exists( $username );
        $email_exists = email_exists( $email );

        if( ! $email_exists && ! $username_exists ){
            $newUser = wp_create_user( strtolower($username), wp_generate_password(10), $email);

//            wp_send_new_user_notifications($newUser);
            return $newUser;

        } else if ( $username_exists ) {
            return $username_exists;
        } else {
            return $email_exists;
        }
    }

    /**
     * migrating activecol board members to cpm project user
     * @param $members
     * @param $project_id
     */

    public function migrateProjectMembers($activecol_board_members,$pm_project_id){
        error_log('entered ACP Members');
        $activecol_board_members = $this->repairStringArray($activecol_board_members);
        foreach ($activecol_board_members as $member){
            $user_id = null;
            $user_role = array();
            if($member['email']){
                $user_id = $this->getOrCreateUserId($member['name'],$member['email']);
            } else {
                $user_id = $this->getOrCreateUserId($member['name'],$this->makeFakeEmail($member['name']));
            }

            if($user_id !== null){
                $user_role = array(
                    'user_id' => $user_id,
                    'role_id' => $this->convertRole($member['role']),
                    'project_id' => $pm_project_id,
                    'assigned_by' => '0',
                );
                ( new User_Role_Store() )->create_item($user_role);
            }
            $this->members[$member['id']] = $user_id;

        }
    }

    /**
     * @param $activecol_card_members
     * @param $pm_project_id
     * @param $pm_task_id
     */
    public function migrateCardMembers($activecol_card_members, $pm_project_id, $pm_task_id){
        error_log('entered Card Members');
        $activecol_card_members = $this->repairStringArray($activecol_card_members);
        if(count($activecol_card_members) > 0) {
            foreach ($activecol_card_members as $member) {
                $user_id = null;
                $assignee = array();
                $credentials = $this->activecol->getMemberInfo($member['id']);
                if ($credentials['email']) {
                    $user_id = $this->getOrCreateUserId($credentials['username'], $credentials['email']);
                } else {
                    $user_id = $this->getOrCreateUserId($credentials['username'], $this->makeFakeEmail($credentials['username']));
                }

                if($user_id !== null){
                    $assignee = array(
                        'task_id' => $pm_task_id,
                        'assigned_to' => $user_id,
                        'status' => '0',
                        'project_id' => $pm_project_id
                    );
                    ( new Assignee_Store() )->create_item($assignee);
                }
            }
        }

    }

    /**
     * @return string
     */
    public function makeUname($email)
    {
        $email = sanitize_email($email);
        $uname = explode("@", $email);

        return $uname[0];
    }

    /**
     * @param $activecol_card_Comments
     * @param $pm_project_id
     * @param $pm_task_id
     */
    public function migrateTaskComments($task_comments, $pm_project_id, $pm_task_id){
        error_log('entered Tasks Comments');

    foreach ($task_comments as $comment) {

                $user_id = $this->getOrCreateUserId(
                    $comment['user_name'],
                    $comment['user_email']
                );
                global $wpdb;
                $com_id = $wpdb->insert($wpdb->prefix . 'pm_comments', array(
                    'content' => $comment['content'],
                    'mentioned_users' => null,
                    'commentable_id' => $pm_task_id,
                    'commentable_type' => 'task',
                    'project_id' => $pm_project_id,
                    'created_by' => $user_id,
                    'updated_by' => $user_id
                ));
                error_log('comment_id : ' . $com_id);
            }

        }





    /**
     * @param $activecol_card_Checklists
     * @param $pm_project_id
     * @param $pm_task_id
     */
    public function migrateCardChecklists($activecol_card_Checklists,$pm_board_id, $pm_project_id, $pm_task_id){
        error_log('entered Card Comments');
        if(count($activecol_card_Checklists) > 0) {
            foreach ($activecol_card_Checklists as $checklist) {
                $list_item = $checklist['checkItems'];
                if(count($list_item) > 0) {
                    foreach ($list_item as $item){

                        $subtask = array(
                            'title' => $item['name'],
                            'description' => "",
                            'estimation' => "0",
                            'start_at' => null,
                            'due_date' => null,
                            'complexity' => 0,
                            'priority' => 1,
                            'payable' => 0,
                            'recurrent' => 9,
                            'status' => $item['state'] == 'incomplete'? '0' : '1' ,
                            'project_id' => $pm_project_id,
                            'completed_by' => null,
                            'completed_at' => null,
                            'parent_id' => $pm_task_id,
                            'created_by' => get_current_user_id(),
                            'updated_by' => get_current_user_id()
                        );
                        $__sub_task = ( new Task_Store() )->create_item($subtask);

                        $projectable = array(
                            'board_id' => $pm_board_id,
                            'board_type' => "task_list",
                            'boardable_id' => $__sub_task->id,
                            'boardable_type' => "sub_task",
                            'order' => "1",
                            'created_by' => get_current_user_id(),
                            'updated_by' => get_current_user_id(),
                        );
                        ( new Boardable_Store() )->create_item($projectable);
                    }
                }
            }
        }

    }

    public function convertRole($role){
        if($role == 'Owner'){
            return '1';
        } else {
            return '2';
        }
    }

    public function makeFakeEmail($name){
        $email = '';
        $mailuser = str_replace(' ', '', $name);
        $mailuser = preg_replace('/[^A-Za-z0-9\-]/', '', $mailuser);
        $hostname = str_replace('http', '',get_site_url());
        $hostname = str_replace('://', '', $hostname);
        if (strpos($hostname, ".")) {
            $email = 'activecollab_' . $mailuser . '@' . $hostname;
        } else {
            $email = 'activecollab_' . $mailuser . '@' . $hostname . '.com';
        }
        $email = sanitize_email( $email );
        return $email;
    }

    public function repairStringArray($stringArray){
        if(is_string ($stringArray)){
            return json_decode($stringArray, true);
        } else {
            return $stringArray;
        }
    }

}

