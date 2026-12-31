<?php
/**
 * Self-check: the React app gets the same translations as PHP when a site adds
 * its own translation file (WPML String Translation, Loco Translate).
 *
 * Uses its own text domain and temporary files; the site is not changed.
 *
 * Run inside WordPress: wp eval-file tests/contract/tools/selfcheck-js-translations.php
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

$domain = 'pm-selfcheck-i18n';
$dir    = trailingslashit( get_temp_dir() ) . uniqid( 'pm-i18n-', true ) . '/';
$plugin = $dir . $domain . '-' . determine_locale() . '.mo';
$custom = $dir . 'custom.mo';
$fail   = [];

$write = function ( $file, $entries ) {
    $mo = new MO();
    $mo->set_header( 'Plural-Forms', 'nplurals=3; plural=(n==1 ? 0 : n%10>=2 && n%10<=4 && (n%100<10 || n%100>=20) ? 1 : 2);' );
    foreach ( $entries as $entry ) {
        $mo->add_entry( new Translation_Entry( $entry ) );
    }
    $mo->export_to_file( $file );

    return $mo;
};

$load = function ( ...$files ) use ( $domain ) {
    unload_textdomain( $domain );
    foreach ( $files as $file ) {
        load_textdomain( $domain, $file );
    }
};

$check = function ( $case, $expected ) use ( $domain, $dir, &$fail ) {
    $data = wedevs_pm_get_jed_locale_data( $domain, $dir )['locale_data'][ $domain ];
    unset( $data[''] );
    ksort( $data );
    ksort( $expected );
    if ( $data !== $expected ) {
        $fail[] = $case . "\n  expected " . wp_json_encode( $expected ) . "\n  got      " . wp_json_encode( $data );
    }
};

wp_mkdir_p( $dir );

$plugin_mo = $write( $plugin, [
    [ 'singular' => 'Projects', 'translations' => [ 'plugin projects' ] ],
    [ 'singular' => 'Tasks', 'translations' => [ 'plugin tasks' ] ],
    [ 'singular' => 'Open', 'context' => 'status', 'translations' => [ 'plugin open' ] ],
    [ 'singular' => '%d day', 'plural' => '%d days', 'translations' => [ 'p0', 'p1', 'p2' ] ],
    [ 'singular' => '%d hour', 'plural' => '%d hours', 'translations' => [ 'h0', 'h1', 'h2' ] ],
    [ 'singular' => '7', 'translations' => [ 'seven' ] ],
] );
$write( $custom, [
    [ 'singular' => 'Projects', 'translations' => [ 'custom projects' ] ],
    [ 'singular' => 'Only custom', 'translations' => [ 'custom only' ] ],
    [ 'singular' => 'Open', 'context' => 'status', 'translations' => [ 'custom open' ] ],
    [ 'singular' => '%d day', 'plural' => '%d days', 'translations' => [ 'c0', 'c1', 'c2' ] ],
    [ 'singular' => '%d file', 'plural' => '%d files', 'context' => 'list', 'translations' => [ 'f0', 'f1', 'f2' ] ],
] );

$bundled = [
    'Projects'     => [ 'plugin projects' ],
    'Tasks'        => [ 'plugin tasks' ],
    "status\4Open" => [ 'plugin open' ],
    '%d day'       => [ 'p0', 'p1', 'p2' ],
    '%d hour'      => [ 'h0', 'h1', 'h2' ],
    '7'            => [ 'seven' ],
];
$merged  = array_replace( $bundled, [
    'Projects'       => [ 'custom projects' ],
    'Only custom'    => [ 'custom only' ],
    "status\4Open"   => [ 'custom open' ],
    '%d day'         => [ 'c0', 'c1', 'c2' ],
    "list\4%d file"  => [ 'f0', 'f1', 'f2' ],
] );

$load();
$check( 'text domain not loaded: the plugin file is used', $bundled );

$load( $plugin );
$check( 'plugin file only', $bundled );

$load( $custom, $plugin );
$check( 'custom file loaded first, as Loco Translate and WPML do', $merged );

$filter = function ( $translation, $text, $text_domain ) use ( $domain ) {
    return $domain === $text_domain && 'Tasks' === $text ? 'filtered tasks' : $translation;
};
add_filter( 'gettext', $filter, 10, 3 );
$check( 'gettext filter', array_replace( $merged, [ 'Tasks' => [ 'filtered tasks' ] ] ) );
remove_filter( 'gettext', $filter, 10 );

// Before WordPress 6.5 the loaded translations are a MO object.
$load();
$GLOBALS['l10n'][ $domain ] = $plugin_mo; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
$check( 'WordPress before 6.5', $bundled );
unset( $GLOBALS['l10n'][ $domain ] );

$load();
wp_delete_file( $plugin );
wp_delete_file( $custom );
rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir

if ( $fail ) {
    echo 'FAIL: ' . implode( "\nFAIL: ", $fail ) . "\n";
    exit( 1 );
}

echo "JS translations self-check passed.\n";
