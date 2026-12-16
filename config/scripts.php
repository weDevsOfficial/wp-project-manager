<?php

global $wp_version;
$wedevs_pm_view_path = dirname (__FILE__) . '/../views/';

$wedevs_pm_scripts = [

    'pm-config' => [
        'id'         => 'pm-config',
        'url'        => plugin_dir_url( dirname( __FILE__ ) ) . 'views/assets/vendor/bootstrap.js',
        'path'       => $wedevs_pm_view_path . '/assets/vendor/bootstrap.js',
        'dependency' => ['jquery'],
        'in_footer'  => true
    ],

    'pm' => [
        'id'         => 'pm-scripts',
        'url'        => plugin_dir_url( dirname( __FILE__ ) ) . 'views/assets/dist/pm.js',
        'path'       => $wedevs_pm_view_path . '/assets/dist/pm.js',
        'dependency' => array_merge(
            ['jquery', 'pm-config'],
            file_exists( plugin_dir_path( dirname( __FILE__ ) ) . 'views/assets/dist/pm.asset.php' )
                ? ( require plugin_dir_path( dirname( __FILE__ ) ) . 'views/assets/dist/pm.asset.php' )['dependencies']
                : ['wp-element']
        ),
        'in_footer'  => true
    ],

    'pm-headway' => [
        'id'         => 'pm-headway',
        'url'        => plugin_dir_url( dirname( __FILE__ ) ) . 'views/assets/vendor/headway/headway.js',
        'path'       => $wedevs_pm_view_path . '/assets/vendor/headway/headway.js',
        'dependency' => ['jquery'],
        'in_footer'  => true
    ]
];

//if ( ( version_compare( $wp_version, '5.0', '<' ) ) || ! is_admin() ) {
    $wedevs_pm_hooks = [
	    'pm-hooks' => [
			'id'         => 'pm-hooks',
			'url'        => plugin_dir_url( dirname( __FILE__ ) ) . 'views/assets/vendor/wp-hooks/pm-hooks.js',
			'path'       => $wedevs_pm_view_path . '/assets/vendor/wp-hooks/pm-hooks.js',
			'dependency' => [],
			'in_footer'  => true
		]
	];

	$wedevs_pm_scripts = array_merge( $wedevs_pm_scripts, $wedevs_pm_hooks );
//}

return $wedevs_pm_scripts;



