<?php
$wedevs_pm_view_path = dirname (__FILE__) . '/../views/';

return [
    'pm-pro-styles' => [
        'id'         => 'pm-pro-styles',
        'url'        => plugin_dir_url( dirname( __FILE__ ) ) . 'core/Pro/assets/pro-styles.css',
        'dependency' => false,
        'path'       => dirname (__FILE__) . '/../core/Pro/assets/pro-styles.css',
    ],
    'pm-style' => [
        'id'         => 'pm-style',
        'url'        => plugin_dir_url( dirname( __FILE__ ) ) . 'views/assets/dist/pm.css',
        'path'       => $wedevs_pm_view_path . '/assets/dist/pm.css',
        'dependency' => [],
    ],
];
