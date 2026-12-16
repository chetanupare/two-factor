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

		wp_safe_redirect( self::get_setup_page_url() );
		exit;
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
			/* Hide WP Admin chrome for standalone page */
			#adminmenuback,
			#adminmenuwrap,
			#wpadminbar,
			#wpfooter,
			#screen-meta,
			#contextual-help-wrap {
				display: none !important;
			}

			/* Standalone page body */
			body.two-factor-setup-page {
				background: #f0f0f1;
				min-height: 100vh;
				margin: 0;
				font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Oxygen-Sans, Ubuntu, Cantarell, "Helvetica Neue", sans-serif;
			}

			#wpbody-content {
				padding: 0;
				margin: 0;
			}

			/* Header with site title/logo */
			.tf-onboard-header {
				padding: 2.5rem 1rem 0.5rem;
				text-align: center;
			}
			.tf-onboard-header .site-title {
				margin: 0;
				font-size: 1.5rem;
				font-weight: 600;
				color: #1d2327;
				letter-spacing: -0.02em;
			}
			.tf-onboard-header .site-title a {
				color: inherit;
				text-decoration: none;
			}
			.tf-onboard-header .site-title a:hover {
				color: #0073aa;
			}

			/* Centered card container */
			.tf-onboard-card {
				width: 100%;
				max-width: 480px;
				margin: 0 auto 2rem;
				padding: 2rem;
				background: #ffffff;
				border: 1px solid #dcdcde;
				border-radius: 8px;
				box-shadow: 0 1px 3px rgba(0, 0, 0, 0.05), 0 1px 2px rgba(0, 0, 0, 0.03);
			}

			/* Card headings */
			.tf-onboard-card h1,
			.tf-onboard-card h2 {
				margin: 0 0 0.5rem;
				font-size: 1.5rem;
				font-weight: 600;
				color: #1d2327;
				line-height: 1.3;
			}
			.tf-onboard-card h3 {
				margin: 0 0 0.75rem;
				font-size: 1.125rem;
				font-weight: 600;
				color: #1d2327;
			}
			.tf-onboard-card .tf-lead {
				margin: 0 0 1.5rem;
				color: #3c434a;
				font-size: 1rem;
				line-height: 1.5;
			}

			/* Provider method rows */
			.tf-method-row {
				display: flex;
				align-items: center;
				justify-content: space-between;
				padding: 1rem 0;
				border-bottom: 1px solid #e8e8e8;
			}
			.tf-method-row:last-child {
				border-bottom: none;
			}
			.tf-method-info {
				flex: 1;
				min-width: 0;
			}
			.tf-method-label {
				display: flex;
				align-items: center;
				gap: 0.5rem;
				margin-bottom: 0.25rem;
			}
			.tf-method-label .label-text {
				font-weight: 600;
				font-size: 1rem;
				color: #1d2327;
			}
			.tf-method-label .primary-badge {
				font-size: 0.75rem;
				font-weight: 600;
				color: #0073aa;
				background: #e7f3ff;
				padding: 0.125rem 0.375rem;
				border-radius: 3px;
			}
			.tf-method-state {
				display: inline-flex;
				align-items: center;
				padding: 0.125rem 0.5rem;
				border-radius: 3px;
				font-size: 0.75rem;
				font-weight: 600;
				text-transform: uppercase;
				letter-spacing: 0.02em;
			}
			.tf-method-state.enabled {
				background: #d1f5d6;
				color: #0a5c0f;
			}
			.tf-method-state.not-set {
				background: #fef0f0;
				color: #a4282b;
			}
			.tf-method-state.configured {
				background: #fff8e5;
				color: #8a5a00;
			}
			.tf-method-desc {
				margin: 0.25rem 0 0;
				font-size: 0.875rem;
				color: #50575e;
				line-height: 1.4;
			}

			/* Toggle checkbox styling */
			.tf-toggle {
				flex-shrink: 0;
				margin-left: 1rem;
			}
			.tf-toggle input[type="checkbox"] {
				position: absolute;
				opacity: 0;
				width: 0;
				height: 0;
			}
			.tf-toggle .toggle-slider {
				position: relative;
				width: 44px;
				height: 26px;
				background: #d1d5da;
				border-radius: 13px;
				cursor: pointer;
				transition: background 0.2s ease;
			}
			.tf-toggle .toggle-slider::after {
				content: '';
				position: absolute;
				top: 3px;
				left: 3px;
				width: 20px;
				height: 20px;
				background: #fff;
				border-radius: 50%;
				box-shadow: 0 1px 3px rgba(0, 0, 0, 0.15);
				transition: transform 0.2s ease;
			}
			.tf-toggle input[type="checkbox"]:checked + .toggle-slider {
				background: #0073aa;
			}
			.tf-toggle input[type="checkbox"]:checked + .toggle-slider::after {
				transform: translateX(18px);
			}
			.tf-toggle input[type="checkbox"]:focus-visible + .toggle-slider {
				outline: 2px solid #0073aa;
				outline-offset: 2px;
			}

			/* Backup codes section */
			.tf-backup-section {
				margin-top: 1.5rem;
				padding-top: 1.5rem;
				border-top: 1px solid #e8e8e8;
			}
			.tf-backup-notice {
				margin: 0 0 1rem;
				padding: 0.75rem 1rem;
				background: #fff8e5;
				border: 1px solid #ffe0a3;
				border-radius: 4px;
				font-size: 0.875rem;
				color: #8a5a00;
				line-height: 1.5;
			}
			.tf-backup-grid {
				display: grid;
				grid-template-columns: repeat(2, 1fr);
				gap: 0.5rem;
				margin-bottom: 1rem;
			}
			.tf-backup-code {
				background: #f6f7f7;
				border: 1px solid #dcdcde;
				border-radius: 4px;
				padding: 0.5rem 0.75rem;
				font-family: "SF Mono", Consolas, Monaco, "Courier New", monospace;
				font-size: 0.875rem;
				text-align: center;
				letter-spacing: 0.1em;
				color: #1d2327;
			}
			.tf-backup-actions {
				display: flex;
				gap: 0.5rem;
				margin-bottom: 1rem;
				flex-wrap: wrap;
			}
			.tf-backup-actions .button {
				flex: 1;
				min-width: 120px;
			}

			/* Upgrade callout for TOTP */
			.tf-upgrade-callout {
				display: flex;
				align-items: center;
				gap: 0.75rem;
				padding: 1rem;
				background: #e7f3ff;
				border: 1px solid #b8daff;
				border-radius: 4px;
				margin-bottom: 1.5rem;
			}
			.tf-upgrade-callout .dashicons {
				font-size: 1.5rem;
				color: #0073aa;
			}
			.tf-upgrade-callout p {
				margin: 0;
				font-size: 0.875rem;
				color: #1d2327;
				line-height: 1.5;
			}
			.tf-upgrade-callout a {
				font-weight: 600;
				color: #0073aa;
				text-decoration: none;
			}
			.tf-upgrade-callout a:hover {
				text-decoration: underline;
			}

			/* Acknowledgment checkbox */
			.tf-ack-checkbox {
				display: flex;
				align-items: flex-start;
				gap: 0.5rem;
				margin-bottom: 1.5rem;
				padding: 1rem;
				background: #f6f7f7;
				border-radius: 4px;
			}
			.tf-ack-checkbox input[type="checkbox"] {
				margin-top: 0.125rem;
				flex-shrink: 0;
			}
			.tf-ack-checkbox label {
				margin: 0;
				font-size: 0.875rem;
				color: #1d2327;
				line-height: 1.5;
				cursor: pointer;
			}

			/* Buttons */
			.tf-card-footer {
				display: flex;
				justify-content: flex-end;
				gap: 0.75rem;
				margin-top: 1.5rem;
				padding-top: 1.5rem;
				border-top: 1px solid #e8e8e8;
			}
			.tf-card-footer .button {
				min-width: 120px;
			}

			/* TOTP setup specific */
			.tf-totp-qr {
				display: flex;
				justify-content: center;
				margin: 1.5rem 0;
			}
			.tf-totp-qr img {
				max-width: 200px;
				height: auto;
				border: 1px solid #dcdcde;
				border-radius: 4px;
				background: #fff;
			}
			.tf-totp-secret {
				background: #f6f7f7;
				border: 1px solid #dcdcde;
				border-radius: 4px;
				padding: 0.75rem 1rem;
				margin-bottom: 1.5rem;
			}
			.tf-totp-secret-label {
				display: block;
				margin-bottom: 0.5rem;
				font-size: 0.875rem;
				font-weight: 600;
				color: #1d2327;
			}
			.tf-totp-secret-value {
				font-family: "SF Mono", Consolas, Monaco, "Courier New", monospace;
				font-size: 0.875rem;
				letter-spacing: 0.05em;
				color: #1d2327;
				word-break: break-all;
			}
			.tf-totp-secret-note {
				margin: 0.5rem 0 0;
				font-size: 0.75rem;
				color: #646970;
			}
			.tf-totp-field {
				margin-bottom: 1.5rem;
			}
			.tf-totp-field label {
				display: block;
				margin-bottom: 0.5rem;
				font-weight: 600;
				font-size: 0.875rem;
				color: #1d2327;
			}
			.tf-totp-field input[type="text"] {
				width: 100%;
				max-width: 200px;
				padding: 0.5rem 0.75rem;
				font-size: 1.25rem;
				letter-spacing: 0.2em;
				font-family: "SF Mono", Consolas, Monaco, "Courier New", monospace;
				text-align: center;
				border: 1px solid #dcdcde;
				border-radius: 4px;
				background: #fff;
				color: #1d2327;
				transition: border-color 0.15s ease, box-shadow 0.15s ease;
			}
			.tf-totp-field input[type="text"]:focus {
				outline: none;
				border-color: #0073aa;
				box-shadow: 0 0 0 2px rgba(0, 115, 170, 0.15);
			}

			/* Error states */
			.tf-error {
				background: #fcf9f8;
				border-left: 4px solid #d63638;
				padding: 0.75rem 1rem;
				margin-bottom: 1.5rem;
				border-radius: 0 4px 4px 0;
			}
			.tf-error p {
				margin: 0;
				color: #a4282b;
			}

            /* Method row styling */
            .tf-method-row {
                display: flex;
                justify-content: space-between;
                align-items: center;
                padding: 1rem 0;
                border-bottom: 1px solid #eaeaea;
            }
            
            .tf-method-info {
                flex: 1;
            }
            
            .tf-method-label {
                display: flex;
                align-items: center;
                gap: 0.5rem;
            }
            
            .tf-method-state {
                padding: 0.25rem 0.5rem;
                border-radius: 12px;
                font-size: 0.75rem;
                font-weight: 600;
                color: white;
            }
            
            .tf-method-state.not-set {
                background-color: #eaeaea;
                color: #646970;
            }
            
            .tf-method-state.enabled {
                background-color: #28a745;
            }
            
            .tf-method-state.configured {
                background-color: #0073aa;
            }
            
            /* Toggle switch styling */
            .tf-toggle {
                position: relative;
                display: inline-block;
                width: 50px;
                height: 28px;
            }
            
            .tf-toggle input[type="checkbox"] {
                opacity: 0;
                position: absolute;
                cursor: pointer;
                height: 0;
                width: 0;
            }
            
            .toggle-slider {
                position: absolute;
                cursor: pointer;
                top: 0;
                left: 0;
                right: 0;
                bottom: 0;
                background-color: #ccc;
                transition: .4s;
                border-radius: 28px;
                padding: 4px;
            }
            
            .tf-toggle input[type="checkbox"]:checked + .toggle-slider {
                background-color: #0073aa;
            }
            
            .tf-toggle input[type="checkbox"]:focus + .toggle-slider {
                box-shadow: 0 0 1px rgba(0, 115, 170, 0.6);
            }

			/* Back link */
			.tf-back-link {
				display: block;
				text-align: center;
				margin-top: 1.5rem;
				padding: 1rem 0 2rem;
				font-size: 0.875rem;
				color: #50575e;
				text-decoration: none;
			}
			.tf-back-link:hover {
				color: #0073aa;
				text-decoration: underline;
			}
			.tf-back-link::before {
				content: '\2190\00a0';
			}

			/* Focus styles for accessibility */
			:focus-visible {
				outline: 2px solid #0073aa;
				outline-offset: 2px;
			}

			/* Animation for card entrance */
			@keyframes tf-card-in {
				from {
					opacity: 0;
					transform: translateY(16px);
				}
				to {
					opacity: 1;
					transform: translateY(0);
				}
			}
			.tf-onboard-card {
				animation: tf-card-in 0.3s ease-out forwards;
			}

			/* Print styles */
			@media print {
				.tf-onboard-header,
				.tf-back-link {
					display: none;
				}
				.tf-onboard-card {
					box-shadow: none;
					border: 1px solid #ccc;
				}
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
		$backup_codes_selected = in_array( 'Two_Factor_Backup_Codes', $posted_providers, true );
		$backup_codes_transient_key = 'two-factor-onboarding-backup-codes-' . $user_id;
		$codes_shown = (bool) get_transient( $backup_codes_transient_key );

		if ( $backup_codes_selected ) {
			// If codes were already shown on a previous attempt and not acknowledged, show the error.
			if ( $codes_shown && empty( $_POST['backup_codes_acknowledged'] ) ) {
				$redirect = add_query_arg( 'backup_codes_ack', '1', self::get_setup_page_url() );
				wp_safe_redirect( $redirect );
				exit;
			}

			// Generate backup codes now that the user has selected them.
			if ( 0 === Two_Factor_Backup_Codes::codes_remaining_for_user( $user ) ) {
				$backup_provider = Two_Factor_Backup_Codes::get_instance();
				$new_codes = $backup_provider->generate_codes(
					$user,
					array(
						'number' => Two_Factor_Backup_Codes::NUMBER_OF_CODES,
						'method' => 'replace',
					)
				);
				// Cache the plaintext codes in a transient for the session.
				set_transient( $backup_codes_transient_key, $new_codes, 300 );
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

		// If Backup Codes was selected, redirect to show codes for acknowledgment.
		// But if we're already on the backup codes screen (via GET param), just save and complete.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Reading the requested screen state.
		$backup_codes_screen = isset( $_GET['backup_codes_ack'] ) || isset( $_GET['backup_codes_setup'] );
		if ( in_array( 'Two_Factor_Backup_Codes', $posted_providers, true ) && ! $backup_codes_screen ) {
			// Codes already generated above; redirect to show them.
			$redirect = add_query_arg( 'backup_codes_setup', '1', self::get_setup_page_url() );
			wp_safe_redirect( $redirect );
			exit;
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
		$backup_codes_selected_during_totp = false;
		if ( ! empty( $selected_providers ) && is_array( $selected_providers ) ) {
			foreach ( $selected_providers as $provider_key ) {
				if ( 'Two_Factor_Totp' !== $provider_key ) {
					Two_Factor_Core::enable_provider_for_user( $user_id, $provider_key );
				}
				if ( 'Two_Factor_Backup_Codes' === $provider_key ) {
					$backup_codes_selected_during_totp = true;
				}
			}
		}

		// If Backup Codes was selected, generate codes and show them.
		if ( $backup_codes_selected_during_totp ) {
			$backup_provider = Two_Factor_Backup_Codes::get_instance();
			$new_codes = $backup_provider->generate_codes(
				$user,
				array(
					'number' => Two_Factor_Backup_Codes::NUMBER_OF_CODES,
					'method' => 'replace',
				)
			);
			set_transient( 'two-factor-onboarding-backup-codes-' . $user_id, $new_codes, 300 );
			$redirect = add_query_arg( 'backup_codes_setup', '1', self::get_setup_page_url() );
			wp_safe_redirect( $redirect );
			exit;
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

		// Backup codes: will be generated only when explicitly selected by the user.
		$backup_codes           = array();
		$show_backup_codes_screen = false;
		$backup_codes_transient = 'two-factor-onboarding-backup-codes-' . $user->ID;

		// Check if we should show the backup codes screen (user has selected but needs to acknowledge).
		if ( isset( $_GET['backup_codes_setup'] ) || isset( $_GET['backup_codes_ack'] ) ) {
			$cached_codes = get_transient( $backup_codes_transient );
			if ( ! empty( $cached_codes ) && is_array( $cached_codes ) ) {
				$backup_codes            = $cached_codes;
				$show_backup_codes_screen = true;
			}
		}

		// Check for provider errors.
		$provider_errors = self::get_profile_errors();

		$site_name = get_bloginfo( 'name' );
		$back_url  = admin_url();

		// Set a specific body class for the standalone styling.
		add_filter( 'admin_body_class', static function( $classes ) {
			return $classes . ' two-factor-setup-page';
		} );

		// Render standalone shell
		?>
		<!DOCTYPE html>
		<html <?php language_attributes(); ?>>
		<head>
			<meta charset="<?php bloginfo( 'charset' ); ?>">
			<meta name="viewport" content="width=device-width, initial-scale=1.0">
			<title><?php echo esc_html( sprintf( __( 'Two-Factor Setup &lsaquo; %s', 'two-factor' ), $site_name ) ); ?></title>
			<?php self::print_setup_page_styles(); ?>
		</head>
		<body class="two-factor-setup-page">
			<div class="tf-onboard-header">
				<h1 class="site-title"><a href="<?php echo esc_url( home_url() ); ?>"><?php echo esc_html( $site_name ); ?></a></h1>
			</div>

			<div class="tf-onboard-card" role="main">

			<?php if ( $show_backup_codes_screen ) : ?>

				<!-- Backup codes screen -->

				<h1><?php esc_html_e( 'Save your backup codes', 'two-factor' ); ?></h1>
				<p class="tf-lead"><?php esc_html_e( 'They will not be shown again. Save them somewhere safe now; you will need one to sign in if you lose access to your other method.', 'two-factor' ); ?></p>

				<?php if ( $backup_ack_error ) : ?>
					<div class="tf-error">
						<p><?php esc_html_e( 'Please confirm that you have saved your backup codes before continuing.', 'two-factor' ); ?></p>
					</div>
				<?php endif; ?>

				<form method="post" action="">
					<?php wp_nonce_field( 'user_two_factor_options', '_nonce_user_two_factor_options' ); ?>

					<div class="tf-backup-grid">
						<?php foreach ( $backup_codes as $code ) : ?>
							<span class="tf-backup-code"><?php echo esc_html( $code ); ?></span>
						<?php endforeach; ?>
					</div>

					<div class="tf-backup-actions">
						<button type="button" class="button tf-download-codes"><?php esc_html_e( 'Download', 'two-factor' ); ?></button>
						<button type="button" class="button tf-copy-codes"><?php esc_html_e( 'Copy', 'two-factor' ); ?></button>
					</div>

					<div class="tf-ack-checkbox">
						<input type="checkbox" id="backup_codes_acknowledged" name="backup_codes_acknowledged" value="1">
						<label for="backup_codes_acknowledged"><?php esc_html_e( "I've saved these codes somewhere safe", 'two-factor' ); ?></label>
					</div>

					<div class="tf-card-footer" style="justify-content: space-between;">
						<a href="<?php echo esc_url( self::get_setup_page_url() ); ?>" class="button-link"><?php esc_html_e( 'Back', 'two-factor' ); ?></a>
						<?php submit_button( __( 'Continue', 'two-factor' ), 'primary', 'two_factor_setup_submit', false ); ?>
					</div>
				</form>

			<?php elseif ( ! $totp_needs_setup ) : ?>

				<!-- Provider selection screen -->

				<h1><?php esc_html_e( 'Two-factor authentication setup', 'two-factor' ); ?></h1>
				<p class="tf-lead"><?php esc_html_e( 'Your role requires a second factor to sign in. Choose the method(s) you want to use below.', 'two-factor' ); ?></p>

				<?php
				// phpcs:ignore WordPress.Security.NonceVerification.Recommended
				if ( isset( $_GET['two-factor-setup'] ) && 'incomplete' === $_GET['two-factor-setup'] ) :
				?>
					<div class="tf-error">
						<p><?php esc_html_e( 'Please enable at least one two-factor provider and configure it before continuing.', 'two-factor' ); ?></p>
					</div>
				<?php endif; ?>

				<?php if ( ! empty( $provider_errors ) ) : ?>
					<?php foreach ( $provider_errors as $error ) : ?>
						<div class="tf-error">
							<p><?php echo esc_html( $error->get_error_message() ); ?></p>
						</div>
					<?php endforeach; ?>
				<?php endif; ?>

				<form method="post" action="">
					<?php wp_nonce_field( 'user_two_factor_options', '_nonce_user_two_factor_options' ); ?>

					<div class="tf-methods">
						<?php foreach ( $providers as $provider_key => $instance ) : ?>
							<?php
							$is_primary   = ( $primary_provider_key && $provider_key === $primary_provider_key );
							$is_enabled   = in_array( $provider_key, $enabled_providers, true );
							$is_available = $instance->is_available_for_user( $user );

							// Backup codes are not pre-checked; user must select them explicitly.
							$prechecked = $is_enabled;

							$state_class = 'not-set';
							$state_text  = __( 'Not set', 'two-factor' );
							if ( $is_enabled && $is_available ) {
								$state_class = 'enabled';
								$state_text  = __( 'Active', 'two-factor' );
							} elseif ( $is_enabled ) {
								$state_class = 'configured';
								$state_text  = __( 'Configured', 'two-factor' );
							}
							?>
							<div class="tf-method-row">
								<div class="tf-method-info">
									<div class="tf-method-label">
										<span class="label-text"><?php echo esc_html( $instance->get_label() ); ?></span>
										<?php if ( $is_primary ) : ?>
											<span class="primary-badge"><?php esc_html_e( 'Primary', 'two-factor' ); ?></span>
										<?php endif; ?>
										<span class="tf-method-state <?php echo esc_attr( $state_class ); ?>">
											<?php echo esc_html( $state_text ); ?>
										</span>
									</div>
									<p class="tf-method-desc"><?php echo esc_html( self::get_provider_description( $instance ) ); ?></p>
								</div>
<input type="checkbox" 
									name="<?php echo esc_attr( Two_Factor_Core::ENABLED_PROVIDERS_USER_META_KEY ); ?>[]" 
									value="<?php echo esc_attr( $provider_key ); ?>" 
									id="provider_<?php echo esc_attr( $provider_key ); ?>"
									class="tf-method-radio"
									<?php checked( $prechecked ); ?>>
								<label for="provider_<?php echo esc_attr( $provider_key ); ?>" class="tf-method-radio-label">
                                    <span class="label-text"><?php echo esc_html( $instance->get_label() ); ?></span>
                                </label>
							</div>
						<?php endforeach; ?>
					</div>

					<div class="tf-card-footer">
						<?php submit_button( __( 'Continue', 'two-factor' ), 'primary', 'two_factor_setup_submit', false ); ?>
					</div>
				</form>

			<?php else : ?>

				<!-- TOTP setup screen -->

				<h1><?php esc_html_e( 'Set Up Authenticator App', 'two-factor' ); ?></h1>
				<p class="tf-lead"><?php esc_html_e( 'Scan the QR code with your authenticator app, then enter the 6-digit code it generates to verify.', 'two-factor' ); ?></p>

				<?php if ( $totp_error ) : ?>
					<div class="tf-error">
						<p><?php esc_html_e( 'Invalid authentication code. Please try again.', 'two-factor' ); ?></p>
					</div>
				<?php endif; ?>

				<form method="post" action="">
					<?php wp_nonce_field( 'user_two_factor_options', '_nonce_user_two_factor_options' ); ?>

					<?php if ( $totp_key ) : ?>
						<?php $otpauth_url = Two_Factor_Totp::generate_qr_code_url( $user, $totp_key ); ?>
						<div class="tf-totp-qr">
							<img src="<?php echo esc_url( $otpauth_url ); ?>" alt="<?php esc_attr_e( 'QR code to scan with your authenticator app', 'two-factor' ); ?>" width="200" height="200">
						</div>

						<div class="tf-totp-secret">
							<label class="tf-totp-secret-label" for="tf_totp_secret"><?php esc_html_e( 'Manual secret key', 'two-factor' ); ?></label>
							<span id="tf_totp_secret" class="tf-totp-secret-value"><?php echo esc_html( $totp_key ); ?></span>
							<p class="tf-totp-secret-note"><?php esc_html_e( 'If you cannot scan the QR code, add this key manually in your authenticator app.', 'two-factor' ); ?></p>
						</div>
					<?php endif; ?>

					<div class="tf-totp-field">
						<label for="totp_auth_code"><?php esc_html_e( 'Authentication code from your app', 'two-factor' ); ?></label>
						<input type="text"
							id="totp_auth_code"
							name="totp_auth_code"
							autocomplete="one-time-code"
							inputmode="numeric"
							placeholder="<?php esc_attr_e( '123456', 'two-factor' ); ?>"
							pattern="[0-9]{6}"
							maxlength="6"
							required>
					</div>

					<input type="hidden" name="totp_key" value="<?php echo esc_attr( $totp_key ); ?>">
					<div class="tf-card-footer" style="justify-content: space-between;">
						<a href="<?php echo esc_url( self::get_setup_page_url() ); ?>" class="button-link"><?php esc_html_e( 'Back', 'two-factor' ); ?></a>
						<?php submit_button( __( 'Verify & Continue', 'two-factor' ), 'primary', 'two_factor_setup_submit', false ); ?>
					</div>
				</form>

			<?php endif; ?>
            </div>

			<a href="<?php echo esc_url( $back_url ); ?>" class="tf-back-link"><?php echo esc_html( sprintf( __( "Back to %s Accounts", "two-factor" ), $site_name ) ); ?></a>
		</body>
		</html>
		<script>
			( function() {
				// Hide WP Admin chrome as early as possible to avoid a flash.
				document.body.classList.add( 'two-factor-setup-page' );
				var toHide = [ 'adminmenuback', 'adminmenuwrap', 'wpadminbar', 'wpfooter' ];
				toHide.forEach( function( id ) {
					var el = document.getElementById( id );
					if ( el ) { el.style.display = 'none'; }
				} );

				// Backup codes: download as a .txt file.
				var downloadBtn = document.querySelector( '.tf-download-codes' );
				if ( downloadBtn ) {
					downloadBtn.addEventListener( 'click', function() {
						var codes = Array.prototype.slice.call( document.querySelectorAll( '.tf-backup-code' ) )
							.map( function( el ) { return el.textContent; } )
							.join( '\n' );
						var blob = new Blob( [ codes ], { type: 'text/plain' } );
						var link = document.createElement( 'a' );
						link.href = URL.createObjectURL( blob );
						link.download = 'two-factor-backup-codes.txt';
						document.body.appendChild( link );
						link.click();
						document.body.removeChild( link );
						URL.revokeObjectURL( link.href );
					} );
				}

				// Backup codes: copy to clipboard.
				var copyBtn = document.querySelector( '.tf-copy-codes' );
				if ( copyBtn ) {
					copyBtn.addEventListener( 'click', function() {
						var codes = Array.prototype.slice.call( document.querySelectorAll( '.tf-backup-code' ) )
							.map( function( el ) { return el.textContent; } )
							.join( '\n' );
						if ( navigator.clipboard && navigator.clipboard.writeText ) {
							navigator.clipboard.writeText( codes ).then( function() {
								copyBtn.textContent = <?php echo wp_json_encode( __( 'Copied!', 'two-factor' ) ); ?>;
								setTimeout( function() {
									copyBtn.textContent = <?php echo wp_json_encode( __( 'Copy', 'two-factor' ) ); ?>;
								}, 2000 );
							} );
						}
					} );
				}

				// Continue button gated on the backup-codes acknowledgment checkbox.
				var ack = document.getElementById( 'backup_codes_acknowledged' );
				if ( ack ) {
					var footer = ack.closest( 'form' ).querySelector( '.tf-card-footer' );
					var submitBtn = footer ? footer.querySelector( '[type="submit"]' ) : null;
					if ( submitBtn ) {
						submitBtn.disabled = ! ack.checked;
						ack.addEventListener( 'change', function() {
							submitBtn.disabled = ! ack.checked;
						} );
					}
				}
			} )();
		</script>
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

		if ( headers_sent() ) {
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
