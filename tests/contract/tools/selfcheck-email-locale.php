<?php
/**
 * Self-check: every notification email is built in the recipient's profile
 * language, whoever acts, and people who share a language share one mail.
 * With Pro active it also checks the comment mention and the daily digest.
 *
 * Run inside WordPress: wp eval-file tests/contract/tools/selfcheck-email-locale.php
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once ABSPATH . 'wp-admin/includes/user.php';

$admins = get_users( [ 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ] );
$admin  = (int) $admins[0];
wp_set_current_user( $admin );

$mails = [];
add_filter( 'pre_wp_mail', function ( $sent, $mail ) use ( &$mails ) {
    $mails[] = $mail;
    return true;
}, PHP_INT_MAX, 2 );
add_filter( 'wedevs_pm_enable_bcc', '__return_false', PHP_INT_MAX );

// Let WordPress switch to Spanish without its language pack on the site.
$langs = new ReflectionProperty( 'WP_Locale_Switcher', 'available_languages' );
if ( PHP_VERSION_ID < 80100 ) {
    $langs->setAccessible( true );
}
$langs->setValue( $GLOBALS['wp_locale_switcher'], array_merge( $langs->getValue( $GLOBALS['wp_locale_switcher'] ), [ 'es_ES' ] ) );

// Stamp each translated string with the language it was translated in. The default
// list title is saved in the project creator's language, so it is data, not email text.
$stamp = function ( $text, $source, $domain ) {
    return 'Inbox' !== $source && in_array( $domain, [ 'wedevs-project-manager', 'pm-pro' ], true ) ? '{' . determine_locale() . '}' . $text : $text;
};

$people = [];
foreach ( [ 'es1' => 'es_ES', 'es2' => 'es_ES', 'en1' => 'en_US' ] as $key => $locale ) {
    $login = 'selfcheck-' . $key . '-' . wp_generate_password( 6, false );
    $id    = wp_insert_user( [ 'user_login' => $login, 'user_pass' => wp_generate_password(), 'user_email' => strtolower( $login ) . '@example.com', 'locale' => $locale ] );

    $people[ strtolower( $login ) . '@example.com' ] = [ 'id' => $id, 'locale' => $locale ];
}
$ids = wp_list_pluck( array_values( $people ), 'id' );

$fail = [];
$call = function ( $path, array $body = [] ) {
    $req = new WP_REST_Request( 'POST', '/pm/v2/' . $path );
    $req->set_body_params( $body );
    $res = rest_do_request( $req );

    if ( 200 !== $res->get_status() ) {
        throw new Exception( $path . ' answered ' . $res->get_status() . ' ' . wp_json_encode( $res->get_data() ) );
    }

    return $res->get_data();
};

$check = function ( $name, callable $act ) use ( &$mails, &$fail, $people, $stamp ) {
    foreach ( [ 'en_US', 'es_ES' ] as $actor ) {
        $mails    = [];
        $switched = switch_to_locale( $actor );
        add_filter( 'gettext', $stamp, 10, 3 );
        $result = $act( $actor );
        remove_filter( 'gettext', $stamp, 10 );

        if ( get_locale() !== $actor ) {
            $fail[] = "$name ($actor acts): language left on " . get_locale();
        }
        if ( $switched ) {
            restore_previous_locale();
        }

        $seen = [];
        foreach ( $mails as $mail ) {
            $to = array_intersect( (array) $mail['to'], array_keys( $people ) );

            foreach ( $to as $email ) {
                $seen[] = $email;
                preg_match_all( '/\{([a-z]{2}_[A-Z]{2})\}/', $mail['subject'], $in_subject );
                preg_match_all( '/\{([a-z]{2}_[A-Z]{2})\}/i', $mail['message'], $in_body );
                $want = $people[ $email ]['locale'];

                if ( [ $want ] !== array_values( array_unique( $in_subject[1] ) ) || [ strtolower( $want ) ] !== array_values( array_unique( array_map( 'strtolower', $in_body[1] ) ) ) ) {
                    $fail[] = "$name ($actor acts): $want recipient got subject " . $mail['subject'] . ', body languages ' . implode( ',', array_unique( $in_body[1] ) );
                }
            }
        }

        sort( $seen );
        $all = array_keys( $people );
        sort( $all );
        if ( $seen !== $all ) {
            $fail[] = "$name ($actor acts): " . count( $seen ) . ' of 3 recipients mailed once';
        }
        if ( 'daily digest' !== $name && 2 !== count( $mails ) ) {
            $fail[] = "$name ($actor acts): " . count( $mails ) . ' mails, expected one per language';
        }
    }

    return $result;
};

$project  = 0;
$projects = [];

try {
    $notify    = implode( ',', $ids );
    $assignees = array_map( function ( $id ) {
        return [ 'user_id' => $id, 'role_id' => 2 ];
    }, $ids );

    $check( 'new project', function ( $actor ) use ( $call, $assignees, &$project, &$projects ) {
        $project    = (int) $call( 'projects', [ 'title' => 'selfcheck-email-locale-' . $actor, 'assignees' => $assignees, 'notify_users' => 'true' ] )['data']['id'];
        $projects[] = $project;
    } );
    $base = 'projects/' . $project;

    $check( 'update project', function () use ( $call, $base, $assignees ) {
        $call( $base . '/update', [ 'title' => 'selfcheck-email-locale-es_ES', 'assignees' => $assignees, 'notify_users' => 'true' ] );
    } );
    $task = $check( 'new task', function () use ( $call, $base, $ids ) {
        return (int) $call( $base . '/tasks', [ 'title' => 'selfcheck task', 'assignees' => $ids, 'due_date' => gmdate( 'Y-m-d', time() + DAY_IN_SECONDS ) ] )['data']['id'];
    } );
    $check( 'update task', function ( $actor ) use ( $call, $base, $task ) {
        $call( $base . '/tasks/' . $task . '/update', [ 'title' => 'selfcheck task ' . $actor ] );
    } );
    $check( 'complete task', function ( $actor ) use ( $call, $base, $task ) {
        $call( $base . '/tasks/' . $task . '/change-status', [ 'status' => 'en_US' === $actor ? 1 : 0 ] );
    } );
    $message = $check( 'new message', function () use ( $call, $base, $notify ) {
        return (int) $call( $base . '/discussion-boards', [ 'title' => 'selfcheck message', 'description' => 'x', 'notify_users' => $notify ] )['data']['id'];
    } );
    $check( 'update message', function () use ( $call, $base, $message, $notify ) {
        $call( $base . '/discussion-boards/' . $message, [ 'title' => 'selfcheck message', 'description' => 'y', 'notify_users' => $notify ] );
    } );
    $comment = $check( 'new comment', function () use ( $call, $base, $task, $notify ) {
        return (int) $call( $base . '/comments', [ 'content' => 'x', 'commentable_type' => 'task', 'commentable_id' => $task, 'notify_users' => $notify ] )['data']['id'];
    } );
    $check( 'update comment', function ( $actor ) use ( $call, $base, $comment, $notify ) {
        $call( $base . '/comments/' . $comment, [ 'content' => 'y ' . $actor, 'notify_users' => $notify ] );
    } );

    if ( class_exists( 'WeDevs\PM_Pro\Core\Notifications\Emails\Daily_Digest' ) ) {
        $check( 'comment mention', function () use ( $call, $base, $task, $notify ) {
            $call( $base . '/comments', [ 'content' => 'x', 'commentable_type' => 'task', 'commentable_id' => $task, 'mentioned_users' => $notify ] );
        } );
        $list = (int) $call( $base . '/task-lists', [ 'title' => 'selfcheck list' ] )['data']['id'];
        $call( $base . '/tasks', [ 'title' => 'selfcheck due', 'board_id' => $list, 'assignees' => $ids, 'due_date' => gmdate( 'Y-m-d', time() + DAY_IN_SECONDS ) ] );
        $check( 'daily digest', function () {
            do_action( 'wedevs_pm_daily_digest' );
        } );
    }
} catch ( Throwable $e ) {
    $fail[] = $e->getMessage();
}

foreach ( $projects as $id ) {
    $call( 'projects/' . $id . '/delete' );
}
array_map( 'wp_delete_user', $ids );

if ( $fail ) {
    echo 'FAIL: ' . implode( "\nFAIL: ", $fail ) . "\n";
    exit( 1 );
}

echo "Email language self-check passed.\n";
