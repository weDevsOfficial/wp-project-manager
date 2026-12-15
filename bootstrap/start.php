<?php
/*
|--------------------------------------------------------------------------
| Register The Composer Auto Loader
|--------------------------------------------------------------------------
|
| Composer provides a convenient, automatically generated class loader
| for our application. We just need to utilize it! We'll require it
| into the script here so that we do not have to worry about the
| loading of any our classes "manually". Feels great to relax.
|
*/
global $wedevs_pm_pro;

require __DIR__.'/../vendor/autoload.php';


wedevs_pm_load_libs();
wedevs_pm_user_tracking();
wedevs_pm_view();
wedevs_pm_load_routes();
wedevs_pm_register_routes();

// Project Manager meta capabilities (pm_view_project, pm_edit_task, ...).
\WeDevs\PM\Core\Caps::register();
\WeDevs\PM\REST\Manager::register();
wedevs_pm_clean_svg();
add_action( 'init', [ 'WeDevs\PM\Core\File_System\File_System', 'make_uploads_private' ] );

( new \WeDevs\PM\Google_Workspace\Loader() )->boot();
new WeDevs\PM\Kanban\Kanban();

do_action( 'wedevs_pm_loaded' );

add_action('init', 'wedevs_pm_init_tracker');
