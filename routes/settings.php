<?php

use WeDevs\PM\Core\Router\Router;

$wedevs_pm_router    = Router::singleton();
$wedevs_pm_authentic = 'WeDevs\PM\Core\Permissions\Authentic';












$wedevs_pm_router->get( 'settings/ai', 'WeDevs/PM/Settings/Controllers/AI_Settings_Controller@index' )
    ->permission( [ $wedevs_pm_authentic ] );

$wedevs_pm_router->post( 'settings/ai', 'WeDevs/PM/Settings/Controllers/AI_Settings_Controller@store' )
    ->permission( ['WeDevs\PM\Core\Permissions\Settings_Page_Access'] );

$wedevs_pm_router->post( 'settings/ai/test-connection', 'WeDevs/PM/Settings/Controllers/AI_Settings_Controller@test_connection' )
    ->permission( ['WeDevs\PM\Core\Permissions\Settings_Page_Access'] );

