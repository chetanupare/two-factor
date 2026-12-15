<?php
/**
 * Enrollment onboarding for enforced users.
 *
 * When enforcement uses the enrollment method, users in an enforced role who have not
 * configured a provider yet are sent to a dedicated setup screen and kept there until
 * they have enabled a second factor.
 *
 * @package Two_Factor
 *
 * @since 0.18.0
 */

/**
 * Class for the enrollment onboarding flow.
 *
 * @package Two_Factor
 *
 * @since 0.18.0
 */
class Two_Factor_Onboarding {

	/**
	 * The site option holding the enforcement method.
	 *
	 * @since 0.18.0
	 *
	 * @var string
	 */
	const ENFORCEMENT_METHOD_OPTION_KEY = 'two_factor_enforcement_method';

	/**
	 * Enforcement method that challenges unenrolled users with an email code.
	 *
	 * @since 0.18.0
	 *
	 * @var string
	 */
	const METHOD_EMAIL = 'email';

	/**
	 * Enforcement method that requires users to configure a provider themselves.
	 *
	 * @since 0.18.0
	 *
	 * @var string
	 */
	const METHOD_ENROLLMENT = 'enrollment';

	/**
	 * Slug of the setup screen.
	 *
	 * @since 0.18.0
	 *
	 * @var string
	 */
	const PAGE_SLUG = 'two-factor-setup';

	/**
	 * Set up the hooks for the onboarding flow.
	 *
	 * @since 0.18.0
	 *
	 * @return void
	 */
	public static function add_hooks() {
		add_action( 'admin_menu', array( __CLASS__, 'add_setup_page' ) );
		add_action( 'admin_init', array( __CLASS__, 'redirect_to_setup_page' ), 1 );
		add_action( 'admin_notices', array( __CLASS__, 'render_pending_notice' ) );
		add_action( 'admin_notices', array( __CLASS__, 'render_completion_notice' ) );
		add_filter( 'login_redirect', array( __CLASS__, 'filter_login_redirect' ), 10, 3 );
		add_filter( 'rest_authentication_errors', array( __CLASS__, 'filter_rest_authentication_errors' ), 20 );
	}

	/**
	 * Get the configured enforcement method.
	 *
	 * @since 0.18.0
	 *
	 * @return string Either self::METHOD_EMAIL or self::METHOD_ENROLLMENT.
	 */
	public static function get_enforcement_method() {
		$method = get_option( self::ENFORCEMENT_METHOD_OPTION_KEY, self::METHOD_EMAIL );

		return self::METHOD_ENROLLMENT === $method ? self::METHOD_ENROLLMENT : self::METHOD_EMAIL;
	}

	/**
	 * Whether enforcement requires users to configure a provider themselves.
	 *
	 * @since 0.18.0
	 *
	 * @return bool
	 */
	public static function is_enrollment_required() {
		return self::METHOD_ENROLLMENT === self::get_enforcement_method();
	}

	/**
	 * Whether a user still has to complete the enrollment.
	 *
	 * @since 0.18.0
	 *
	 * @param int|WP_User|null $user Optional. User to check. Defaults to the current user.
	 * @return bool
	 */
	public static function is_user_pending( $user = null ) {
		$user = Two_Factor_Core::fetch_user( $user );

		if ( ! $user ) {
			return false;
		}

		// In enrollment mode, a user is pending if:
		// - enrollment is required
		// - user has an enforced role
		// - user has no stored providers (i.e., hasn't self-enrolled yet)
		// Note: We check stored providers directly, because the enforcement filter (two_factor_enforce_for_user)
		// may add Email as a provider for login challenges, but that doesn't count as self-enrollment.
		$stored_providers = get_user_meta( $user->ID, Two_Factor_Core::ENABLED_PROVIDERS_USER_META_KEY, true );
		$has_stored_providers = ! empty( $stored_providers );

		$pending = self::is_enrollment_required()
			&& two_factor_user_has_enforced_role( $user->ID )
			&& ! $has_stored_providers;

		/**
		 * Filter whether a user still has to complete the Two-Factor enrollment.
		 *
		 * @since 0.18.0
		 *
		 * @param bool    $pending Whether the enrollment is still pending.
		 * @param WP_User $user    The user being checked.
		 */
		return (bool) apply_filters( 'two_factor_onboarding_is_user_pending', $pending, $user );
	}

