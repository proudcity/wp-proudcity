<?php
/**
 * Plugin Name: Proud Admin Grant Log
 * Description: Writes one structured JSON log line whenever a user gains administrator or a
 *              dangerous capability, a stored role gains one, or the registration backdoor
 *              opens. Customers are never administrators or role editors on ProudCity
 *              sites, so every such event is either staff or a compromise; Cloud
 *              Monitoring pages on the lines (see proudcity-kubernetes/wp-alerts/). See
 *              pc-dev-issues#526.
 *
 *              Observer only: nothing here blocks, filters or changes the action, every
 *              callback swallows any Throwable (and best-effort logs
 *              pc_admin_grant_log_error), and no password, request value or $userdata is
 *              ever logged (query parameter NAMES only).
 *
 *              Events (one line of pure JSON each, written raw to STDOUT so GKE's logging
 *              agent turns it into jsonPayload under logName .../logs/stdout; PHP's own
 *              error_log and warnings share stderr and can be made to print JSON, so
 *              stderr is never trusted):
 *                pc_admin_granted           `kind` administrator_role (the user became
 *                                           administrator: the capabilities meta now has an
 *                                           `administrator` KEY, whatever its value, which is
 *                                           how core grants the role) or user_caps_gained
 *                                           (`caps_gained` lists dangerous caps the user now
 *                                           has directly or through a role they did not have
 *                                           before). `hook` says which hook saw it first.
 *                                           Caps the stock editor role holds (unfiltered_html)
 *                                           don't count when gained through a role.
 *                pc_admin_registration_risk `kind` default_role_administrator,
 *                                           default_role_changed (any default_role other than
 *                                           subscriber) or users_can_register_on; `option`,
 *                                           `old_value` (updates only), `new_value`.
 *                pc_role_caps_changed       the `<prefix>user_roles` option: `kind`
 *                                           role_caps_gained, role_created (only caps the old
 *                                           editor role did not hold), roles_option_added
 *                                           (outside installs) or roles_option_deleted;
 *                                           `role` the slug, `caps_gained` cap NAMES.
 *                                           Removals never log. `edit_files` is not listed:
 *                                           DISALLOW_FILE_EDIT is true fleet-wide and fleet
 *                                           editors hold it.
 *                pc_admin_grant_log_error   a callback here threw; `where` says which.
 *              All but the last carry app, host, blog_id, actor_id/actor_login, context
 *              (cli|cron|rest|ajax|xmlrpc|web), ip, peer (the connecting address before
 *              trust-proxy-client-ip.php rewrote REMOTE_ADDR), method, path, qkeys, wp_cli,
 *              origin.
 *
 *              Where it writes: web requests use php://stdout. WP-CLI and the cron runner
 *              run through `kubectl exec`, whose stdout goes back to the kubectl client and
 *              never reaches the container log, so the CLI appends to /proc/1/fd/1 (Apache's
 *              stdout, PID 1) through an `sh -c 'cat >> /proc/1/fd/1'` relay (PHP can't
 *              open that magic symlink itself: it resolves to /proc/1/fd/pipe:[N] and
 *              fails) and falls back to php://stdout.
 *
 *              An mu-plugin on purpose: it can't be deactivated from wp-admin by someone
 *              holding a fresh admin account, and it is loaded before regular plugins.
 *              Raw $wpdb writes bypass every hook; that needs an administrator-count sweep.
 * Author:      ProudCity
 * Version:     1.1.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Test seam for the output. Pass a callable to capture lines instead of writing them,
 * false to clear it, nothing to read it.
 *
 * @param callable|false|null $set Sink to install, false to remove, null to read.
 *
 * @return callable|null
 */
function proud_admin_grant_sink( $set = null ) {
	static $sink = null;

	if ( false === $set ) {
		$sink = null;
	} elseif ( null !== $set ) {
		$sink = $set;
	}

	return $sink;
}

/**
 * Per-request dedupe: returns true the first time a key is seen, false after that.
 * $reset (tests) forgets everything; $forget clears one key (a demotion, so a later
 * promotion in the same long-running process logs again).
 *
 * @param string $key    Dedupe key.
 * @param bool   $reset  Clear the list.
 * @param bool   $forget Clear only $key.
 *
 * @return bool
 */
function proud_admin_grant_first( $key, $reset = false, $forget = false ) {
	static $seen = array();

	if ( $reset ) {
		$seen = array();
		return true;
	}

	if ( $forget ) {
		unset( $seen[ $key ] );
		return true;
	}

	if ( isset( $seen[ $key ] ) ) {
		return false;
	}

	$seen[ $key ] = true;

	return true;
}

/**
 * Remembers each user's capability state from before a capabilities meta write.
 *
 * @param int        $user_id User ID.
 * @param array|null $set     State from proud_admin_grant_user_state(), or null to read.
 *
 * @return array
 */
function proud_admin_grant_prev( $user_id, $set = null ) {
	static $prev = array();

	if ( null !== $set ) {
		$prev[ (int) $user_id ] = $set;
	}

	return isset( $prev[ (int) $user_id ] ) ? $prev[ (int) $user_id ] : array(
		'admin' => false,
		'caps'  => array(),
	);
}

