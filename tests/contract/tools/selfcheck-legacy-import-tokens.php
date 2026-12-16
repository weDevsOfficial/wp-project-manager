<?php
/**
 * Self-check: old Asana and ActiveCollab importer tokens, still stored as
 * global settings on sites that used them, must not reach PM_Vars.settings,
 * which every user who opens Project Manager receives.
 *
 * Run inside WordPress: wp eval-file tests/contract/tools/selfcheck-legacy-import-tokens.php
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

$store  = new \WeDevs\PM\Settings\DataStore\Settings_Store();
$keys   = [ 'asana_credentials', 'activecol_credentials' ];
$before = [];

foreach ( $keys as $key ) {
    $row            = $store->find_global( $key );
    $before[ $key ] = $row ? $row->value : null;
}

wedevs_pm_set_settings( 'asana_credentials', [ 'token' => base64_encode( 'selfcheck-asana-token' ) ] ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- the stored format.
wedevs_pm_set_settings( 'activecol_credentials', [ 'token' => 'selfcheck-activecol-token', 'url' => 'https://example.test', 'accID' => '1' ] );
\WeDevs\PM\Settings\DataStore\Settings_Store::flush();

$out  = wp_json_encode( wedevs_pm_localized_settings() );
$fail = [];

if ( false !== strpos( $out, 'selfcheck-activecol-token' ) || false !== strpos( $out, base64_encode( 'selfcheck-asana-token' ) ) ) { // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
    $fail[] = 'importer tokens are in PM_Vars.settings';
}

// Control: the rows are stored, so a pass means they were left out, not missing.
if ( ! $store->find_global( 'activecol_credentials' ) ) {
    $fail[] = 'setup did not store the importer rows';
}

foreach ( $before as $key => $value ) {
    if ( null === $value ) {
        $row = $store->find_global( $key );
        if ( $row ) {
            $store->delete( $row->get_id() );
        }
    } else {
        wedevs_pm_set_settings( $key, $value );
    }
}

if ( $fail ) {
    echo 'FAIL: ' . implode( "\nFAIL: ", $fail ) . "\n";
    exit( 1 );
}

echo "Legacy import token self-check passed.\n";
