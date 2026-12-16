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
				max-width: 640px;
			}
			.two-factor-onboarding h1 {
				margin-bottom: 1em;
			}
			.two-factor-onboarding .why-youre-here {
				background-color: #e7f3ff;
				border: 1px solid #b8daff;
				border-radius: 4px;
				padding: 1em;
				margin-bottom: 1.5em;
			}
			.two-factor-onboarding .why-youre-here p {
				margin: 0.25em 0;
			}
			.two-factor-onboarding .two-factor-methods-table th {
				padding: 0.75em 0;
				border-bottom: 1px solid #ccd0d4;
			}
			.two-factor-onboarding .provider-info {
				display: block;
			}
			.two-factor-onboarding .provider-label {
				font-weight: 600;
				font-size: 1.05em;
				margin-bottom: 0.25em;
			}
			.two-factor-onboarding .provider-desc {
				color: #646970;
				font-size: 0.9em;
				margin-bottom: 0.5em;
			}
			.two-factor-onboarding .provider-checkbox {
				font-weight: 400;
				margin-top: 0.25em;
				margin-bottom: 0.25em;
			}
			.two-factor-onboarding .provider-state {
				padding: 0.2em 0.5em;
				border-radius: 3px;
				font-size: 0.8em;
				font-weight: 500;
				margin-left: 0.5em;
				vertical-align: middle;
			}
			.two-factor-onboarding .state-enabled {
				background-color: #d4edda;
				color: #155724;
			}
			.two-factor-onboarding .state-not-set {
				background-color: #f8d7da;
				color: #721c24;
			}
			.two-factor-onboarding .state-configured {
				background-color: #fff3cd;
				color: #856404;
			}
			.two-factor-onboarding .backup-codes-box {
				background-color: #f6f7f7;
				border: 1px solid #ccd0d4;
				border-radius: 4px;
				padding: 1em 1.25em;
				margin-top: 1.5em;
			}
			.two-factor-onboarding .backup-codes-box h3 {
				margin-top: 0;
			}
			.two-factor-onboarding .backup-codes-list {
				font-family: Consolas, Monaco, 'Courier New', monospace;
				font-size: 0.95em;
				background: #fff;
				border: 1px solid #dcdcde;
				padding: 0.75em 1em;
				border-radius: 3px;
				margin: 0.75em 0;
				line-height: 1.6;
			}
			.two-factor-onboarding .backup-codes-list code {
				display: inline-block;
				width: 45%;
				margin: 0.15em 0;
			}
			.two-factor-onboarding .backup-codes-ack {
				margin-top: 1em;
				padding-top: 0.75em;
				border-top: 1px solid #dcdcde;
			}
			.two-factor-onboarding .totp-setup {
				margin-top: 1em;
				padding: 1em 1.25em;
				background: #f6f7f7;
				border: 1px solid #ccd0d4;
				border-radius: 4px;
			}
			.two-factor-onboarding .totp-setup h3 {
				margin-top: 0;
			}
			.two-factor-onboarding .totp-key-display {
				font-family: Consolas, Monaco, 'Courier New', monospace;
				font-size: 0.95em;
				background: #fff;
				border: 1px solid #dcdcde;
				padding: 0.5em 0.75em;
				border-radius: 3px;
				word-break: break-all;
				margin: 0.5em 0;
			}
			.two-factor-onboarding .totp-form-field {
				display: flex;
				flex-direction: column;
				gap: 0.5em;
				margin-top: 0.75em;
			}
			.two-factor-onboarding .totp-form-field input[type="text"] {
				width: 180px;
			}
			.two-factor-onboarding .setup-error {
				background-color: #fcf9f8;
				border-left: 4px solid #d63638;
				padding: 0.6em 1em;
				margin-bottom: 1em;
			}
		</style>
		<?php
	}

	/**
	 * Save the provider selection made on the setup screen.
	 *
	 * Handles two distinct POST payloads:
	 * - The provider-selection form (provider checkboxes + backup-codes ack)
	 * - The TOTP verification form (auth code + hidden key)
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

		$user = get_user_by( 'id', $user_id );

		// Branch 1: TOTP verification form (auth code + key present).
		if ( isset( $_POST['totp_auth_code'] ) && isset( $_POST['totp_key'] ) ) {
			self::handle_totp_verify( $user_id, $user );
			return;
		}

		// Branch 2: Provider selection form.
		$posted_providers = isset( $_POST[ Two_Factor_Core::ENABLED_PROVIDERS_USER_META_KEY ] ) && is_array( $_POST[ Two_Factor_Core::ENABLED_PROVIDERS_USER_META_KEY ] )
			? array_map( 'sanitize_text_field', wp_unslash( $_POST[ Two_Factor_Core::ENABLED_PROVIDERS_USER_META_KEY ] ) )
			: array();

		// Handover gate: when the Backup Codes provider is being enabled and
		// its codes are currently visible on the setup screen (the session
		// transient is only set when the codes are displayed), require an
		// explicit acknowledgment before continuing. This runs before the
		// TOTP redirect so the gate covers the TOTP path as well.
		if ( in_array( 'Two_Factor_Backup_Codes', $posted_providers, true ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$codes_shown = (bool) get_transient( 'two-factor-onboarding-backup-codes-' . $user_id );
			if ( $codes_shown && empty( $_POST['backup_codes_acknowledged'] ) ) {
				$redirect = add_query_arg( 'backup_codes_ack', '1', self::get_setup_page_url() );
				wp_safe_redirect( $redirect );
				exit;
			}
		}

		// If TOTP is selected but not yet configured, generate a key and redirect to the TOTP setup screen.
		// This must happen BEFORE user_two_factor_options_update(), which silently removes
		// unconfigured providers from the enabled list.
		$totp_provider = Two_Factor_Totp::get_instance();
		$totp_selected = in_array( 'Two_Factor_Totp', $posted_providers, true );

		if ( $totp_selected && ! $totp_provider->is_available_for_user( $user ) ) {
			$totp_key = Two_Factor_Totp::generate_key();
			set_transient( 'two-factor-totp-setup-' . $user_id, $totp_key, 300 );

			// Remember the other selected providers so handle_totp_verify() can enable them.
			$other_providers = array_values( array_diff( $posted_providers, array( 'Two_Factor_Totp' ) ) );
			set_transient( 'two-factor-totp-setup-selected-' . $user_id, $other_providers, 300 );

			$redirect = add_query_arg( 'totp_needs_setup', '1', self::get_setup_page_url() );
			wp_safe_redirect( $redirect );
			exit;
		}

		// Ensure backup codes are generated before the options update, so the
		// Backup Codes provider passes its is_available_for_user() check.
		if ( in_array( 'Two_Factor_Backup_Codes', $posted_providers, true ) ) {
			if ( 0 === Two_Factor_Backup_Codes::codes_remaining_for_user( $user ) ) {
				$backup_provider = Two_Factor_Backup_Codes::get_instance();
				$backup_provider->generate_codes(
					$user,
					array(
						'number' => Two_Factor_Backup_Codes::NUMBER_OF_CODES,
						'method' => 'replace',
					)
				);
			}
		}

		// Persist the provider selection.
		Two_Factor_Core::user_two_factor_options_update( $user_id );

		$pending = self::is_user_pending( $user_id );
		$redirect = $pending ? self::get_setup_page_url() : admin_url();

		wp_safe_redirect( add_query_arg( 'two-factor-setup', $pending ? 'incomplete' : 'complete', $redirect ) );
		exit;
	}

	/**
	 * Handle TOTP verification during onboarding setup.
	 *
	 * Validates the 6-digit code against the generated key, saves the key,
	 * enables the TOTP provider, and redirects back to the setup flow.
	 *
	 * @since 0.18.0
	 *
	 * @param int     $user_id The user ID.
	 * @param WP_User $user    The user object.
	 * @return void
	 */
	private static function handle_totp_verify( $user_id, $user ) {
		$totp_key  = isset( $_POST['totp_key'] ) ? sanitize_text_field( wp_unslash( $_POST['totp_key'] ) ) : '';
		$auth_code = isset( $_POST['totp_auth_code'] ) ? preg_replace( '/\s+/', '', sanitize_text_field( wp_unslash( $_POST['totp_auth_code'] ) ) ) : '';

		$totp_error_url = add_query_arg(
			array(
				'totp_error'      => '1',
				'totp_needs_setup' => '1',
			),
			self::get_setup_page_url()
		);

		if ( empty( $totp_key ) || empty( $auth_code ) ) {
			wp_safe_redirect( $totp_error_url );
			exit;
		}

		$totp_provider = Two_Factor_Totp::get_instance();

		if ( ! $totp_provider->is_valid_authcode( $totp_key, $auth_code ) ) {
			wp_safe_redirect( $totp_error_url );
			exit;
		}

		// Valid code: save the key and enable the TOTP provider.
		$totp_provider->set_user_totp_key( $user_id, $totp_key );
		Two_Factor_Core::enable_provider_for_user( $user_id, 'Two_Factor_Totp' );

		// Also enable any other providers the user selected on the previous form.
		// The TOTP form only carries the auth code and key, not the full provider list.
		// We rely on the transient to remember which providers were selected.
		$selected_providers = get_transient( 'two-factor-totp-setup-selected-' . $user_id );
		if ( ! empty( $selected_providers ) && is_array( $selected_providers ) ) {
			foreach ( $selected_providers as $provider_key ) {
				if ( 'Two_Factor_Totp' !== $provider_key ) {
					Two_Factor_Core::enable_provider_for_user( $user_id, $provider_key );
				}
			}
		}

		// Clear transients.
		delete_transient( 'two-factor-totp-setup-' . $user_id );
		delete_transient( 'two-factor-totp-setup-selected-' . $user_id );

		$pending = self::is_user_pending( $user_id );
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

		$user      = wp_get_current_user();
		$providers = Two_Factor_Core::get_supported_providers_for_user( $user->ID );
		$enabled_providers = Two_Factor_Core::get_enabled_providers_for_user( $user->ID );

		// Get the primary provider that would be used.
		$primary_provider = Two_Factor_Core::get_primary_provider_for_user( $user );
		$primary_provider_key = ( $primary_provider && ! is_wp_error( $primary_provider ) ) ? $primary_provider->get_key() : null;

		// Check for TOTP setup needed (redirected back after TOTP config submission).
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Reading the requested screen state.
		$totp_needs_setup = isset( $_GET['totp_needs_setup'] );
		$totp_key         = '';
		if ( $totp_needs_setup ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$totp_key = isset( $_GET['totp_key'] ) ? sanitize_text_field( wp_unslash( $_GET['totp_key'] ) ) : '';
			if ( empty( $totp_key ) ) {
				$totp_key = (string) get_transient( 'two-factor-totp-setup-' . $user->ID );
			}
			if ( empty( $totp_key ) ) {
				$totp_key = Two_Factor_Totp::generate_key();
				set_transient( 'two-factor-totp-setup-' . $user->ID, $totp_key, 300 );
			}
		}

		// Check for TOTP error.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$totp_error = isset( $_GET['totp_error'] );

		// Check for a missing backup-codes acknowledgment.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$backup_ack_error = isset( $_GET['backup_codes_ack'] );

		// Backup codes: generate on first visit, cache plaintext in a transient for the session.
		$backup_codes           = array();
		$show_backup_codes      = false;
		$backup_codes_transient = 'two-factor-onboarding-backup-codes-' . $user->ID;
		$existing_codes         = get_user_meta( $user->ID, Two_Factor_Backup_Codes::BACKUP_CODES_META_KEY, true );

		if ( ! $totp_needs_setup ) {
			if ( empty( $existing_codes ) || ! is_array( $existing_codes ) ) {
				// No codes yet: generate and cache the plaintext for this session.
				$backup_provider = Two_Factor_Backup_Codes::get_instance();
				$backup_codes    = $backup_provider->generate_codes(
					$user,
					array(
						'number' => Two_Factor_Backup_Codes::NUMBER_OF_CODES,
						'method' => 'replace',
					)
				);
				set_transient( $backup_codes_transient, $backup_codes, 300 );
				$show_backup_codes = true;
			} else {
				// Codes exist: try to retrieve the plaintext from the session transient.
				$cached = get_transient( $backup_codes_transient );
				if ( ! empty( $cached ) && is_array( $cached ) ) {
					$backup_codes      = $cached;
					$show_backup_codes = true;
				}
				// If the transient has expired, the plaintext is no longer available.
				// The user can regenerate from their profile.
			}
		}

		// Check for provider errors.
		$provider_errors = self::get_profile_errors();
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Set Up Two-Factor Authentication', 'two-factor' ); ?></h1>

			<div class="two-factor-onboarding">

				<?php if ( ! $totp_needs_setup ) : ?>

					<!-- Provider selection screen -->

					<?php
					// phpcs:ignore WordPress.Security.NonceVerification.Recommended
					if ( isset( $_GET['two-factor-setup'] ) && 'incomplete' === $_GET['two-factor-setup'] ) :
					?>
						<div class="notice notice-warning">
							<p><?php esc_html_e( 'Please enable at least one two-factor provider and configure it.', 'two-factor' ); ?></p>
						</div>
					<?php endif; ?>

					<div class="why-youre-here">
						<p><strong><?php esc_html_e( 'Why you\'re here:', 'two-factor' ); ?></strong></p>
						<p><?php esc_html_e( 'Your role requires two-factor authentication to protect your account. Choose your authentication methods below.', 'two-factor' ); ?></p>
					</div>

					<?php if ( ! empty( $provider_errors ) ) : ?>
						<?php foreach ( $provider_errors as $error ) : ?>
							<div class="setup-error">
								<?php echo esc_html( $error->get_error_message() ); ?>
							</div>
						<?php endforeach; ?>
					<?php endif; ?>

					<form method="post" action="">
						<?php wp_nonce_field( 'user_two_factor_options', '_nonce_user_two_factor_options' ); ?>

						<table class="form-table two-factor-methods-table" role="presentation">
							<tbody>
								<?php foreach ( $providers as $provider_key => $instance ) : ?>
									<?php
									$is_primary   = ( $primary_provider_key && $provider_key === $primary_provider_key );
									$is_enabled   = in_array( $provider_key, $enabled_providers, true );
									$is_available = $instance->is_available_for_user( $user );

									// Backup codes handover: when the codes are being
									// displayed on this screen, the Backup Codes provider
									// is enabled by default, so pre-check its row. The
									// user can opt out by unchecking it.
									$prechecked = $is_enabled || ( 'Two_Factor_Backup_Codes' === $provider_key && $show_backup_codes );

									$state_class = 'state-not-set';
									$state_text  = __( 'Not set', 'two-factor' );
									if ( $is_enabled && $is_available ) {
										$state_class = 'state-enabled';
										$state_text  = __( 'Enabled', 'two-factor' );
									} elseif ( $is_enabled ) {
										$state_class = 'state-configured';
										$state_text  = __( 'Configured', 'two-factor' );
									}
									?>
									<tr>
										<th scope="row">
											<div class="provider-info">
												<div class="provider-label">
													<?php echo esc_html( $instance->get_label() ); ?>
													<?php if ( $is_primary ) : ?>
														<strong class="description"><?php esc_html_e( 'Primary', 'two-factor' ); ?></strong>
													<?php endif; ?>
													<span class="provider-state <?php echo esc_attr( $state_class ); ?>">
														<?php echo esc_html( $state_text ); ?>
													</span>
												</div>
												<div class="provider-desc">
													<?php echo esc_html( self::get_provider_description( $instance ) ); ?>
												</div>
												<label class="two-factor-method-label provider-checkbox">
													<input type="checkbox"
														name="<?php echo esc_attr( Two_Factor_Core::ENABLED_PROVIDERS_USER_META_KEY ); ?>[]"
														value="<?php echo esc_attr( $provider_key ); ?>"
														<?php checked( $prechecked ); ?>>
													<?php esc_html_e( 'Enable', 'two-factor' ); ?>
												</label>
											</div>
										</th>
									</tr>
								<?php endforeach; ?>
							</tbody>
						</table>


					<?php if ( $show_backup_codes && ! empty( $backup_codes ) ) : ?>
						<div class="backup-codes-box">
							<h3><?php esc_html_e( 'Backup Codes', 'two-factor' ); ?></h3>
							<p><?php esc_html_e( 'Save these codes in a secure location. You will need one to log in if you lose access to your authenticator app.', 'two-factor' ); ?></p>

							<div class="backup-codes-list">
								<?php foreach ( $backup_codes as $code ) : ?>
									<code><?php echo esc_html( $code ); ?></code>
								<?php endforeach; ?>
							</div>

							<p><strong><?php esc_html_e( 'Warning: These codes can only be used once. Make sure to save them now.', 'two-factor' ); ?></strong></p>

							<?php if ( $backup_ack_error ) : ?>
								<div class="setup-error">
									<p><?php esc_html_e( 'Please confirm that you have saved your backup codes before continuing.', 'two-factor' ); ?></p>
								</div>
							<?php endif; ?>

							<div class="backup-codes-ack">
								<label>
									<input type="checkbox"
										name="backup_codes_acknowledged"
										value="1">
									<?php esc_html_e( 'I\'ve saved these backup codes and kept them in a secure location.', 'two-factor' ); ?>
								</label>
							</div>
						</div>
					<?php endif; ?>

						<?php submit_button( __( 'Continue', 'two-factor' ), 'primary', 'two_factor_setup_submit' ); ?>
					</form>

				<?php else : ?>

					<!-- TOTP setup screen -->

					<?php if ( $totp_error ) : ?>
						<div class="setup-error">
							<p><?php esc_html_e( 'Invalid authentication code. Please try again.', 'two-factor' ); ?></p>
						</div>
					<?php endif; ?>

					<div class="totp-setup">
						<h3><?php esc_html_e( 'Set Up Authenticator App', 'two-factor' ); ?></h3>
						<p><?php esc_html_e( 'Scan the QR code below with your authenticator app, then enter the 6-digit code it generates to verify.', 'two-factor' ); ?></p>

						<form method="post" action="">
							<?php wp_nonce_field( 'user_two_factor_options', '_nonce_user_two_factor_options' ); ?>

							<?php if ( $totp_key ) : ?>
								<?php $otpauth_url = Two_Factor_Totp::generate_qr_code_url( $user, $totp_key ); ?>
								<p>
									<strong><?php esc_html_e( 'Secret Key:', 'two-factor' ); ?></strong>
									<span class="totp-key-display"><?php echo esc_html( $totp_key ); ?></span>
								</p>
								<p class="description">
									<?php esc_html_e( 'If you cannot scan the QR code, add the secret key above manually in your authenticator app.', 'two-factor' ); ?>
								</p>
							<?php endif; ?>

							<div class="totp-form-field">
								<label for="totp_auth_code">
									<?php esc_html_e( 'Authentication code from your app:', 'two-factor' ); ?>
								</label>
								<input type="text"
									id="totp_auth_code"
									name="totp_auth_code"
									autocomplete="one-time-code"
									inputmode="numeric"
									placeholder="<?php esc_attr_e( 'e.g. 123456', 'two-factor' ); ?>"
									pattern="[0-9]{6}"
									required>
							</div>

							<input type="hidden" name="totp_key" value="<?php echo esc_attr( $totp_key ); ?>">
							<p>
								<input type="submit" class="button button-primary" value="<?php esc_attr_e( 'Verify &amp; Continue', 'two-factor' ); ?>" name="two_factor_setup_submit">
							</p>
						</form>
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

	/**
	 * Get a one-line description for a two-factor provider.
	 *
	 * @since 0.18.0
	 *
	 * @param Two_Factor_Provider $provider The provider instance.
	 * @return string The description text.
	 */
	private static function get_provider_description( $provider ) {
		$provider_class = get_class( $provider );

		$descriptions = array(
			'Two_Factor_Email'          => __( 'Receive a code via email. Ideal for users who may not have a smartphone.', 'two-factor' ),
			'Two_Factor_Totp'           => __( 'Use an authenticator app like Google Authenticator or Microsoft Authenticator.', 'two-factor' ),
			'Two_Factor_Backup_Codes'   => __( 'Use one-time codes saved in advance if you lose access to other methods.', 'two-factor' ),
			'Two_Factor_Recovery_Keys'  => __( 'Use a FIDO2 security key or other hardware device. Requires a hardware key.', 'two-factor' ),
		);

		if ( isset( $descriptions[ $provider_class ] ) ) {
			return $descriptions[ $provider_class ];
		}

		return __( 'Two-factor authentication method.', 'two-factor' );
	}

	/**
	 * Get stored profile errors.
	 *
	 * Uses reflection because the errors are stored in a private static property
	 * on Two_Factor_Core and there is no public accessor.
	 *
	 * @since 0.18.0
	 *
	 * @return array Array of WP_Error objects keyed by error code.
	 */
	private static function get_profile_errors() {
		try {
			$reflection = new ReflectionClass( 'Two_Factor_Core' );
			$property   = $reflection->getProperty( 'profile_errors' );
			$property->setAccessible( true );

			return $property->getValue();
		} catch ( ReflectionException $e ) {
			return array();
		}
	}
}