/**
 * Capabilities that must never be gained unnoticed.
 *
 * @return string[]
 */
function proud_admin_grant_dangerous_caps() {
	return array(
		'manage_options',
		'activate_plugins',
		'install_plugins',
		'edit_plugins',
		'delete_plugins',
		'update_plugins',
		'edit_users',
		'create_users',
		'promote_users',
		'delete_users',
		'unfiltered_html',
		'unfiltered_upload',
		'edit_themes',
		'install_themes',
		'update_core',
		'import',
		'export',
	);
}

/**
 * Dangerous caps the stock editor role holds; gaining them through a role isn't news.
 *
 * @return string[]
 */
function proud_admin_grant_editor_baseline() {
	return array( 'unfiltered_html' );
}

/**
 * Whether a capabilities array makes the user an administrator. Core's
 * WP_User::get_role_caps() takes every key that is a role regardless of its value, so
 * 'administrator' => false still grants the role; match that with a key test.
 *
 * @param mixed $caps Value of the capabilities user meta.
 *
 * @return bool
 */
function proud_admin_grant_caps_have_admin( $caps ) {
	return is_array( $caps ) && array_key_exists( 'administrator', $caps );
}

/**
 * Names of the capabilities a stored role definition grants (value true).
 *
 * @param mixed $role One entry of the user_roles option.
 *
 * @return string[]
 */
function proud_admin_grant_role_caps( $role ) {
	if ( ! is_array( $role ) || ! isset( $role['capabilities'] ) || ! is_array( $role['capabilities'] ) ) {
		return array();
	}

	return array_map( 'strval', array_keys( array_filter( $role['capabilities'] ) ) );
}

/**
 * The stored role definitions (slug => array( 'name', 'capabilities' )).
 *
 * @return array
 */
function proud_admin_grant_roles_map() {
	if ( ! function_exists( 'wp_roles' ) ) {
		return array();
	}

	$roles = wp_roles();

	return ( is_object( $roles ) && isset( $roles->roles ) && is_array( $roles->roles ) ) ? $roles->roles : array();
}

/**
 * Dangerous caps a role grants, minus the stock-editor baseline. Pure.
 *
 * @param string $slug Role slug.
 * @param array  $map  Roles map.
 *
 * @return string[]
 */
function proud_admin_grant_role_danger( $slug, array $map ) {
	if ( ! isset( $map[ $slug ] ) ) {
		return array();
	}

	return array_values( array_diff( array_intersect( proud_admin_grant_role_caps( $map[ $slug ] ), proud_admin_grant_dangerous_caps() ), proud_admin_grant_editor_baseline() ) );
}

/**
 * Effective state of a capabilities array: whether it makes an administrator, and the
 * dangerous caps held directly (truthy value) or through any key that is a stored role
 * (key test, like core; stock-editor baseline excluded). Pure.
 *
 * @param mixed $caps Capabilities meta value.
 * @param array $map  Roles map.
 *
 * @return array array( 'admin' => bool, 'caps' => string[] ).
 */
function proud_admin_grant_user_state( $caps, array $map ) {
	$caps   = is_array( $caps ) ? $caps : array();
	$danger = proud_admin_grant_dangerous_caps();
	$set    = array();

	foreach ( $caps as $key => $value ) {
		$key = (string) $key;

		if ( array_key_exists( $key, $map ) ) {
			if ( 'administrator' !== $key ) {
				$set = array_merge( $set, proud_admin_grant_role_danger( $key, $map ) );
			}
		} elseif ( $value && in_array( $key, $danger, true ) ) {
			$set[] = $key;
		}
	}

	return array(
		'admin' => proud_admin_grant_caps_have_admin( $caps ),
		'caps'  => array_values( array_unique( $set ) ),
	);
}

/**
 * Log-safe string: cast, truncated first, then invalid UTF-8 stripped (so a cut can't
 * leave a broken sequence behind). The JSON encoder does the quoting and escaping.
 *
 * @param mixed $value Any value.
 * @param int   $max   Maximum length in bytes.
 *
 * @return string
 */
function proud_admin_grant_clean( $value, $max ) {
	$value = is_scalar( $value ) ? (string) $value : '';
	$value = substr( $value, 0, $max );

	return (string) wp_check_invalid_utf8( $value, true );
}

/**
 * Comma-separated list of array key NAMES (never values), capped by count and length.
 *
 * @param array $arr $_GET.
 *
 * @return string
 */
function proud_admin_grant_names( array $arr ) {
	$out   = '';
	$count = 0;
	$keys  = array_keys( $arr );

	foreach ( $keys as $key ) {
		$name = substr( preg_replace( '/[^A-Za-z0-9_.\-\[\]]/', '', (string) $key ), 0, 40 );
		$name = '' === $name ? '?' : $name;
		$next = '' === $out ? $name : $out . ',' . $name;

		if ( $count >= 25 || strlen( $next ) > 150 ) {
			break;
		}

		$out = $next;
		++$count;
	}

	if ( count( $keys ) > $count ) {
		$out .= '+' . ( count( $keys ) - $count );
	}

	return '' === $out ? 'none' : $out;
}

