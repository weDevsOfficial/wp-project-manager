<?php
/**
 * Self-check: an .svg upload whose root element is not <svg> is refused
 * (ext/type false), not a crash; a real SVG still passes.
 *
 * Run inside WordPress: wp eval-file tests/contract/tools/selfcheck-svg-root.php
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

$fail  = [];
$cases = [
    'xml root'    => [ '<?xml version="1.0"?><foo><bar/></foo>', false ],
    'html root'   => [ '<html><body><svg></svg></body></html>', false ],
    'script root' => [ '<script>alert(1)</script>', false ],
    'real svg'    => [ '<svg xmlns="http://www.w3.org/2000/svg"><rect width="1" height="1"/></svg>', 'svg' ],
];

foreach ( $cases as $name => $case ) {
    $file = wp_tempnam( 'selfcheck.svg' );
    file_put_contents( $file, $case[0] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents

    try {
        $result = wp_check_filetype_and_ext( $file, 'selfcheck.svg', [ 'svg' => 'image/svg+xml' ] );

        if ( $case[1] !== $result['ext'] ) {
            $fail[] = $name . ': ext ' . var_export( $result['ext'], true ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export
        }
    } catch ( Throwable $e ) {
        $fail[] = $name . ': ' . get_class( $e ) . ' ' . $e->getMessage();
    }

    wp_delete_file( $file );
}

if ( $fail ) {
    echo 'FAIL: ' . implode( "\nFAIL: ", $fail ) . "\n";
    exit( 1 );
}

echo "SVG root self-check passed.\n";
