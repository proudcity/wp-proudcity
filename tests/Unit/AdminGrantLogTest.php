<?php
/**
 * Unit tests for the proud-admin-grant-log mu-plugin (pc-dev-issues#526).
 *
 * The mu-plugin itself is required once, by tests/bootstrap.php.
 */

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;

final class AdminGrantLogTest extends TestCase {

	/** @var string[] */
	private $lines = array();

	/** @var array */
	private $rolesMap = array();

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		$this->lines = array();
		proud_admin_grant_first( '', true );
		proud_admin_grant_sink( array( $this, 'capture' ) );

		$this->rolesMap = array(
			'administrator' => array( 'capabilities' => array( 'manage_options' => true, 'edit_users' => true, 'unfiltered_html' => true ) ),
			'editor'        => array( 'capabilities' => array( 'edit_posts' => true, 'unfiltered_html' => true ) ),
			'subscriber'    => array( 'capabilities' => array( 'read' => true ) ),
			'shopmgr'       => array( 'capabilities' => array( 'read' => true, 'manage_options' => true, 'unfiltered_html' => true ) ),
		);
		Functions\when( 'wp_roles' )->alias(
			function () {
				return (object) array( 'roles' => $this->rolesMap );
			}
		);

		$GLOBALS['wpdb'] = new class() {
			public function get_blog_prefix() {
				return 'wp_';
			}
		};