/**
 * Maps request-type flags to the `context` value. Order matters: WP-CLI first.
 *
 * @param array $flags Booleans keyed cli, cron, rest, ajax, xmlrpc.
 *
 * @return string
 */
function proud_admin_grant_context_from( array $flags ) {
	foreach ( array( 'cli', 'cron', 'rest', 'ajax', 'xmlrpc' ) as $name ) {
		if ( ! empty( $flags[ $name ] ) ) {
			return $name;
		}
	}

	return 'web';
}

/**
 * The first frame under wp-content/ that isn't this file, relative to wp-content/ with
 * its line number, or 'core'. Frames come from DEBUG_BACKTRACE_IGNORE_ARGS so no
 * argument (a password) is ever present.
 *
 * @param array|null $frames Backtrace frames; null reads the live backtrace.
 *
 * @return string
 */
function proud_admin_grant_origin( $frames = null ) {
	if ( null === $frames ) {
		$frames = debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 30 ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace
	}

	foreach ( $frames as $frame ) {
		if ( ! isset( $frame['file'] ) || ! is_string( $frame['file'] ) || __FILE__ === $frame['file'] ) {
			continue;
		}

		$pos = strpos( $frame['file'], '/wp-content/' );

		if ( false === $pos ) {
			continue;
		}

		$line = isset( $frame['line'] ) ? (int) $frame['line'] : 0;

		return substr( substr( $frame['file'], $pos + strlen( '/wp-content/' ) ), 0, 180 ) . ':' . $line;
	}

	return 'core';
}

/**
 * Gathers everything about the current request. Impure; the formatter below isn't.
 *
 * @return array
 */
function proud_admin_grant_env() {
	$home = function_exists( 'home_url' ) ? home_url() : '';
	$host = is_string( $home ) ? parse_url( $home, PHP_URL_HOST ) : null;
	$cli  = defined( 'WP_CLI' ) && WP_CLI;
	$uid  = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
	$user = ( $uid > 0 && function_exists( 'get_userdata' ) ) ? get_userdata( $uid ) : false;

	return array(
		'app'         => defined( 'APP' ) ? APP : '',
		'host'        => is_string( $host ) ? $host : '',
		'blog_id'     => function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 1,
		'actor_id'    => $uid,
		'actor_login' => ( $user && isset( $user->user_login ) ) ? $user->user_login : 'none',
		'context'     => proud_admin_grant_context_from(
			array(
				'cli'    => $cli,
				'cron'   => function_exists( 'wp_doing_cron' ) && wp_doing_cron(),
				'rest'   => defined( 'REST_REQUEST' ) && REST_REQUEST,
				'ajax'   => function_exists( 'wp_doing_ajax' ) && wp_doing_ajax(),
				'xmlrpc' => defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST,
			)
		),
		'wp_cli'      => $cli,
		'server'      => is_array( $_SERVER ) ? $_SERVER : array(), // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		'get'         => is_array( $_GET ) ? $_GET : array(), // phpcs:ignore WordPress.Security.NonceVerification
		'origin'      => proud_admin_grant_origin(),
	);
}

/**
 * Builds the one-line JSON log entry. `event` is a literal from this file, never input;
 * every other string is cleaned and capped, then wp_json_encode() escapes newlines,
 * quotes and every control character, so no value can start a second line or forge a
 * field. If encoding fails, a fixed fallback line with only safe fields is returned.
 *
 * @param string $event   pc_admin_granted or pc_admin_registration_risk.
 * @param string $message Human summary (literal).
 * @param array  $extra   Event-specific fields (user_*, hook, old_roles, kind, ...).
 * @param array  $env     See proud_admin_grant_env().
 *
 * @return string Without a trailing newline.
 */