	/**
	 * Get the URL of the setup screen.
	 *
	 * @since 0.18.0
	 *
	 * @return string
	 */
	public static function get_setup_page_url() {
		return add_query_arg( 'page', self::PAGE_SLUG, admin_url( 'index.php' ) );
	}

	/**
	 * Render a notice on the Dashboard when enrollment is pending.
	 *
	 * @since 0.18.0
	 *
	 * @return void
	 */
	public static function render_pending_notice() {
		if ( ! is_user_logged_in() ) {
			return;
		}

		if ( ! self::is_user_pending() ) {
			return;
		}

		$url = self::get_setup_page_url();
		?>
		<div class="notice notice-warning two-factor-onboarding-pending">
			<p>
				<?php esc_html_e( 'Two-Factor authentication is required for your account. Please complete setup:', 'two-factor' ); ?>
			</p>
			<p>
				<a href="<?php echo esc_url( $url ); ?>" class="button button-primary">
					<?php esc_html_e( 'Set Up Two-Factor Authentication', 'two-factor' ); ?>
				</a>
			</p>
		</div>
		<?php
	}

	/**
	 * Show a success notice on the dashboard after enrollment is completed.
	 *
	 * The setup screen is unregistered once the user is no longer pending, so the
	 * completion notice is rendered on the dashboard instead, keyed off the
	 * ?two-factor-setup=complete query argument set by the submit handler.
	 *
	 * @since 0.18.0
	 *
	 * @return void
	 */
	public static function render_completion_notice() {
		if ( ! isset( $_GET['two-factor-setup'] ) || 'complete' !== sanitize_key( wp_unslash( $_GET['two-factor-setup'] ) ) ) {
			return;
		}

		if ( ! is_user_logged_in() || self::is_user_pending() ) {
			return;
		}

		$providers = Two_Factor_Core::get_available_providers_for_user( get_current_user_id() );
		?>
		<div class="notice notice-success is-dismissible two-factor-onboarding-complete">
			<p>
				<?php esc_html_e( 'Two-Factor authentication has been set up successfully! Your account is now protected.', 'two-factor' ); ?>
			</p>
			<?php if ( ! empty( $providers ) ) : ?>
				<p>
					<?php
					$labels = array_map(
						static function ( $provider ) {
							return $provider->get_label();
						},
						$providers
					);
					printf(
						/* translators: %s: comma-separated list of enabled provider labels. */
						esc_html__( 'Active method(s): %s. You can add or change methods any time from your profile.', 'two-factor' ),
						esc_html( implode( ', ', $labels ) )
					);
					?>
				</p>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Register the setup screen.
	 *
	 * The screen is listed under Dashboard while the enrollment is pending, so that users
	 * who navigate away can find their way back to it.
	 *
	 * @since 0.18.0
	 *
	 * @return void
	 */
	public static function add_setup_page() {
		if ( ! self::is_user_pending() ) {
			return;
		}

		$hook = add_submenu_page(
			'index.php',
			__( 'Two-Factor Setup', 'two-factor' ),
			__( 'Two-Factor Setup', 'two-factor' ),
			'read',
			self::PAGE_SLUG,
			array( __CLASS__, 'render_setup_page' )
		);

		add_action( 'load-' . $hook, array( __CLASS__, 'handle_setup_page_submit' ) );
		add_action( 'admin_head-' . $hook, array( __CLASS__, 'print_setup_page_styles' ) );
	}

	/**
	 * Whether the current request is the setup screen.
	 *
	 * @since 0.18.0
	 *
	 * @return bool
	 */
	public static function is_setup_page() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Reading the requested screen, not processing input.
		return isset( $_GET['page'] ) && self::PAGE_SLUG === sanitize_key( wp_unslash( $_GET['page'] ) );
	}

