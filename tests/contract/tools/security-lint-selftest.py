#!/usr/bin/env python3
"""Self-test for security-lint.py: one bad and one good snippet per rule.
The bad one must raise its class, the good one must not.

    python3 tests/contract/tools/security-lint-selftest.py
"""

import importlib.util
import os
import shutil
import sys
import tempfile

sys.dont_write_bytecode = True  # no __pycache__ next to the tools
HERE = os.path.dirname(os.path.abspath(__file__))
spec = importlib.util.spec_from_file_location('security_lint', os.path.join(HERE, 'security-lint.py'))
lint = importlib.util.module_from_spec(spec)
spec.loader.exec_module(lint)

P = '<?php\n'

# class -> (path of the bad file, bad source, path of the good file, good source)
CASES = {
    'ROUTE_NO_PERMISSION': (
        'src/R1/bad.php', P + "register_rest_route( 'pm/v2', '/x', [ 'methods' => 'GET', 'callback' => 'pm_cb' ] );",
        'src/R1/good.php', P + "register_rest_route( 'pm/v2', '/x', [ 'methods' => 'GET', 'callback' => 'pm_cb', 'permission_callback' => 'pm_can' ] );",
    ),
    'ROUTE_PUBLIC_CALLBACK': (
        'src/R2/bad.php', P + "register_rest_route( 'pm/v2', '/x', [ 'callback' => 'pm_cb', 'permission_callback' => '__return_true' ] );\n"
                              "register_rest_route( 'pm/v2', '/y', [ 'callback' => 'pm_cb', 'permission_callback' => function () { return true; } ] );",
        'src/R2/good.php', P + "register_rest_route( 'pm/v2', '/x', [ 'callback' => 'pm_cb', 'permission_callback' => [ $this, 'check' ] ] );",
    ),
    'ROUTE_PUBLIC_ACCESS': (
        'src/R3/bad.php', P + "class A { function register_routes() { $this->route( 'POST', 'projects/{project_id}/tasks', 'store', [ Public_Access::class ] ); } }",
        'src/R3/good.php', P + "class B { function register_routes() { $this->route( 'POST', 'integrations/{project_id}', 'index', [ Public_Access::class ] ); } }",
    ),
    'SQLI': (
        'src/S1/bad.php', P + """class Store_A {
    function by( $where ) { global $wpdb; return $wpdb->get_results( "SELECT * FROM t WHERE {$where}" ); }
}
function pm_bad_list( WP_REST_Request $request ) {
    global $wpdb;
    $status = $request->get_param( 'status' );
    ( new Store_A() )->by( $request->get_param( 'w' ) );
    $col = $request->get_param( 'orderby' );
    $wpdb->get_results( "SELECT * FROM t ORDER BY " . esc_sql( $col ) );
    $op = $request->get_param( 'completed_at_operator' );
    $wpdb->get_results( $wpdb->prepare( "SELECT * FROM t WHERE completed_at {$op} %s", '2020-01-01' ) );
    return $wpdb->get_results( "SELECT * FROM {$wpdb->prefix}pm_tasks WHERE status = $status" );
}""",
        'src/S1/good.php', P + """function pm_good_list( WP_REST_Request $request ) {
    global $wpdb;
    $table  = esc_sql( $wpdb->prefix . 'pm_tasks' );
    $ids    = implode( ',', array_map( 'absint', (array) $request->get_param( 'ids' ) ) );
    $order  = in_array( $request->get_param( 'order' ), [ 'id', 'title' ], true ) ? $request->get_param( 'order' ) : 'id';
    $wpdb->get_results( "SELECT * FROM {$table} WHERE id IN ({$ids}) ORDER BY {$order}" );
    return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE status = %d", $request->get_param( 'status' ) ) );
}""",
    ),
    'SQLI_RAW': (
        'src/S2/bad.php', P + "function pm_raw_bad( $request ) { $title = $request->get_param( 't' ); return Task::whereRaw( \"title = '$title'\" )->get(); }",
        'src/S2/good.php', P + "function pm_raw_good( $request ) { $title = $request->get_param( 't' ); return Task::whereRaw( 'title = ?', [ $title ] )->get(); }",
    ),
    'OBJECT_INJECTION': (
        'src/O1/bad.php', P + "function pm_oi_bad( $row ) { return maybe_unserialize( $row->meta_value ); }",
        'src/O1/good.php', P + "function pm_oi_good( $row ) { return [ wedevs_pm_safe_unserialize( $row->meta_value ), @unserialize( $row->v, [ 'allowed_classes' => false ] ) ]; }",
    ),
    'DYNAMIC_CALL': (
        'src/D1/bad.php', P + """function pm_dyn_bad( WP_REST_Request $request ) {
    $fn = $request->get_param( 'fn' );
    $fn( 1 );
    call_user_func( $_GET['cb'] );
    $method = $request->get_param( 'm' );
    return $this->$method();
}
function pm_dyn_rule( $value, $fn ) { $parts = explode( ':', $fn ); $name = trim( $parts[0] ); return $name( $value ); }""",
        'src/D1/good.php', P + """function pm_dyn_good( WP_REST_Request $request ) {
    $map = [ 'upper' => 'strtoupper' ];
    $key = $request->get_param( 'case' );
    if ( isset( $map[ $key ] ) ) {
        $fn = $map[ $key ];
        $fn( 'x' );
    }
    return call_user_func( [ $this, 'show' ], $request );
}
function pm_dyn_rule_ok( $value, $fn ) { $name = trim( $fn ); if ( ! in_array( $name, [ 'absint' ], true ) ) { return $value; } return $name( $value ); }""",
    ),
    'SECRET_EXPOSURE': (
        'src/E1/bad.php', P + "function pm_sec_bad( $user ) { return [ 'hash' => $user->user_pass ]; }",
        'src/E1/good.php', P + "function pm_sec_good( $user ) { unset( $user->user_pass ); wp_insert_user( [ 'user_pass' => wp_generate_password() ] ); return $user->ID; }",
    ),
    'USER_OBJECT_EXPOSURE': (
        'src/E2/bad.php', P + "function pm_user_bad( WP_REST_Request $request ) { $user = get_user_by( 'id', 1 ); return [ 'user' => $user ]; }",
        'src/E2/good.php', P + "function pm_user_good( WP_REST_Request $request ) { $user = get_user_by( 'id', 1 ); return [ 'user' => User_Response::item( $user ), 'id' => wp_get_current_user()->ID ]; }",
    ),
    'SSL_VERIFY_OFF': (
        'src/E3/bad.php', P + "wp_remote_get( 'https://api.example.test', [ 'sslverify' => false ] );",
        'src/E3/good.php', P + "wp_remote_get( 'https://api.example.test', [ 'sslverify' => true, 'timeout' => 10 ] );",
    ),
    'OPTION_UPDATE': (
        'src/P1/bad.php', P + "function pm_opt_bad( $request ) { update_option( $request->get_param( 'key' ), $request->get_param( 'value' ) ); }",
        'src/P1/good.php', P + "function pm_opt_good( $request ) { update_option( 'pm_git_' . absint( $request->get_param( 'id' ) ), 1 ); update_option( 'pm_settings', [] ); }",
    ),
    'FILE_PATH': (
        'src/F1/bad.php', P + "function pm_file_bad( $request ) { $name = $request->get_param( 'file' ); unlink( WP_CONTENT_DIR . '/' . $name ); }",
        'src/F1/good.php', P + "function pm_file_good( $request ) { unlink( get_attached_file( absint( $request->get_param( 'id' ) ) ) ); $h = fopen( 'php://output', 'w' ); }",
    ),
    'FILE_STORE': (
        'src/F2/bad.php', P + "function pm_store_bad( $file ) { return wp_handle_upload( $file, [ 'test_form' => false ] ); }",
        'src/F2/good.php', P + "function pm_store_good( $file ) { return File_System::upload( $file, $error, true ); }",
    ),
    'XSS_REACT': (
        'views/assets/src/Bad.jsx', "export const Bad = ({ c }) => <div dangerouslySetInnerHTML={{ __html: c.content }} />\n",
        'views/assets/src/Good.jsx', "export const Good = ({ c }) => <div dangerouslySetInnerHTML={{ __html: sanitizeHtml(c.content) }} />\n",
    ),
    'XSS_PHP_VIEW': (
        'views/emails/bad.php', "<h2><?php echo $title; ?></h2>\n",
        'views/emails/good.php', "<?php $count = (int) $n; ?><h2><?php echo esc_html( $title ); ?> <?php echo $count; ?> <?php echo $x ? 'a' : 'b'; ?></h2>\n",
    ),
    'CSRF_HANDLER': (
        'src/C1/bad.php', P + "add_action( 'wp_ajax_pm_bad', 'pm_csrf_bad' );\nfunction pm_csrf_bad() { update_option( 'pm_x', 1 ); }",
        'src/C1/good.php', P + "add_action( 'wp_ajax_pm_good', 'pm_csrf_good' );\nfunction pm_csrf_good() { check_ajax_referer( 'pm_good' ); if ( ! current_user_can( 'manage_options' ) ) { return; } update_option( 'pm_x', 1 ); }",
    ),
    'CI_SCRIPT_INJECTION': (
        '.github/workflows/bad.yml', "jobs:\n  a:\n    steps:\n      - run: |\n          git checkout ${{ github.event.inputs.ref }}\n      - run: echo ${{ inputs.name }}\n",
        '.github/workflows/good.yml', "jobs:\n  a:\n    steps:\n      - env:\n          REF: ${{ github.event.inputs.ref }}\n        run: |\n          git checkout \"$REF\"\n",
    ),
    'CSV_INJECTION': (
        'src/V1/bad.php', P + "function pm_csv_bad( $h, $row ) { fputcsv( $h, $row ); }",
        'src/V1/good.php', P + "function pm_csv_good( $h, $row ) { wedevs_pm_pro_fputcsv( $h, $row ); }",
    ),
}