function proud_admin_grant_format( $event, $message, array $extra, array $env ) {
	$server = isset( $env['server'] ) && is_array( $env['server'] ) ? $env['server'] : array();
	$get    = isset( $env['get'] ) && is_array( $env['get'] ) ? $env['get'] : array();
	$caps   = array(
		'user_login' => 60,
		'user_email' => 100,
		'hook'       => 40,
		'kind'       => 40,
		'option'     => 40,
		'old_value'  => 60,
		'new_value'  => 60,
	);

	$fields = array(
		'severity' => 'WARNING',
		'event'    => $event,
		'message'  => $message,
		'app'      => proud_admin_grant_clean( isset( $env['app'] ) ? $env['app'] : '', 80 ),
		'host'     => proud_admin_grant_clean( isset( $env['host'] ) ? $env['host'] : '', 100 ),
		'blog_id'  => isset( $env['blog_id'] ) ? (int) $env['blog_id'] : 1,
	);

	foreach ( $extra as $key => $value ) {
		if ( is_int( $value ) ) {
			$fields[ $key ] = $value;
		} elseif ( is_array( $value ) ) {
			$fields[ $key ] = array_map(
				function ( $item ) {
					return proud_admin_grant_clean( $item, 40 );
				},
				array_slice( array_values( $value ), 0, "caps_gained" === $key ? 25 : 10 )
			);
		} else {
			$fields[ $key ] = proud_admin_grant_clean( $value, isset( $caps[ $key ] ) ? $caps[ $key ] : 60 );
		}
	}

	$ip = isset( $server['REMOTE_ADDR'] ) && is_string( $server['REMOTE_ADDR'] ) && false !== filter_var( $server['REMOTE_ADDR'], FILTER_VALIDATE_IP ) ? $server['REMOTE_ADDR'] : 'unknown';

	$uri  = isset( $server['REQUEST_URI'] ) && is_string( $server['REQUEST_URI'] ) ? $server['REQUEST_URI'] : '';
	$path = explode( '#', explode( '?', $uri, 2 )[0], 2 )[0];

	$fields['actor_id']    = isset( $env['actor_id'] ) ? (int) $env['actor_id'] : 0;
	$fields['actor_login'] = proud_admin_grant_clean( isset( $env['actor_login'] ) ? $env['actor_login'] : 'none', 60 );
	$fields['context']     = proud_admin_grant_clean( isset( $env['context'] ) ? $env['context'] : 'web', 10 );
	$fields['ip']          = $ip;
	$peer                  = isset( $server['PROUD_PEER_ADDR'] ) && is_string( $server['PROUD_PEER_ADDR'] ) && false !== filter_var( $server['PROUD_PEER_ADDR'], FILTER_VALIDATE_IP ) ? $server['PROUD_PEER_ADDR'] : $ip;
	$fields['peer']        = $peer;
	$fields['method']      = proud_admin_grant_clean( isset( $server['REQUEST_METHOD'] ) ? $server['REQUEST_METHOD'] : '', 10 );
	$fields['path']        = proud_admin_grant_clean( '' === $path ? '/' : $path, 200 );
	$fields['qkeys']       = proud_admin_grant_names( $get );
	$fields['wp_cli']      = ! empty( $env['wp_cli'] );
	$fields['origin']      = proud_admin_grant_clean( isset( $env['origin'] ) ? $env['origin'] : 'core', 200 );

	$line = wp_json_encode( $fields, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE );

	if ( is_string( $line ) && '' !== $line ) {
		return $line;
	}

	return sprintf(
		'{"severity":"WARNING","event":"%s","app":"%s","user_id":%d,"hook":"%s"}',
		$event,
		preg_replace( '/[^A-Za-z0-9._\-]/', '', isset( $env['app'] ) ? (string) $env['app'] : '' ),
		isset( $extra['user_id'] ) ? (int) $extra['user_id'] : 0,
		preg_replace( '/[^A-Za-z0-9_]/', '', isset( $extra['hook'] ) ? (string) $extra['hook'] : '' )
	);
}

/**
 * Appends a line to PID 1's stdout through a tiny `sh` relay. PHP can't open
 * /proc/1/fd/1 itself: its path resolution expands the magic symlink to the literal
 * `/proc/1/fd/pipe:[NNN]` and fails with ENOENT, while the shell opens it fine. The
 * command is an array (no shell parsing of anything we pass) and the line only travels
 * over the child's stdin.
 *
 * @param string $line  Log line without trailing newline.
 * @param array  $relay Command and arguments (overridable for tests).
 *
 * @return bool True when the relay ran and exited 0.
 */