	/**
	 * Print styles for the setup page.
	 *
	 * @since 0.18.0
	 *
	 * @return void
	 */
	public static function print_setup_page_styles() {
		?>
		<style>
			.two-factor-onboarding {
				max-width: 600px;
				margin: 2em auto;
				padding: 1.5em;
			}
			.two-factor-onboarding h1 {
				margin-bottom: 1em;
			}
			.two-factor-onboarding .provider-list {
				margin: 1em 0;
			}
			.two-factor-onboarding .provider-item {
				padding: 0.75em;
				border: 1px solid #ccd0d4;
				margin-bottom: 0.5em;
				background: #f6f7f7;
			}
			.two-factor-onboarding .two-factor-method-label {
				font-weight: bold;
			}
		</style>
		<?php
	}

	/**
	 * Save the provider selection made on the setup screen.
	 *
	 * The providers themselves are configured through their own REST endpoints; this only
	 * persists which of them the user turned on, the same way the profile screen does.
	 *
	 * @since 0.18.0
	 *
	 * @return void
	 */
	public static function handle_setup_page_submit() {
		if ( ! isset( $_POST['two_factor_setup_submit'] ) ) {
			return;
		}

		check_admin_referer( 'user_two_factor_options', '_nonce_user_two_factor_options' );

		$user_id = get_current_user_id();

		if ( ! $user_id ) {
			return;
		}

		Two_Factor_Core::user_two_factor_options_update( $user_id );

		$pending = self::is_user_pending( $user_id );

		// Pending users return to the setup form (with a warning notice);
		// completed users go to the dashboard, which shows the success notice.
		$redirect = $pending ? self::get_setup_page_url() : admin_url();

		wp_safe_redirect( add_query_arg( 'two-factor-setup', $pending ? 'incomplete' : 'complete', $redirect ) );
		exit;
	}

	/**
	 * Render the setup screen.
	 *
	 * @since 0.18.0
	 *
	 * @return void
	 */
	public static function render_setup_page() {
		if ( ! self::is_user_pending() ) {
			wp_safe_redirect( admin_url() );
			exit;
		}

		$user = wp_get_current_user();
		$providers = Two_Factor_Core::get_supported_providers_for_user( $user->ID );

		// Get the primary provider that would be used.
		$primary_provider = Two_Factor_Core::get_provider_for_user( $user );
		$primary_provider_key = $primary_provider ? get_class( $primary_provider ) : null;
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Set Up Two-Factor Authentication', 'two-factor' ); ?></h1>

			<div class="two-factor-onboarding">
				<?php if ( isset( $_GET['two-factor-setup'] ) ) : ?>
					<?php if ( 'complete' === $_GET['two-factor-setup'] ) : ?>
						<div class="updated notice-success">
							<p><?php esc_html_e( 'Two-Factor authentication has been set up successfully! You will be prompted to enable backup codes.', 'two-factor' ); ?></p>
						</div>
					<?php elseif ( 'incomplete' === $_GET['two-factor-setup'] ) : ?>
						<div class="notice notice-warning">
							<p><?php esc_html_e( 'Please enable at least one two-factor provider and configure it.', 'two-factor' ); ?></p>
						</div>
					<?php endif; ?>
				<?php endif; ?>

				<p><?php esc_html_e( 'Two-Factor Authentication (2FA) adds an extra layer of security to your account. Please choose and configure at least one method:', 'two-factor' ); ?></p>

				<form method="post" action="">
					<?php wp_nonce_field( 'user_two_factor_options', '_nonce_user_two_factor_options' ); ?>

					<table class="form-table two-factor-methods-table" role="presentation">
						<tbody>
							<?php foreach ( $providers as $provider_key => $instance ) : ?>
								<?php
								$primary_class = $primary_provider_key ?? '';
								$is_primary = $provider_key === $primary_class;
								?>
								<tr>
									<th scope="row">
										<?php echo esc_html( $instance->get_label() ); ?>
										<?php if ( $is_primary ) : ?>
											<strong class="description"><?php esc_html_e( 'Primary', 'two-factor' ); ?></strong>
										<?php endif; ?>
									</th>
									<td>
										<label class="two-factor-method-label">
											<input type="checkbox"
												name="<?php echo esc_attr( Two_Factor_Core::ENABLED_PROVIDERS_USER_META_KEY ); ?>[]"
												value="<?php echo esc_attr( $provider_key ); ?>"
												<?php checked( in_array( $provider_key, Two_Factor_Core::get_enabled_providers_for_user( $user->ID ), true ) ); ?>>
											<?php esc_html_e( 'Enable', 'two-factor' ); ?>
										</label>
									</td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>

					<?php submit_button( __( 'Continue', 'two-factor' ), 'primary', 'two_factor_setup_submit' ); ?>
				</form>

				<?php
				// Show backup codes notice after enrollment.
				$enabled_providers = Two_Factor_Core::get_enabled_providers_for_user( $user->ID );
				if ( ! empty( $enabled_providers ) && ! in_array( 'Two_Factor_Backup_Codes', $enabled_providers, true ) ) :
				?>
					<div class="notice notice-info">
						<p>
							<?php esc_html_e( 'Recommended: Enable Backup Codes for recovery access.', 'two-factor' ); ?>
						</p>
					</div>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}