def main():
    root = tempfile.mkdtemp(prefix='pm-security-lint-')
    try:
        open(os.path.join(root, 'cpm.php'), 'w').write(P)
        for bad_path, bad, good_path, good in CASES.values():
            for rel, src in ((bad_path, bad), (good_path, good)):
                path = os.path.join(root, rel)
                os.makedirs(os.path.dirname(path), exist_ok=True)
                open(path, 'w').write(src)
        cwd = os.getcwd()
        os.chdir(root)
        try:
            findings = lint.scan(['.'])
        finally:
            os.chdir(cwd)
        by_file = {}
        for x in findings:
            by_file.setdefault(x['key'].split(':', 1)[1], set()).add(x['class'])
        failed = 0
        for cls, (bad_path, _, good_path, _) in sorted(CASES.items()):
            if cls not in by_file.get(bad_path, set()):
                print('FAIL %s: not raised on %s' % (cls, bad_path))
                failed += 1
            if by_file.get(good_path):
                print('FAIL %s: %s raised on %s' % (cls, sorted(by_file[good_path]), good_path))
                failed += 1
        missing = set(lint.MSG) - set(CASES)
        if missing:
            print('FAIL no self-test for: %s' % ', '.join(sorted(missing)))
            failed += 1
        print('security-lint self-test: %d rules, %d failures' % (len(CASES), failed))
        return 1 if failed else 0
    finally:
        shutil.rmtree(root)


if __name__ == '__main__':
    sys.exit(main())