		$_SERVER['REMOTE_ADDR']    = '203.0.113.9';
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_SERVER['REQUEST_URI']    = '/wp-admin/user-edit.php?user_id=7&_wpnonce=SECRET';
		$_GET                      = array(
			'user_id'  => '7',
			'_wpnonce' => 'SECRET',
		);

		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Functions\when( 'wp_check_invalid_utf8' )->alias(
			function ( $s, $strip = false ) {
				return iconv( 'UTF-8', 'UTF-8//IGNORE', $s );
			}
		);
		Functions\when( 'home_url' )->justReturn( 'https://www.example.gov/' );
		Functions\when( 'get_current_blog_id' )->justReturn( 1 );
		Functions\when( 'get_current_user_id' )->justReturn( 0 );
		Functions\when( 'did_action' )->justReturn( 0 );
		Functions\when( 'wp_doing_cron' )->justReturn( false );
		Functions\when( 'wp_doing_ajax' )->justReturn( false );
	}

	protected function tearDown(): void {
		proud_admin_grant_sink( false );
		unset( $GLOBALS['wpdb'] );
		$_SERVER = array_diff_key( $_SERVER, array_flip( array( 'REMOTE_ADDR', 'REQUEST_METHOD', 'REQUEST_URI' ) ) );
		$_GET    = array();
		Monkey\tearDown();
		parent::tearDown();
	}

	public function capture( $line ): void {
		$this->lines[] = $line;
	}

	private function stubUser( $login = 'newadmin', $email = 'x@example.gov', array $roles = array( 'administrator' ) ): void {
		Functions\when( 'get_userdata' )->alias(
			function ( $id ) use ( $login, $email, $roles ) {
				return (object) array(
					'ID'         => $id,
					'user_login' => $login,
					'user_email' => $email,
					'roles'      => $roles,
				);
			}
		);
	}

	private function decoded( int $i = 0 ): array {
		$this->assertArrayHasKey( $i, $this->lines );
		$data = json_decode( $this->lines[ $i ], true );
		$this->assertIsArray( $data, 'line must be valid JSON' );
		$this->assertStringNotContainsString( "\n", $this->lines[ $i ] );

		return $data;
	}

	public function test_hooks_are_registered(): void {
		$hooks = array_column( $GLOBALS['proud_admin_grant_registered'], 0 );
		foreach ( array( 'set_user_role', 'add_user_role', 'user_register', 'update_user_meta', 'updated_user_meta', 'added_user_meta', 'update_option_default_role', 'add_option_default_role', 'update_option_users_can_register', 'add_option_users_can_register' ) as $hook ) {
			$this->assertContains( $hook, $hooks );
		}
	}

	public function test_set_user_role_transition(): void {
		$this->stubUser();

		proud_admin_grant_on_set_user_role( 5, 'administrator', array( 'administrator' ) );
		proud_admin_grant_on_set_user_role( 6, 'editor', array() );
		$this->assertCount( 0, $this->lines );

		proud_admin_grant_on_set_user_role( 7, 'administrator', array( 'subscriber' ) );
		proud_admin_grant_on_set_user_role( 8, 'administrator', array() );
		$this->assertCount( 2, $this->lines );

		$data = $this->decoded( 0 );
		$this->assertSame( 'pc_admin_granted', $data['event'] );
		$this->assertSame( 'set_user_role', $data['hook'] );
		$this->assertSame( 7, $data['user_id'] );
		$this->assertSame( array( 'subscriber' ), $data['old_roles'] );
		$this->assertSame( 'www.example.gov', $data['host'] );
		$this->assertSame( '203.0.113.9', $data['ip'] );
		$this->assertSame( '/wp-admin/user-edit.php', $data['path'] );
		$this->assertSame( 'web', $data['context'] );
		$this->assertSame( 'none', $data['actor_login'] );
	}

	public function test_add_user_role_only_for_administrator(): void {
		$this->stubUser();

		proud_admin_grant_on_add_user_role( 5, 'editor' );
		$this->assertCount( 0, $this->lines );

		proud_admin_grant_on_add_user_role( 5, 'administrator' );
		$this->assertSame( 'add_user_role', $this->decoded( 0 )['hook'] );
	}

	public function test_user_register_checks_roles_and_ignores_userdata(): void {
		$this->stubUser( 'u', 'u@example.gov', array( 'subscriber' ) );
		proud_admin_grant_on_user_register( 9, array( 'user_pass' => 'hunter2-secret' ) );
		$this->assertCount( 0, $this->lines );

		$this->stubUser();
		proud_admin_grant_on_user_register( 10, array( 'user_pass' => 'hunter2-secret', 'role' => 'administrator' ) );
		$this->assertCount( 1, $this->lines );
		$this->assertStringNotContainsString( 'hunter2-secret', $this->lines[0] );
		$this->assertSame( 'user_register', $this->decoded( 0 )['hook'] );
	}

	public function test_meta_backstop_ignores_existing_administrator(): void {
		$this->stubUser();
		Functions\when( 'get_user_meta' )->justReturn( array( 'administrator' => true ) );

		proud_admin_grant_on_meta_before( 1, 5, 'wp_capabilities', array( 'administrator' => true, 'editor' => true ) );
		proud_admin_grant_on_meta_updated( 1, 5, 'wp_capabilities', array( 'administrator' => true, 'editor' => true ) );
		$this->assertCount( 0, $this->lines );
	}

	public function test_meta_backstop_emits_on_new_administrator(): void {
		$this->stubUser();
		Functions\when( 'get_user_meta' )->justReturn( array( 'subscriber' => true ) );

		proud_admin_grant_on_meta_before( 1, 5, 'wp_capabilities', array( 'administrator' => true ) );
		proud_admin_grant_on_meta_updated( 1, 5, 'wp_capabilities', array( 'administrator' => true ) );
		$this->assertCount( 1, $this->lines );
		$this->assertSame( 'updated_user_meta', $this->decoded( 0 )['hook'] );
	}

	public function test_meta_added_and_key_filtering(): void {
		$this->stubUser();

		proud_admin_grant_on_meta_added( 1, 5, 'wp_user_level', array( 'administrator' => true ) );
		proud_admin_grant_on_meta_added( 1, 5, 'wp_capabilities', array( 'subscriber' => true ) );
		proud_admin_grant_on_meta_added( 1, 5, 'other_capabilities', array( 'administrator' => true ) );
		$this->assertCount( 0, $this->lines );

		proud_admin_grant_on_meta_added( 1, 5, 'wp_capabilities', array( 'administrator' => true ) );
		$this->assertSame( 'added_user_meta', $this->decoded( 0 )['hook'] );
	}

	public function test_dedupe_per_user_per_request(): void {
		$this->stubUser();
		Functions\when( 'get_user_meta' )->justReturn( array() );

		proud_admin_grant_on_meta_before( 1, 5, 'wp_capabilities' );
		proud_admin_grant_on_meta_updated( 1, 5, 'wp_capabilities', array( 'administrator' => true ) );
		proud_admin_grant_on_set_user_role( 5, 'administrator', array() );
		proud_admin_grant_on_user_register( 5 );
		$this->assertCount( 1, $this->lines );
		$this->assertSame( 'updated_user_meta', $this->decoded( 0 )['hook'] );

		proud_admin_grant_on_set_user_role( 6, 'administrator', array() );
		$this->assertCount( 2, $this->lines );
	}

	public function test_hostile_values_still_one_valid_json_line(): void {
		$login = "evil\n\r\"},{\"event\":\"forged\"\t\x00 " . "\xC3\x28bad" . str_repeat( 'a', 200 );
		$this->stubUser( $login, "e\n@x.gov" . str_repeat( 'b', 300 ) );
		$_SERVER['REQUEST_URI'] = "/a\nb\"/" . str_repeat( 'p', 400 ) . '?x=1';
		$_GET                   = array( "k\ney" => 'v', 'a' => 'TOPSECRETVALUE' );

		proud_admin_grant_on_add_user_role( 5, 'administrator' );

		$this->assertCount( 1, $this->lines );
		$data = $this->decoded( 0 );
		$this->assertSame( 'pc_admin_granted', $data['event'] );
		$this->assertArrayNotHasKey( 'forged', $data );
		$this->assertLessThanOrEqual( 60, strlen( $data['user_login'] ) );
		$this->assertLessThanOrEqual( 100, strlen( $data['user_email'] ) );
		$this->assertLessThanOrEqual( 200, strlen( $data['path'] ) );
		$this->assertSame( 'key,a', $data['qkeys'] );
		$this->assertStringNotContainsString( 'TOPSECRETVALUE', $this->lines[0] );
	}

	public function test_qkeys_names_only_never_values(): void {
		$this->stubUser();
		proud_admin_grant_on_add_user_role( 5, 'administrator' );
		$data = $this->decoded( 0 );

		$this->assertSame( 'user_id,_wpnonce', $data['qkeys'] );
		$this->assertStringNotContainsString( 'SECRET', $this->lines[0] );
	}

	public function test_context_mapping(): void {
		$this->assertSame( 'cli', proud_admin_grant_context_from( array( 'cli' => true, 'cron' => true ) ) );
		$this->assertSame( 'cron', proud_admin_grant_context_from( array( 'cron' => true, 'ajax' => true ) ) );
		$this->assertSame( 'rest', proud_admin_grant_context_from( array( 'rest' => true ) ) );
		$this->assertSame( 'ajax', proud_admin_grant_context_from( array( 'ajax' => true ) ) );
		$this->assertSame( 'xmlrpc', proud_admin_grant_context_from( array( 'xmlrpc' => true ) ) );
		$this->assertSame( 'web', proud_admin_grant_context_from( array() ) );
	}

	public function test_origin_picks_first_wp_content_frame_outside_this_file(): void {
		$frames = array(
			array( 'file' => PROUD_ADMIN_GRANT_LOG_PLUGIN, 'line' => 1 ),
			array( 'file' => '/app/wordpress/wp-includes/class-wp-user.php', 'line' => 2 ),
			array( 'file' => '/app/wordpress/wp-content/plugins/foo/bar.php', 'line' => 123 ),
			array( 'file' => '/app/wordpress/wp-content/themes/t/f.php', 'line' => 4 ),
		);
		$this->assertSame( 'plugins/foo/bar.php:123', proud_admin_grant_origin( $frames ) );
		$this->assertSame( 'core', proud_admin_grant_origin( array( $frames[1] ) ) );
	}

	public function test_actor_and_cli_context_come_from_env(): void {
		$this->stubUser();
		Functions\when( 'get_current_user_id' )->justReturn( 3 );
		proud_admin_grant_on_add_user_role( 5, 'administrator' );
		$data = $this->decoded( 0 );
		$this->assertSame( 3, $data['actor_id'] );
		$this->assertSame( 'newadmin', $data['actor_login'] );
	}

	public function test_invalid_remote_addr_is_unknown(): void {
		$this->stubUser();
		$_SERVER['REMOTE_ADDR'] = "1.2.3.4\nforged";
		proud_admin_grant_on_add_user_role( 5, 'administrator' );
		$this->assertSame( 'unknown', $this->decoded( 0 )['ip'] );
	}

	public function test_throwable_is_swallowed(): void {
		Functions\when( 'get_userdata' )->alias(
			function () {
				throw new \RuntimeException( 'boom' );
			}
		);

		proud_admin_grant_on_add_user_role( 5, 'administrator' );
		proud_admin_grant_on_user_register( 6 );
		proud_admin_grant_on_set_user_role( 7, 'administrator', array() );
		$this->assertCount( 3, $this->lines );
		foreach ( $this->lines as $i => $_ ) {
			$this->assertSame( 'pc_admin_grant_log_error', $this->decoded( $i )['event'] );
		}
		$this->lines = array();

		Functions\when( 'wp_json_encode' )->alias(
			function () {
				throw new \Error( 'encode' );
			}
		);
		$this->stubUser();
		proud_admin_grant_on_add_user_role( 8, 'administrator' );
		proud_admin_grant_on_default_role_added( 'default_role', 'administrator' );
		$this->assertCount( 2, $this->lines );
		$this->assertSame( 'pc_admin_grant_log_error', $this->decoded( 0 )['event'] );
	}

	public function test_fallback_line_when_encoding_fails(): void {
		Functions\when( 'wp_json_encode' )->justReturn( false );
		$line = proud_admin_grant_format( 'pc_admin_granted', 'm', array( 'user_id' => 5, 'hook' => "set\"_user" ), array( 'app' => "x\"y" ) );
		$data = json_decode( $line, true );
		$this->assertSame( 'pc_admin_granted', $data['event'] );
		$this->assertSame( 'xy', $data['app'] );
		$this->assertSame( 5, $data['user_id'] );
		$this->assertSame( 'set_user', $data['hook'] );
	}

	public function test_default_role_administrator(): void {
		proud_admin_grant_on_default_role_updated( 'editor', 'subscriber', 'default_role' );
		$this->assertCount( 0, $this->lines );

		proud_admin_grant_on_default_role_updated( 'subscriber', 'administrator', 'default_role' );
		$data = $this->decoded( 0 );
		$this->assertSame( 'pc_admin_registration_risk', $data['event'] );
		$this->assertSame( 'default_role_administrator', $data['kind'] );
		$this->assertSame( 'default_role', $data['option'] );
		$this->assertSame( 'subscriber', $data['old_value'] );
		$this->assertSame( 'administrator', $data['new_value'] );
		$this->assertSame( '203.0.113.9', $data['ip'] );
	}

	public function test_default_role_added(): void {
		proud_admin_grant_on_default_role_added( 'default_role', 'subscriber' );
		$this->assertCount( 0, $this->lines );

		proud_admin_grant_on_default_role_added( 'default_role', 'administrator' );
		$data = $this->decoded( 0 );
		$this->assertSame( 'default_role_administrator', $data['kind'] );
		$this->assertArrayNotHasKey( 'old_value', $data );
	}

	public function test_users_can_register_truthy_only(): void {
		foreach ( array( '0', '', 0, false, null ) as $off ) {
			proud_admin_grant_on_register_updated( '0', $off, 'users_can_register' );
			proud_admin_grant_on_register_added( 'users_can_register', $off );
		}
		$this->assertCount( 0, $this->lines );

		proud_admin_grant_on_register_updated( '0', '1', 'users_can_register' );
		$data = $this->decoded( 0 );
		$this->assertSame( 'users_can_register_on', $data['kind'] );
		$this->assertSame( '1', $data['new_value'] );

		proud_admin_grant_first( '', true );
		proud_admin_grant_on_register_added( 'users_can_register', 1 );
		$this->assertCount( 2, $this->lines );
	}

	public function test_registration_dedupe_per_option(): void {
		proud_admin_grant_on_register_updated( '0', '1', 'users_can_register' );
		proud_admin_grant_on_register_updated( '0', '1', 'users_can_register' );
		proud_admin_grant_on_default_role_updated( 'subscriber', 'administrator', 'default_role' );
		$this->assertCount( 2, $this->lines );
	}

	public function test_write_cli_uses_relay(): void {
		proud_admin_grant_sink( false );
		$file = tempnam( sys_get_temp_dir(), 'pcd526' );

		// Line goes over stdin only, so a shell-hostile line is written verbatim.
		$line = '{"a":"$(touch /nonexistent)`x`; \'q\'"}';
		proud_admin_grant_write( $line, 'cli', array( '/bin/sh', '-c', 'cat >> "$1"', 'sh', $file ) );
		$this->assertSame( $line . "\n", file_get_contents( $file ) );
		unlink( $file );

		$this->assertTrue( proud_admin_grant_relay( 'x', array( '/bin/sh', '-c', 'cat >/dev/null' ) ) );
		$this->assertFalse( proud_admin_grant_relay( 'x', array( '/bin/sh', '-c', 'cat >/dev/null; exit 3' ) ) );
	}

	public function test_write_cli_falls_back_when_relay_fails(): void {
		proud_admin_grant_sink( false );
		$out = tempnam( sys_get_temp_dir(), 'pcd526out' );
		$old = ini_set( 'error_log', '' );

		// proc_open of a missing binary fails (false or non-zero exit): must not throw, must fall back.
		$this->assertFalse( proud_admin_grant_relay( 'x', array( '/nonexistent/relay-binary' ) ) );
		ob_start();
		$this->assertNull( proud_admin_grant_write( '{"b":2}', 'cli', array( '/nonexistent/relay-binary' ) ) );
		ob_end_clean();
		ini_set( 'error_log', (string) $old );
		unlink( $out );
	}

	private function roles( array $map ): array {
		$out = array();
		foreach ( $map as $slug => $caps ) {
			$out[ $slug ] = array( 'name' => $slug, 'capabilities' => $caps );
		}
		return $out;
	}

	public function test_role_gaining_dangerous_cap_logs_names_only(): void {
		$old = $this->roles( array( 'editor' => array( 'edit_posts' => true ), 'proudcity_admin' => array( 'customize' => true ) ) );
		$new = $this->roles( array( 'editor' => array( 'edit_posts' => true ), 'proudcity_admin' => array( 'customize' => true, 'manage_options' => true, 'install_plugins' => true, 'read' => true ) ) );

		proud_admin_grant_on_roles_updated( $old, $new, 'wp_user_roles' );

		$this->assertCount( 1, $this->lines );
		$data = $this->decoded( 0 );
		$this->assertSame( 'pc_role_caps_changed', $data['event'] );
		$this->assertSame( 'role_caps_gained', $data['kind'] );
		$this->assertSame( 'proudcity_admin', $data['role'] );
		$this->assertSame( array( 'manage_options', 'install_plugins' ), $data['caps_gained'] );
		$this->assertSame( '203.0.113.9', $data['ip'] );
	}

	public function test_role_changes_that_do_not_alert(): void {
		$old = $this->roles( array( 'editor' => array( 'edit_posts' => true, 'manage_options' => true ), 'pa' => array( 'edit_files' => false ) ) );

		// Removal, already-held cap, non-dangerous gains (ROLE_CAPS), edit_files not listed, cap set false.
		$new = $this->roles(
			array(
				'editor' => array( 'edit_posts' => true ),
				'pa'     => array( 'proud_admin_cap' => true, 'customize' => true, 'gravityforms_mailerlite' => true, 'edit_files' => true, 'export_x' => true, 'import' => false ),
			)
		);
		proud_admin_grant_on_roles_updated( $old, $new, 'wp_user_roles' );
		proud_admin_grant_on_roles_updated( $old, $old, 'wp_user_roles' );
		$this->assertCount( 0, $this->lines );
		$this->assertNotContains( 'edit_files', proud_admin_grant_dangerous_caps() );
	}

	public function test_new_role_counts_only_caps_the_editor_did_not_hold(): void {
		$old = $this->roles( array( 'editor' => array( 'edit_posts' => true, 'unfiltered_html' => true ) ) );

		// Copy of editor: quiet.
		proud_admin_grant_on_roles_updated( $old, $old + $this->roles( array( 'copy' => array( 'edit_posts' => true, 'unfiltered_html' => true ) ) ) );
		$this->assertCount( 0, $this->lines );

		proud_admin_grant_on_roles_updated( $old, $old + $this->roles( array( 'evil' => array( 'unfiltered_html' => true, 'edit_users' => true ) ) ) );
		$data = $this->decoded( 0 );
		$this->assertSame( 'role_created', $data['kind'] );
		$this->assertSame( 'evil', $data['role'] );
		$this->assertSame( array( 'edit_users' ), $data['caps_gained'] );
	}

	public function test_roles_option_without_baseline_or_bad_input_is_ignored(): void {
		$new = $this->roles( array( 'administrator' => array( 'manage_options' => true ) ) );
		proud_admin_grant_on_roles_updated( null, $new );
		proud_admin_grant_on_roles_updated( array(), $new );
		proud_admin_grant_on_roles_updated( 'junk', 'junk' );
		proud_admin_grant_on_roles_updated( $new, null );
		$this->assertCount( 0, $this->lines );
	}

	public function test_roles_hook_registered_on_user_roles_option(): void {
		$hooks = array_column( $GLOBALS['proud_admin_grant_registered'], 0 );
		$this->assertContains( 'update_option_wp_user_roles', $hooks );
	}

	public function test_roles_callback_swallows_throwable_and_dedupes(): void {
		$old = $this->roles( array( 'editor' => array() ) );
		$new = $this->roles( array( 'editor' => array( 'manage_options' => true ) ) );
		proud_admin_grant_on_roles_updated( $old, $new );
		proud_admin_grant_on_roles_updated( $old, $new );
		$this->assertCount( 1, $this->lines );

		proud_admin_grant_first( '', true );
		Functions\when( 'wp_json_encode' )->alias(
			function () {
				throw new \Error( 'x' );
			}
		);
		proud_admin_grant_on_roles_updated( $old, $new );
		$this->assertCount( 2, $this->lines );
		$this->assertSame( 'pc_admin_grant_log_error', $this->decoded( 1 )['event'] );
	}

	private function capsUpdate( int $user, $before, $after ): void {
		Functions\when( 'get_user_meta' )->justReturn( $before );
		proud_admin_grant_on_meta_before( 1, $user, 'wp_capabilities' );
		proud_admin_grant_on_meta_updated( 1, $user, 'wp_capabilities', $after );
	}

	public function test_administrator_key_counts_whatever_its_value(): void {
		$this->stubUser();
		foreach ( array( false, 0, '' ) as $i => $val ) {
			proud_admin_grant_first( '', true );
			$this->lines = array();
			$this->capsUpdate( 5, array( 'subscriber' => true ), array( 'administrator' => $val ) );
			$this->assertCount( 1, $this->lines, 'value #' . $i );
			$this->assertSame( 'administrator_role', $this->decoded( 0 )['kind'] );
		}
		$this->assertTrue( proud_admin_grant_caps_have_admin( array( 'administrator' => false ) ) );
		$this->assertFalse( proud_admin_grant_caps_have_admin( array( 'editor' => true ) ) );
	}

	public function test_direct_dangerous_cap_on_a_user_logs_user_caps_gained(): void {
		$this->stubUser();
		$this->capsUpdate( 5, array( 'subscriber' => true ), array( 'subscriber' => true, 'manage_options' => true, 'unfiltered_html' => true, 'read' => true ) );
		$data = $this->decoded( 0 );
		$this->assertSame( 'pc_admin_granted', $data['event'] );
		$this->assertSame( 'user_caps_gained', $data['kind'] );
		$this->assertSame( array( 'manage_options', 'unfiltered_html' ), $data['caps_gained'] );
	}

	public function test_direct_cap_with_false_value_is_not_gained(): void {
		$this->stubUser();
		$this->capsUpdate( 5, array( 'subscriber' => true ), array( 'subscriber' => true, 'manage_options' => false ) );
		$this->assertCount( 0, $this->lines );
	}

	public function test_dangerous_role_assignment_logs_but_editor_does_not(): void {
		$this->stubUser();
		$this->capsUpdate( 5, array( 'subscriber' => true ), array( 'editor' => true ) );
		$this->assertCount( 0, $this->lines );

		$this->capsUpdate( 6, array( 'subscriber' => true ), array( 'shopmgr' => true ) );
		$data = $this->decoded( 0 );
		$this->assertSame( 'user_caps_gained', $data['kind'] );
		$this->assertSame( array( 'manage_options' ), $data['caps_gained'] );
	}

	public function test_existing_dangerous_caps_do_not_repeat(): void {
		$this->stubUser();
		$this->capsUpdate( 5, array( 'shopmgr' => true ), array( 'shopmgr' => true, 'editor' => true ) );
		$this->assertCount( 0, $this->lines );
	}

	public function test_role_hooks_for_non_admin_roles(): void {
		$this->stubUser();
		proud_admin_grant_on_set_user_role( 5, 'editor', array( 'subscriber' ) );
		proud_admin_grant_on_add_user_role( 5, 'editor' );
		$this->assertCount( 0, $this->lines );

		proud_admin_grant_on_set_user_role( 6, 'shopmgr', array( 'subscriber' ) );
		$this->assertSame( 'user_caps_gained', $this->decoded( 0 )['kind'] );
		proud_admin_grant_on_set_user_role( 7, 'shopmgr', array( 'shopmgr' ) );
		proud_admin_grant_on_add_user_role( 8, 'shopmgr' );
		$this->assertCount( 2, $this->lines );
	}

	public function test_promote_demote_promote_logs_twice(): void {
		$this->stubUser();
		$this->capsUpdate( 5, array( 'subscriber' => true ), array( 'administrator' => true ) );
		$this->assertCount( 1, $this->lines );
		$this->capsUpdate( 5, array( 'administrator' => true ), array( 'subscriber' => true ) );
		$this->assertCount( 1, $this->lines );
		$this->capsUpdate( 5, array( 'subscriber' => true ), array( 'administrator' => true ) );
		$this->assertCount( 2, $this->lines );

		proud_admin_grant_on_set_user_role( 9, 'administrator', array( 'subscriber' ) );
		proud_admin_grant_on_set_user_role( 9, 'subscriber', array( 'administrator' ) );
		proud_admin_grant_on_set_user_role( 9, 'administrator', array( 'subscriber' ) );
		$this->assertCount( 4, $this->lines );
	}

	public function test_default_role_changes_other_than_subscriber(): void {
		proud_admin_grant_on_default_role_updated( 'editor', 'subscriber', 'default_role' );
		$this->assertCount( 0, $this->lines );

		proud_admin_grant_on_default_role_updated( 'subscriber', 'editor', 'default_role' );
		$data = $this->decoded( 0 );
		$this->assertSame( 'default_role_changed', $data['kind'] );
		$this->assertSame( 'editor', $data['new_value'] );
		$this->assertSame( 'subscriber', $data['old_value'] );
	}

	public function test_roles_option_deleted_always_logs(): void {
		proud_admin_grant_on_roles_deleted( 'wp_user_roles' );
		$data = $this->decoded( 0 );
		$this->assertSame( 'pc_role_caps_changed', $data['event'] );
		$this->assertSame( 'roles_option_deleted', $data['kind'] );
		$this->assertArrayNotHasKey( 'role', $data );
	}

	public function test_roles_option_added(): void {
		proud_admin_grant_on_roles_added( 'wp_user_roles', $this->rolesMap );
		// administrator skipped, editor (baseline only) skipped, subscriber has none; shopmgr logs manage_options only.
		$this->assertCount( 1, $this->lines );
		$data = $this->decoded( 0 );
		$this->assertSame( 'roles_option_added', $data['kind'] );
		$this->assertSame( 'shopmgr', $data['role'] );
		$this->assertSame( array( 'manage_options' ), $data['caps_gained'] );
	}

	public function test_roles_option_added_skipped_while_installing(): void {
		Functions\when( 'did_action' )->alias(
			function ( $hook ) {
				return 'populate_options' === $hook ? 1 : 0;
			}
		);
		proud_admin_grant_on_roles_added( 'wp_user_roles', $this->rolesMap );
		proud_admin_grant_on_default_role_added( 'default_role', 'editor' );
		$this->assertCount( 0, $this->lines );
	}

	public function test_new_hooks_registered(): void {
		$hooks = array_column( $GLOBALS['proud_admin_grant_registered'], 0 );
		$this->assertContains( 'add_option_wp_user_roles', $hooks );
		$this->assertContains( 'delete_option_wp_user_roles', $hooks );
	}

	public function test_error_line_is_fixed_literal_and_never_throws(): void {
		proud_admin_grant_error( 'meta"x' );
		$data = $this->decoded( 0 );
		$this->assertSame( 'pc_admin_grant_log_error', $data['event'] );
		$this->assertSame( 'metax', $data['where'] );

		proud_admin_grant_sink(
			function () {
				throw new \RuntimeException( 'sink' );
			}
		);
		proud_admin_grant_error( 'x' );
		$this->assertTrue( true );
	}

	public function test_peer_logged_next_to_ip(): void {
		$this->stubUser();
		$_SERVER['PROUD_PEER_ADDR'] = '10.8.0.5';
		proud_admin_grant_on_add_user_role( 5, 'administrator' );
		unset( $_SERVER['PROUD_PEER_ADDR'] );
		$data = $this->decoded( 0 );
		$this->assertSame( '10.8.0.5', $data['peer'] );
		$this->assertSame( '203.0.113.9', $data['ip'] );
	}

	public function test_wp_installing_without_populate_options_still_logs(): void {
		if ( ! defined( 'WP_INSTALLING' ) ) {
			define( 'WP_INSTALLING', true );
		}
		Functions\when( 'wp_installing' )->justReturn( true );

		proud_admin_grant_on_roles_added( 'wp_user_roles', $this->rolesMap );
		proud_admin_grant_on_default_role_added( 'default_role', 'editor' );
		$this->assertCount( 2, $this->lines );
	}

	public function test_default_role_deleted_logs(): void {
		proud_admin_grant_on_default_role_deleted( 'default_role' );
		$data = $this->decoded( 0 );
		$this->assertSame( 'pc_admin_registration_risk', $data['event'] );
		$this->assertSame( 'default_role_deleted', $data['kind'] );
		$this->assertContains( 'delete_option_default_role', array_column( $GLOBALS['proud_admin_grant_registered'], 0 ) );
	}
}