	/**
	 * Redirect pending users to the setup page.
	 *
	 * @since 0.18.0
	 *
	 * @return void
	 */
	public static function redirect_to_setup_page() {
		// Skip if not on a login page or in AJAX/REST context.
		if ( wp_doing_ajax() || wp_doing_cron() || defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			return;
		}

		if ( ! is_user_logged_in() ) {
			return;
		}

		if ( ! self::is_user_pending() ) {
			return;
		}

		// Don't redirect if already on the setup page.
		if ( self::is_setup_page() ) {
			return;
		}

		// Don't redirect when accessing the settings page.
		$current_page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		if ( 'two-factor-settings' === $current_page ) {
			return;
		}

		// Only redirect on the main login page (identified by absence of a page param or specific login pages).
		if ( ! empty( $current_page ) ) {
			return;
		}

		$setup_url = self::get_setup_page_url();
		wp_redirect( $setup_url );
		exit;
	}

	/**
	 * Filter login redirect to send pending users to the setup page.
	 *
	 * @since 0.18.0
	 *
	 * @param string $redirect_to The redirect target.
	 * @param string $requested_redirect_to The requested redirect target.
	 * @param WP_User $user The user being logged in.
	 * @return string
	 */
	public static function filter_login_redirect( $redirect_to, $requested_redirect_to, $user ) {
		if ( ! $user instanceof WP_User ) {
			return $redirect_to;
		}

		if ( self::is_enrollment_required() && self::is_user_pending( $user ) ) {
			return self::get_setup_page_url();
		}

		return $redirect_to;
	}

	/**
	 * Block REST API authentication for pending users.
	 *
	 * @since 0.18.0
	 *
	 * @param WP_Error|true $result The result of REST authentication.
	 * @return WP_Error|true
	 */
	public static function filter_rest_authentication_errors( $result ) {
		if ( ! is_user_logged_in() ) {
			return $result;
		}

		if ( ! self::is_enrollment_required() ) {
			return $result;
		}

		if ( self::is_user_pending() ) {
			return new WP_Error(
				'two_factor_enrollment_pending',
				__( 'Two-Factor authentication setup is required. Please log in via the web interface to complete setup.', 'two-factor' ),
				array( 'status' => 401 )
			);
		}

		return $result;
	}
}