function proud_admin_grant_relay( $line, array $relay = array( '/bin/sh', '-c', 'cat >> /proc/1/fd/1' ) ) {
	if ( ! function_exists( 'proc_open' ) ) {
		return false;
	}

	$pipes = array();
	$proc  = @proc_open( // phpcs:ignore WordPress.PHP.NoSilencedErrors
		$relay,
		array(
			0 => array( 'pipe', 'r' ),
			1 => array( 'pipe', 'w' ),
			2 => array( 'pipe', 'w' ),
		),
		$pipes
	);

	if ( ! is_resource( $proc ) ) {
		return false;
	}

	if ( isset( $pipes[0] ) && is_resource( $pipes[0] ) ) {
		@fwrite( $pipes[0], $line . "\n" ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
		fclose( $pipes[0] ); // phpcs:ignore WordPress.WP.AlternativeFunctions
	}

	// Pipes rather than 'file' => /dev/null: a 'file' descriptor spec fails (EBADF) when the
	// parent's stdin is closed or odd, as under PHPUnit. The child writes nothing we need.
	foreach ( array( 1, 2 ) as $i ) {
		if ( isset( $pipes[ $i ] ) && is_resource( $pipes[ $i ] ) ) {
			fclose( $pipes[ $i ] ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		}
	}

	return 0 === proc_close( $proc );
}

/**
 * Writes one line to stdout. CLI: the sh relay into PID 1's stdout (what the container
 * log collects), falling back to php://stdout (the kubectl exec caller's terminal, not
 * the container log) when the relay fails. Everything else: php://stdout.
 *
 * @param string      $line  Log line without trailing newline.
 * @param string|null $sapi  PHP_SAPI by default.
 * @param array|null  $relay Relay command override for tests.
 */
function proud_admin_grant_write( $line, $sapi = null, $relay = null ) {
	$sink = proud_admin_grant_sink();

	if ( null !== $sink ) {
		call_user_func( $sink, $line );
		return;
	}

	if ( null === $sapi ) {
		$sapi = PHP_SAPI;
	}

	if ( 'cli' === $sapi && ( null === $relay ? proud_admin_grant_relay( $line ) : proud_admin_grant_relay( $line, $relay ) ) ) {
		return;
	}

	error_log( $line . "\n", 3, 'php://stdout' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
}

/**
 * Best-effort "a callback here failed" line. Fixed literal fields only; never throws.
 *
 * @param string $where Literal name of the failing callback.
 */
function proud_admin_grant_error( $where ) {
	try {
		proud_admin_grant_write(
			sprintf(
				'{"severity":"WARNING","event":"pc_admin_grant_log_error","where":"%s"}',
				preg_replace( '/[^a-z_]/', '', (string) $where )
			)
		);
	} catch ( \Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement
		// Nothing left to try.
	}
}

/**
 * Whether this process is running a real WordPress install or db upgrade: core fires
 * `populate_options` at the start of populate_options() (wp_install(), also WP-CLI
 * `core install`, and upgrade_all()), before the options and roles are written. Not
 * wp_installing() / WP_INSTALLING: wp-activate.php sets those on an ordinary single-site
 * request, which would let anyone silence the add_option alerts.
 *
 * @return bool
 */
function proud_admin_grant_installing() {
	return function_exists( 'did_action' ) && did_action( 'populate_options' ) > 0;
}

/**
 * Logs a user gaining administrator or dangerous caps, once per request per blog:user:kind.
 *
 * @param int    $user_id   User ID.
 * @param string $hook      Hook that saw it.
 * @param array  $old_roles Roles before the change, when the hook knows them.
 * @param string $kind      administrator_role or user_caps_gained.
 * @param array  $caps      Dangerous caps gained (user_caps_gained).
 */
function proud_admin_grant_handle( $user_id, $hook, array $old_roles = array(), $kind = 'administrator_role', array $caps = array() ) {
	try {
		$user_id = (int) $user_id;
		$blog_id = function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 1;

		if ( $user_id <= 0 || ! proud_admin_grant_first( $blog_id . ':' . $user_id . ':' . $kind ) ) {
			return;
		}

		$user  = function_exists( 'get_userdata' ) ? get_userdata( $user_id ) : false;
		$extra = array(
			'kind'       => $kind,
			'user_id'    => $user_id,
			'user_login' => ( $user && isset( $user->user_login ) ) ? $user->user_login : '',
			'user_email' => ( $user && isset( $user->user_email ) ) ? $user->user_email : '',
			'hook'       => $hook,
			'old_roles'  => $old_roles,
		);

		if ( $caps ) {
			$extra['caps_gained'] = $caps;
		}

		proud_admin_grant_write( proud_admin_grant_format( 'pc_admin_granted', 'WordPress user gained administrator or dangerous capabilities', $extra, proud_admin_grant_env() ) );
	} catch ( \Throwable $e ) {
		proud_admin_grant_error( 'handle' );
	}
}

/**
 * Forgets a user's dedupe keys (called on a demotion).
 *
 * @param int $user_id User ID.
 */
function proud_admin_grant_forget_user( $user_id ) {
	$blog_id = function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 1;

	foreach ( array( 'administrator_role', 'user_caps_gained' ) as $kind ) {
		proud_admin_grant_first( $blog_id . ':' . (int) $user_id . ':' . $kind, false, true );
	}
}

/**
 * Compares a user's capability state before and after a write and logs what grew.
 *
 * @param int    $user_id User ID.
 * @param array  $before  State before.
 * @param array  $after   State after.
 * @param string $hook    Hook name.
 */
function proud_admin_grant_transition( $user_id, array $before, array $after, $hook ) {
	if ( $before['admin'] && ! $after['admin'] ) {
		proud_admin_grant_forget_user( $user_id );
	}

	if ( $before['admin'] ) {
		return;
	}

	if ( $after['admin'] ) {
		proud_admin_grant_handle( $user_id, $hook );
		return;
	}

	$gained = array_values( array_diff( $after['caps'], $before['caps'] ) );

	if ( $gained ) {
		proud_admin_grant_handle( $user_id, $hook, array(), 'user_caps_gained', $gained );
	}
}

/**
 * Logs registration backdoor changes, once per request per blog:option.
 *
 * @param string     $kind      default_role_administrator, default_role_changed or users_can_register_on.
 * @param string     $option    Option name.
 * @param mixed      $new_value New value.
 * @param mixed|null $old_value Old value (null when the option was just added).
 */
function proud_admin_grant_registration_handle( $kind, $option, $new_value, $old_value = null ) {
	try {
		$blog_id = function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 1;

		if ( ! proud_admin_grant_first( $blog_id . ':option:' . $option ) ) {
			return;
		}

		$extra = array(
			'kind'      => $kind,
			'option'    => $option,
			'new_value' => $new_value,
		);

		if ( null !== $old_value ) {
			$extra['old_value'] = $old_value;
		}

		proud_admin_grant_write( proud_admin_grant_format( 'pc_admin_registration_risk', 'WordPress registration backdoor risk', $extra, proud_admin_grant_env() ) );
	} catch ( \Throwable $e ) {
		proud_admin_grant_error( 'registration_handle' );
	}
}

/**
 * `set_user_role`.
 *
 * @param int    $user_id   User ID.
 * @param string $role      New role.
 * @param array  $old_roles Roles before.
 */
function proud_admin_grant_on_set_user_role( $user_id, $role = '', $old_roles = array() ) {
	try {
		$old_roles = is_array( $old_roles ) ? $old_roles : array();

		if ( 'administrator' === $role ) {
			if ( ! in_array( 'administrator', $old_roles, true ) ) {
				proud_admin_grant_handle( $user_id, 'set_user_role', $old_roles );
			}
			return;
		}

		if ( in_array( 'administrator', $old_roles, true ) ) {
			proud_admin_grant_forget_user( $user_id );
		}

		$map    = proud_admin_grant_roles_map();
		$had    = array();
		foreach ( $old_roles as $old ) {
			$had = array_merge( $had, proud_admin_grant_role_danger( (string) $old, $map ) );
		}
		$gained = array_values( array_diff( proud_admin_grant_role_danger( (string) $role, $map ), $had ) );

		if ( $gained ) {
			proud_admin_grant_handle( $user_id, 'set_user_role', $old_roles, 'user_caps_gained', $gained );
		}
	} catch ( \Throwable $e ) {
		proud_admin_grant_error( 'set_user_role' );
	}
}

/**
 * `add_user_role`: WP_User::add_role() returns early when the user already has the role.
 *
 * @param int    $user_id User ID.
 * @param string $role    Added role.
 */
function proud_admin_grant_on_add_user_role( $user_id, $role = '' ) {
	try {
		if ( 'administrator' === $role ) {
			proud_admin_grant_handle( $user_id, 'add_user_role' );
			return;
		}

		$gained = proud_admin_grant_role_danger( (string) $role, proud_admin_grant_roles_map() );

		if ( $gained ) {
			proud_admin_grant_handle( $user_id, 'add_user_role', array(), 'user_caps_gained', $gained );
		}
	} catch ( \Throwable $e ) {
		proud_admin_grant_error( 'add_user_role' );
	}
}

/**
 * `user_register`: belt and braces. $userdata (it holds user_pass) is never read.
 *
 * @param int   $user_id  New user ID.
 * @param array $userdata Ignored.
 */
function proud_admin_grant_on_user_register( $user_id, $userdata = null ) {
	try {
		$user = function_exists( 'get_userdata' ) ? get_userdata( (int) $user_id ) : false;

		if ( $user && isset( $user->roles ) && is_array( $user->roles ) && in_array( 'administrator', $user->roles, true ) ) {
			proud_admin_grant_handle( $user_id, 'user_register' );
		}
	} catch ( \Throwable $e ) {
		proud_admin_grant_error( 'user_register' );
	}
}

/**
 * Whether a meta key is this blog's capabilities key.
 *
 * @param mixed $meta_key Meta key.
 *
 * @return bool
 */
function proud_admin_grant_is_caps_key( $meta_key ) {
	global $wpdb;

	return is_string( $meta_key ) && is_object( $wpdb ) && $wpdb->get_blog_prefix() . 'capabilities' === $meta_key;
}

/**
 * `update_user_meta` (fires before the write): remember the user's state so a rewrite of
 * an existing administrator's capabilities stays quiet.
 *
 * @param int    $meta_id    Meta ID.
 * @param int    $object_id  User ID.
 * @param string $meta_key   Meta key.
 * @param mixed  $meta_value New value.
 */
function proud_admin_grant_on_meta_before( $meta_id, $object_id = 0, $meta_key = '', $meta_value = null ) {
	try {
		if ( proud_admin_grant_is_caps_key( $meta_key ) ) {
			proud_admin_grant_prev( $object_id, proud_admin_grant_user_state( get_user_meta( (int) $object_id, $meta_key, true ), proud_admin_grant_roles_map() ) );
		}
	} catch ( \Throwable $e ) {
		proud_admin_grant_error( 'meta_before' );
	}
}

/**
 * `updated_user_meta`.
 *
 * @param int    $meta_id    Meta ID.
 * @param int    $object_id  User ID.
 * @param string $meta_key   Meta key.
 * @param mixed  $meta_value New value.
 */
function proud_admin_grant_on_meta_updated( $meta_id, $object_id = 0, $meta_key = '', $meta_value = null ) {
	try {
		if ( proud_admin_grant_is_caps_key( $meta_key ) ) {
			proud_admin_grant_transition( $object_id, proud_admin_grant_prev( $object_id ), proud_admin_grant_user_state( $meta_value, proud_admin_grant_roles_map() ), 'updated_user_meta' );
		}
	} catch ( \Throwable $e ) {
		proud_admin_grant_error( 'meta_updated' );
	}
}

/**
 * `added_user_meta` (no earlier row).
 *
 * @param int    $meta_id    Meta ID.
 * @param int    $object_id  User ID.
 * @param string $meta_key   Meta key.
 * @param mixed  $meta_value Value.
 */
function proud_admin_grant_on_meta_added( $meta_id, $object_id = 0, $meta_key = '', $meta_value = null ) {
	try {
		if ( proud_admin_grant_is_caps_key( $meta_key ) ) {
			proud_admin_grant_transition(
				$object_id,
				array(
					'admin' => false,
					'caps'  => array(),
				),
				proud_admin_grant_user_state( $meta_value, proud_admin_grant_roles_map() ),
				'added_user_meta'
			);
		}
	} catch ( \Throwable $e ) {
		proud_admin_grant_error( 'meta_added' );
	}
}

/**
 * `update_option_default_role` ( $old_value, $value, $option ): any value but subscriber.
 *
 * @param mixed  $old_value Old value.
 * @param mixed  $value     New value.
 * @param string $option    Option name.
 */
function proud_admin_grant_on_default_role_updated( $old_value = null, $value = null, $option = 'default_role' ) {
	try {
		if ( 'subscriber' !== $value ) {
			proud_admin_grant_registration_handle( 'administrator' === $value ? 'default_role_administrator' : 'default_role_changed', 'default_role', $value, is_scalar( $old_value ) ? $old_value : '' );
		}
	} catch ( \Throwable $e ) {
		proud_admin_grant_error( 'default_role_updated' );
	}
}

/**
 * `add_option_default_role` ( $option, $value ). Not during install.
 *
 * @param string $option Option name.
 * @param mixed  $value  Value.
 */
function proud_admin_grant_on_default_role_added( $option = 'default_role', $value = null ) {
	try {
		if ( 'subscriber' !== $value && ! proud_admin_grant_installing() ) {
			proud_admin_grant_registration_handle( 'administrator' === $value ? 'default_role_administrator' : 'default_role_changed', 'default_role', $value );
		}
	} catch ( \Throwable $e ) {
		proud_admin_grant_error( 'default_role_added' );
	}
}

/**
 * `delete_option_default_role` ( $option ): core then falls back to a built-in default.
 *
 * @param string $option Option name.
 */
function proud_admin_grant_on_default_role_deleted( $option = 'default_role' ) {
	try {
		proud_admin_grant_registration_handle( 'default_role_deleted', 'default_role', '' );
	} catch ( \Throwable $e ) {
		proud_admin_grant_error( 'default_role_deleted' );
	}
}

/**
 * `update_option_users_can_register` ( $old_value, $value, $option ). Any truthy value.
 *
 * @param mixed  $old_value Old value.
 * @param mixed  $value     New value.
 * @param string $option    Option name.
 */
function proud_admin_grant_on_register_updated( $old_value = null, $value = null, $option = 'users_can_register' ) {
	try {
		if ( $value ) {
			proud_admin_grant_registration_handle( 'users_can_register_on', 'users_can_register', $value, is_scalar( $old_value ) ? $old_value : '' );
		}
	} catch ( \Throwable $e ) {
		proud_admin_grant_error( 'register_updated' );
	}
}

/**
 * `add_option_users_can_register` ( $option, $value ).
 *
 * @param string $option Option name.
 * @param mixed  $value  Value.
 */
function proud_admin_grant_on_register_added( $option = 'users_can_register', $value = null ) {
	try {
		if ( $value ) {
			proud_admin_grant_registration_handle( 'users_can_register_on', 'users_can_register', $value );
		}
	} catch ( \Throwable $e ) {
		proud_admin_grant_error( 'register_added' );
	}
}

/**
 * Diffs the old and new user_roles option. Pure.
 *
 * @param mixed $old Old option value.
 * @param mixed $new New option value.
 *
 * @return array[] Each: array( 'role' => slug, 'kind' => role_caps_gained|role_created, 'caps' => names ).
 */
function proud_admin_grant_roles_diff( $old, $new ) {
	if ( ! is_array( $old ) || ! $old || ! is_array( $new ) ) {
		return array();
	}

	$danger = proud_admin_grant_dangerous_caps();
	$editor = proud_admin_grant_role_caps( isset( $old['editor'] ) ? $old['editor'] : null );
	$out    = array();

	foreach ( $new as $slug => $role ) {
		$now = array_intersect( proud_admin_grant_role_caps( $role ), $danger );

		if ( array_key_exists( $slug, $old ) ) {
			$gained = array_diff( $now, proud_admin_grant_role_caps( $old[ $slug ] ) );
			$kind   = 'role_caps_gained';
		} else {
			$gained = array_diff( $now, $editor );
			$kind   = 'role_created';
		}

		if ( $gained ) {
			$out[] = array(
				'role' => (string) $slug,
				'kind' => $kind,
				'caps' => array_values( $gained ),
			);
		}
	}

	return $out;
}

/**
 * Writes one pc_role_caps_changed line, once per request per blog:kind:role:caps.
 *
 * @param string $kind Kind.
 * @param string $role Role slug ('' for none).
 * @param array  $caps Cap names.
 */
function proud_admin_grant_role_emit( $kind, $role, array $caps ) {
	$blog_id = function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 1;

	if ( ! proud_admin_grant_first( $blog_id . ':roles:' . $kind . ':' . $role . ':' . implode( ',', $caps ) ) ) {
		return;
	}

	$extra = array( 'kind' => $kind );

	if ( '' !== $role ) {
		$extra['role'] = $role;
	}

	if ( $caps ) {
		$extra['caps_gained'] = $caps;
	}

	proud_admin_grant_write( proud_admin_grant_format( 'pc_role_caps_changed', 'WordPress role definitions changed', $extra, proud_admin_grant_env() ) );
}

/**
 * `update_option_{prefix}user_roles` ( $old_value, $value, $option ).
 *
 * @param mixed  $old_value Old roles.
 * @param mixed  $value     New roles.
 * @param string $option    Option name.
 */
function proud_admin_grant_on_roles_updated( $old_value = null, $value = null, $option = '' ) {
	try {
		foreach ( proud_admin_grant_roles_diff( $old_value, $value ) as $change ) {
			proud_admin_grant_role_emit( $change['kind'], $change['role'], $change['caps'] );
		}
	} catch ( \Throwable $e ) {
		proud_admin_grant_error( 'roles_updated' );
	}
}

/**
 * `add_option_{prefix}user_roles` ( $option, $value ): outside installs, any role other
 * than administrator holding dangerous caps (stock-editor baseline excluded).
 *
 * @param string $option Option name.
 * @param mixed  $value  Roles.
 */
function proud_admin_grant_on_roles_added( $option = '', $value = null ) {
	try {
		if ( proud_admin_grant_installing() || ! is_array( $value ) ) {
			return;
		}

		foreach ( $value as $slug => $role ) {
			if ( 'administrator' === $slug ) {
				continue;
			}

			$caps = proud_admin_grant_role_danger( (string) $slug, $value );

			if ( $caps ) {
				proud_admin_grant_role_emit( 'roles_option_added', (string) $slug, $caps );
			}
		}
	} catch ( \Throwable $e ) {
		proud_admin_grant_error( 'roles_added' );
	}
}

/**
 * `delete_option_{prefix}user_roles` ( $option ): always logged.
 *
 * @param string $option Option name.
 */
function proud_admin_grant_on_roles_deleted( $option = '' ) {
	try {
		proud_admin_grant_role_emit( 'roles_option_deleted', '', array() );
	} catch ( \Throwable $e ) {
		proud_admin_grant_error( 'roles_deleted' );
	}
}

add_action( 'set_user_role', 'proud_admin_grant_on_set_user_role', 10, 3 );
add_action( 'add_user_role', 'proud_admin_grant_on_add_user_role', 10, 2 );
add_action( 'user_register', 'proud_admin_grant_on_user_register', 10, 2 );
add_action( 'update_user_meta', 'proud_admin_grant_on_meta_before', 10, 4 );
add_action( 'updated_user_meta', 'proud_admin_grant_on_meta_updated', 10, 4 );
add_action( 'added_user_meta', 'proud_admin_grant_on_meta_added', 10, 4 );
add_action( 'update_option_default_role', 'proud_admin_grant_on_default_role_updated', 10, 3 );
add_action( 'delete_option_default_role', 'proud_admin_grant_on_default_role_deleted', 10, 1 );
add_action( 'add_option_default_role', 'proud_admin_grant_on_default_role_added', 10, 2 );
add_action( 'update_option_users_can_register', 'proud_admin_grant_on_register_updated', 10, 3 );
add_action( 'add_option_users_can_register', 'proud_admin_grant_on_register_added', 10, 2 );

$proud_admin_grant_roles_option = ( isset( $GLOBALS['wpdb'] ) && is_object( $GLOBALS['wpdb'] ) && method_exists( $GLOBALS['wpdb'], 'get_blog_prefix' ) ? $GLOBALS['wpdb']->get_blog_prefix() : ( isset( $GLOBALS['table_prefix'] ) ? $GLOBALS['table_prefix'] : 'wp_' ) ) . 'user_roles';
add_action( 'update_option_' . $proud_admin_grant_roles_option, 'proud_admin_grant_on_roles_updated', 10, 3 );
add_action( 'add_option_' . $proud_admin_grant_roles_option, 'proud_admin_grant_on_roles_added', 10, 2 );
add_action( 'delete_option_' . $proud_admin_grant_roles_option, 'proud_admin_grant_on_roles_deleted', 10, 1 );
unset( $proud_admin_grant_roles_option );
