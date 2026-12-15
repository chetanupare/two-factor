<?php
/**
 * Tests for Two_Factor_Onboarding class.
 *
 * @package Two_Factor
 *
 * @since 0.17
 */

/**
 * Tests for the enrollment onboarding flow.
 *
 * @group onboarding
 */
class Two_Factor_Onboarding_Test extends WP_UnitTestCase {

	/**
	 * Set up test fixtures.
	 *
	 * @return void
	 */
	public function set_up() {
		parent::set_up();
		// Reset options before each test.
		delete_option( Two_Factor_Onboarding::ENFORCEMENT_METHOD_OPTION_KEY );
		delete_option( 'two_factor_enforced_roles' );
	}

	/**
	 * Test get_enforcement_method returns default email.
	 *
	 * @return void
	 */
	public function test_get_enforcement_method_defaults_to_email() {
		$this->assertSame( Two_Factor_Onboarding::METHOD_EMAIL, Two_Factor_Onboarding::get_enforcement_method() );
	}

	/**
	 * Test get_enforcement_method returns enrollment when set.
	 *
	 * @return void
	 */
	public function test_get_enforcement_method_returns_enrollment() {
		update_option( Two_Factor_Onboarding::ENFORCEMENT_METHOD_OPTION_KEY, Two_Factor_Onboarding::METHOD_ENROLLMENT );
		$this->assertSame( Two_Factor_Onboarding::METHOD_ENROLLMENT, Two_Factor_Onboarding::get_enforcement_method() );
	}

	/**
	 * Test is_enrollment_required returns false by default.
	 *
	 * @return void
	 */
	public function test_is_enrollment_required_defaults_to_false() {
		$this->assertFalse( Two_Factor_Onboarding::is_enrollment_required() );
	}

	/**
	 * Test is_enrollment_required returns true when method is enrollment.
	 *
	 * @return void
	 */
	public function test_is_enrollment_required_returns_true_when_enrollment() {
		update_option( Two_Factor_Onboarding::ENFORCEMENT_METHOD_OPTION_KEY, Two_Factor_Onboarding::METHOD_ENROLLMENT );
		$this->assertTrue( Two_Factor_Onboarding::is_enrollment_required() );
	}

	/**
	 * Test is_user_pending returns false when not in enrollment mode.
	 *
	 * @return void
	 */
	public function test_is_user_pending_false_when_not_enrollment_mode() {
		$user_id = self::factory()->user->create();

		// In email mode, pending should always be false (users get Email injected).
		$this->assertFalse( Two_Factor_Onboarding::is_user_pending( $user_id ) );
	}

	/**
	 * Test is_user_pending returns false when user already has 2FA enabled.
	 *
	 * @return void
	 */
	public function test_is_user_pending_false_when_2fa_enabled() {
		update_option( Two_Factor_Onboarding::ENFORCEMENT_METHOD_OPTION_KEY, Two_Factor_Onboarding::METHOD_ENROLLMENT );
		update_option( 'two_factor_enforced_roles', array( 'subscriber' ) );

		$user_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		update_user_meta( $user_id, Two_Factor_Core::ENABLED_PROVIDERS_USER_META_KEY, array( 'Two_Factor_Totp' ) );

		$this->assertFalse( Two_Factor_Onboarding::is_user_pending( $user_id ) );
	}

	/**
	 * Test is_user_pending returns false when user doesn't have enforced role.
	 *
	 * @return void
	 */
	public function test_is_user_pending_false_when_not_enforced() {
		update_option( Two_Factor_Onboarding::ENFORCEMENT_METHOD_OPTION_KEY, Two_Factor_Onboarding::METHOD_ENROLLMENT );
		update_option( 'two_factor_enforced_roles', array( 'editor' ) );

		$user_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );

		$this->assertFalse( Two_Factor_Onboarding::is_user_pending( $user_id ) );
	}

	/**
	 * Test is_user_pending returns true for pending user in enrollment mode.
	 *
	 * @return void
	 */
	public function test_is_user_pending_returns_true_for_pending_user() {
		update_option( Two_Factor_Onboarding::ENFORCEMENT_METHOD_OPTION_KEY, Two_Factor_Onboarding::METHOD_ENROLLMENT );
		update_option( 'two_factor_enforced_roles', array( 'subscriber' ) );

		$user_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );

		$this->assertTrue( Two_Factor_Onboarding::is_user_pending( $user_id ) );
	}

	/**
	 * Test get_setup_page_url returns valid admin URL.
	 *
	 * @return void
	 */
	public function test_get_setup_page_url() {
		$url = Two_Factor_Onboarding::get_setup_page_url();
		// The setup screen is a submenu of the Dashboard (index.php).
		$this->assertStringContainsString( 'index.php', $url );
		$this->assertStringContainsString( 'page=two-factor-setup', $url );
	}

	/**
	 * Test rest authentication error for pending users.
	 *
	 * @return void
	 */
	public function test_rest_authentication_error_for_pending_user() {
		update_option( Two_Factor_Onboarding::ENFORCEMENT_METHOD_OPTION_KEY, Two_Factor_Onboarding::METHOD_ENROLLMENT );

		// Create a user without 2FA enabled.
		$user_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		update_option( 'two_factor_enforced_roles', array( 'subscriber' ) );

		// Mock logged in state.
		wp_set_current_user( $user_id );

		$result = Two_Factor_Onboarding::filter_rest_authentication_errors( true );
		$this->assertWPError( $result );
		$this->assertSame( 'two_factor_enrollment_pending', $result->get_error_code() );
	}

	/**
	 * Test rest authentication passes for non-enforced users.
	 *
	 * @return void
	 */
	public function test_rest_authentication_passes_for_non_enforced_user() {
		update_option( Two_Factor_Onboarding::ENFORCEMENT_METHOD_OPTION_KEY, Two_Factor_Onboarding::METHOD_ENROLLMENT );

		// Create a user not in enforced role.
		$user_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		update_option( 'two_factor_enforced_roles', array( 'editor' ) );

		wp_set_current_user( $user_id );

		$result = Two_Factor_Onboarding::filter_rest_authentication_errors( true );
		$this->assertTrue( $result );
	}
}