<?php
/**
 * Self-check: while a database update waits for the admin, the table
 * installer runs once per plugin version, not on every page load (each run
 * logged "DESCRIBE IF;" SQL errors through dbDelta).
 *
 * Run inside WordPress: wp eval-file tests/contract/tools/selfcheck-create-tables-once.php
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

$fail     = [];
$describe = 0;
$count    = function ( $query ) use ( &$describe ) {
    if ( 0 === stripos( ltrim( $query ), 'DESCRIBE' ) || 0 === stripos( ltrim( $query ), 'CREATE TABLE' ) ) {
        $describe++;
    }
    return $query;
};
$pending = function () {
    return '2.0';
};

add_filter( 'query', $count );
add_filter( 'pre_option_pm_db_version', $pending );

// Installed version is current: nothing to install again.
$describe = 0;
\WeDevs\PM\Core\Upgrades\Upgrade::create_tables();
if ( $describe ) {
    $fail[] = "installer ran {$describe} table queries with the plugin version already installed";
}

// Control: after a plugin update (older pm_version) it runs once.
$old = function () {
    return '0.0.1';
};
add_filter( 'pre_option_pm_version', $old );
$describe = 0;
\WeDevs\PM\Core\Upgrades\Upgrade::create_tables();
remove_filter( 'pre_option_pm_version', $old );

if ( ! $describe ) {
    $fail[] = 'installer did not run after a version change';
}

remove_filter( 'pre_option_pm_db_version', $pending );
remove_filter( 'query', $count );

if ( $fail ) {
    echo 'FAIL: ' . implode( "\nFAIL: ", $fail ) . "\n";
    exit( 1 );
}

echo "Create tables once self-check passed.\n";
