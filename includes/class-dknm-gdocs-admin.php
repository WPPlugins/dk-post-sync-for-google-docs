<?php
/**
 * Settings → DK Post Sync: the Sync, Settings and Google Connection tabs,
 * the setup notice, the AJAX endpoints and the OAuth round trip.
 *
 * Gating: every control that reaches Google is disabled, and every handler
 * behind it refuses, until DKNM_GDOCS_Settings::status() is "connected".
 *
 * @package DK_Post_Sync_For_Google_Docs
 */

defined( 'ABSPATH' ) || exit;

/**
 * Admin screens.
 */
final class DKNM_GDOCS_Admin {

	const SLUG  = 'dk-post-sync-for-google-docs';
	const NONCE = 'dknm_gdocs_admin';
	const TD    = 'dk-post-sync-for-google-docs';

	/**
	 * Hook suffix of the settings page.
	 *
	 * @var string
	 */
	private static $hook = '';

	/**
	 * Registers hooks.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'admin_notices', array( __CLASS__, 'notices' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( DKNM_GDOCS_FILE ), array( __CLASS__, 'action_links' ) );

		add_action( 'admin_post_dknm_gdocs_save_google', array( __CLASS__, 'save_google' ) );
		add_action( 'admin_post_dknm_gdocs_reset', array( __CLASS__, 'reset' ) );
		add_action( 'admin_post_dknm_gdocs_connect', array( __CLASS__, 'connect' ) );
		add_action( 'admin_post_dknm_gdocs_oauth', array( __CLASS__, 'oauth_callback' ) );
		add_action( 'admin_post_dknm_gdocs_disconnect', array( __CLASS__, 'disconnect' ) );
		add_action( 'admin_post_dknm_gdocs_save_folder', array( __CLASS__, 'save_folder' ) );
		add_action( 'admin_post_dknm_gdocs_create_folder', array( __CLASS__, 'create_folder' ) );

		foreach ( array( 'state', 'sync_all', 'step', 'pause', 'resume', 'retry_failed', 'clear_queue' ) as $a ) {
			add_action( 'wp_ajax_dknm_gdocs_' . $a, array( __CLASS__, 'ajax_' . $a ) );
		}
	}

	/**
	 * Adds the settings page.
	 */
	public static function menu() {
		self::$hook = (string) add_options_page(
			__( 'DK Post Sync for Google Docs', 'dk-post-sync-for-google-docs' ),
			__( 'DK Post Sync', 'dk-post-sync-for-google-docs' ),
			'manage_options',
			self::SLUG,
			array( __CLASS__, 'render' )
		);
		if ( self::$hook ) {
			add_action( 'load-' . self::$hook, array( __CLASS__, 'on_load' ) );
		}
	}

	/**
	 * On our screen, confirm a saved connection still works. This only calls
	 * Google when a connection exists and the cached access token expired.
	 */
	public static function on_load() {
		if ( current_user_can( 'manage_options' ) && DKNM_GDOCS_Settings::is_connected() ) {
			DKNM_GDOCS_Google::check();
		}
	}

	/**
	 * Registers the optional Doc header option with the Settings API.
	 * Saving is limited to users who can manage_options (options.php).
	 */
	public static function register_settings() {
		register_setting(
			'dknm_gdocs_header',
			DKNM_GDOCS_Settings::HEADER,
			array(
				'type'              => 'string',
				'sanitize_callback' => 'wp_kses_post',
				'default'           => '',
			)
		);
	}

	/**
	 * Settings link on the Plugins screen.
	 *
	 * @param array $links Links.
	 * @return array
	 */
	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( self::page_url() ) . '">' . esc_html__( 'Settings', 'dk-post-sync-for-google-docs' ) . '</a>' );
		return $links;
	}

	/**
	 * URL of a tab.
	 *
	 * @param string $tab  sync|settings|google.
	 * @param array  $args Extra query args.
	 * @return string
	 */
	public static function page_url( $tab = '', array $args = array() ) {
		$q = array( 'page' => self::SLUG );
		if ( '' !== $tab ) {
			$q['tab'] = $tab;
		}
		return add_query_arg( array_merge( $q, $args ), admin_url( 'options-general.php' ) );
	}

	/**
	 * The current tab.
	 *
	 * @return string
	 */
	private static function current_tab() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only tab navigation.
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : '';
		if ( in_array( $tab, array( 'sync', 'settings', 'google' ), true ) ) {
			return $tab;
		}
		return DKNM_GDOCS_Settings::is_connected() ? 'sync' : 'google';
	}

	/**
	 * Loads the page's CSS and JS.
	 *
	 * @param string $hook Hook suffix.
	 */
	public static function assets( $hook ) {
		if ( '' === self::$hook || self::$hook !== $hook ) {
			return;
		}
		wp_enqueue_style( 'dknm-gdocs-admin', DKNM_GDOCS_URL . 'assets/admin.css', array(), DKNM_GDOCS_VERSION );
		wp_enqueue_script( 'dknm-gdocs-admin', DKNM_GDOCS_URL . 'assets/admin.js', array(), DKNM_GDOCS_VERSION, true );
		wp_localize_script(
			'dknm-gdocs-admin',
			'DKNM_GDOCS',
			array(
				'ajax'  => admin_url( 'admin-ajax.php' ),
				'nonce' => wp_create_nonce( self::NONCE ),
				'tab'   => self::current_tab(),
				'state' => 'sync' === self::current_tab() ? self::state() : null,
				'i18n'  => array(
					'copied'       => __( 'Copied', 'dk-post-sync-for-google-docs' ),
					'copy'         => __( 'Copy', 'dk-post-sync-for-google-docs' ),
					'failed'       => __( 'Request failed.', 'dk-post-sync-for-google-docs' ),
					'never'        => __( 'never', 'dk-post-sync-for-google-docs' ),
					'lastDoc'      => __( 'Last Doc written:', 'dk-post-sync-for-google-docs' ),
					'inTrash'      => __( 'Docs in the Drive trash (unpublished posts)', 'dk-post-sync-for-google-docs' ),
					'nextRun'      => __( 'Next background run:', 'dk-post-sync-for-google-docs' ),
					'dueNow'       => __( 'due now', 'dk-post-sync-for-google-docs' ),
					'paused'       => __( 'Paused', 'dk-post-sync-for-google-docs' ),
					'processed'    => __( 'processed', 'dk-post-sync-for-google-docs' ),
					'of'           => __( 'of', 'dk-post-sync-for-google-docs' ),
					'finished'     => __( 'finished', 'dk-post-sync-for-google-docs' ),
					'started'      => __( 'started', 'dk-post-sync-for-google-docs' ),
					/* translators: %d: number of posts shown. */
					'shown'        => __( 'first %d shown', 'dk-post-sync-for-google-docs' ),
					'queueEmpty'   => __( 'The queue is empty.', 'dk-post-sync-for-google-docs' ),
					'nothingYet'   => __( 'Nothing yet.', 'dk-post-sync-for-google-docs' ),
					'open'         => __( 'Open', 'dk-post-sync-for-google-docs' ),
					'doc'          => __( 'Doc', 'dk-post-sync-for-google-docs' ),
					'busy'         => __( 'A background batch is running. Waiting for it to finish…', 'dk-post-sync-for-google-docs' ),
					/* translators: %d: number of posts left in the queue. */
					'syncing'      => __( 'Syncing… %d left in the queue. You can leave this page; the background job continues.', 'dk-post-sync-for-google-docs' ),
					'done'         => __( 'Done. The queue is empty.', 'dk-post-sync-for-google-docs' ),
					/* translators: %s: error message. */
					'retrying'     => __( 'Request failed (%s). Retrying in 15 seconds…', 'dk-post-sync-for-google-docs' ),
					'queueing'     => __( 'Queueing every published post…', 'dk-post-sync-for-google-docs' ),
					'pausedMsg'    => __( 'Paused. Nothing is sent to Google until you resume (posts keep queueing).', 'dk-post-sync-for-google-docs' ),
					'cleared'      => __( 'Queue cleared.', 'dk-post-sync-for-google-docs' ),
					'confirmClear' => __( 'Remove every post from the queue?', 'dk-post-sync-for-google-docs' ),
					'confirmDisc'  => __( 'Disconnect Google? Syncing stops until you connect again. Docs already in Drive are not touched.', 'dk-post-sync-for-google-docs' ),
					'confirmReset' => __( 'Remove the saved client ID and secret and disconnect?', 'dk-post-sync-for-google-docs' ),
					'noTitle'      => __( '(no title)', 'dk-post-sync-for-google-docs' ),
				),
			)
		);
	}

	/* ---------- Notices ---------- */

	/**
	 * Flash message for the current user, shown once on the next page view.
	 *
	 * @param string $msg  Message.
	 * @param string $type success|error|warning|info.
	 */
	private static function flash( $msg, $type = 'success' ) {
		set_transient(
			'dknm_gdocs_flash_' . get_current_user_id(),
			array(
				'msg'  => (string) $msg,
				'type' => $type,
			),
			MINUTE_IN_SECONDS * 5
		);
	}

	/**
	 * Redirects back to a tab with a flash message.
	 *
	 * @param string $tab  Tab.
	 * @param string $msg  Message.
	 * @param string $type Type.
	 */
	private static function back( $tab, $msg, $type = 'success' ) {
		self::flash( $msg, $type );
		wp_safe_redirect( self::page_url( $tab ) );
		exit;
	}

	/**
	 * The setup notice: on this plugin's screen and on the Plugins screen,
	 * for administrators, whenever the Google connection is not usable.
	 */
	public static function notices() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$ours   = $screen && self::$hook && $screen->id === self::$hook;
		if ( ! $ours && ( ! $screen || 'plugins' !== $screen->id ) ) {
			return;
		}

		if ( $ours ) {
			$key   = 'dknm_gdocs_flash_' . get_current_user_id();
			$flash = get_transient( $key );
			if ( is_array( $flash ) && ! empty( $flash['msg'] ) ) {
				delete_transient( $key );
				$type = in_array( $flash['type'] ?? '', array( 'success', 'error', 'warning', 'info' ), true ) ? $flash['type'] : 'info';
				echo '<div class="notice notice-' . esc_attr( $type ) . ' is-dismissible"><p>' . esc_html( $flash['msg'] ) . '</p></div>';
			}
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Flag set by options.php after a Settings API save.
			if ( isset( $_GET['settings-updated'] ) && 'true' === $_GET['settings-updated'] ) {
				echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Doc header saved. Run Sync All Posts to apply it to Google Docs that already exist.', 'dk-post-sync-for-google-docs' ) . '</p></div>';
			}
		}

		$status = DKNM_GDOCS_Settings::status();
		$link   = '<a href="' . esc_url( self::page_url( 'google' ) ) . '">' . esc_html__( 'Set up the Google connection', 'dk-post-sync-for-google-docs' ) . '</a>';
		$name   = '<strong>' . esc_html__( 'DK Post Sync for Google Docs', 'dk-post-sync-for-google-docs' ) . '</strong>';

		switch ( $status ) {
			case DKNM_GDOCS_Settings::STATUS_UNCONFIGURED:
			case DKNM_GDOCS_Settings::STATUS_DISCONNECTED:
				$msg = sprintf(
					/* translators: 1: plugin name, 2: link to the setup tab. */
					__( '%1$s is not connected to Google, so syncing is turned off and nothing is sent to Google. %2$s to turn it on.', 'dk-post-sync-for-google-docs' ),
					$name,
					$link
				);
				echo '<div class="notice notice-warning dknm-gdocs-setup-notice"><p>' . wp_kses_post( $msg ) . '</p></div>';
				break;
			case DKNM_GDOCS_Settings::STATUS_LOST:
				$token = DKNM_GDOCS_Settings::token();
				$msg   = sprintf(
					/* translators: 1: plugin name, 2: date, 3: link to the setup tab. */
					__( '%1$s lost its Google access on %2$s (revoked or expired). Syncing is stopped; post changes are still queued. %3$s to reconnect.', 'dk-post-sync-for-google-docs' ),
					$name,
					esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) ( $token['lost_at'] ?? time() ) ) ),
					$link
				);
				echo '<div class="notice notice-error dknm-gdocs-setup-notice"><p>' . wp_kses_post( $msg ) . '</p></div>';
				break;
			case DKNM_GDOCS_Settings::STATUS_RECONNECT:
				$msg = sprintf(
					/* translators: 1: plugin name, 2: link to the setup tab. */
					__( '%1$s needs you to reconnect Google because the OAuth client or the Drive access level changed. Syncing is stopped until you do. %2$s.', 'dk-post-sync-for-google-docs' ),
					$name,
					$link
				);
				echo '<div class="notice notice-error dknm-gdocs-setup-notice"><p>' . wp_kses_post( $msg ) . '</p></div>';
				break;
			default:
				if ( $ours && '' === DKNM_GDOCS_Settings::folder_id() ) {
					$msg = sprintf(
						/* translators: %s: link to the Settings tab. */
						__( 'Google is connected. %s to start syncing.', 'dk-post-sync-for-google-docs' ),
						'<a href="' . esc_url( self::page_url( 'settings' ) ) . '">' . esc_html__( 'Choose or create a Drive folder', 'dk-post-sync-for-google-docs' ) . '</a>'
					);
					echo '<div class="notice notice-info dknm-gdocs-setup-notice"><p>' . wp_kses_post( $msg ) . '</p></div>';
				}
		}
	}

	/* ---------- State for the Sync tab ---------- */

	/**
	 * Local state for the Sync tab. Reads only the database.
	 *
	 * @return array
	 */
	public static function state() {
		$run  = get_option( DKNM_GDOCS_Queue::RUN_OPTION );
		$next = wp_next_scheduled( DKNM_GDOCS_Queue::HOOK );
		return array(
			'ready'     => DKNM_GDOCS_Settings::ready(),
			'status'    => DKNM_GDOCS_Settings::status(),
			'paused'    => DKNM_GDOCS_Queue::paused(),
			'counts'    => DKNM_GDOCS_Queue::counts(),
			'queue'     => DKNM_GDOCS_Queue::items( 'queue', 50 ),
			'failed'    => DKNM_GDOCS_Queue::items( 'failed', 50 ),
			'log'       => DKNM_GDOCS_Queue::get_log( 60 ),
			'run'       => is_array( $run ) ? $run : null,
			'next_cron' => $next ? (int) $next : 0,
			'now'       => time(),
		);
	}

	/**
	 * Capability and nonce check for AJAX.
	 *
	 * @param bool $needs_google True when the action leads to Google calls.
	 */
	private static function ajax_guard( $needs_google = false ) {
		if ( ! current_user_can( 'manage_options' ) || ! check_ajax_referer( self::NONCE, 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Not allowed. Reload the page.', 'dk-post-sync-for-google-docs' ) ), 403 );
		}
		if ( $needs_google && ! DKNM_GDOCS_Settings::ready() ) {
			wp_send_json_error(
				array(
					'message' => __( 'Syncing is turned off until Google is connected and a Drive folder is chosen.', 'dk-post-sync-for-google-docs' ),
					'state'   => self::state(),
				),
				409
			);
		}
	}

	/** AJAX: current state. */
	public static function ajax_state() {
		self::ajax_guard();
		wp_send_json_success( array( 'state' => self::state() ) );
	}

	/** AJAX: queue every post. */
	public static function ajax_sync_all() {
		self::ajax_guard( true );
		update_option( DKNM_GDOCS_Queue::PAUSE_OPTION, 0, false );
		DKNM_GDOCS_Queue::enqueue_all();
		wp_send_json_success( array( 'state' => self::state() ) );
	}

	/** AJAX: process one batch. */
	public static function ajax_step() {
		self::ajax_guard( true );
		$result = DKNM_GDOCS_Queue::process( 5, 20.0 );
		wp_send_json_success(
			array(
				'result' => $result,
				'state'  => self::state(),
			)
		);
	}

	/** AJAX: pause. */
	public static function ajax_pause() {
		self::ajax_guard( true );
		DKNM_GDOCS_Queue::set_paused( true );
		wp_send_json_success( array( 'state' => self::state() ) );
	}

	/** AJAX: resume. */
	public static function ajax_resume() {
		self::ajax_guard( true );
		DKNM_GDOCS_Queue::set_paused( false );
		wp_send_json_success( array( 'state' => self::state() ) );
	}

	/** AJAX: retry failed posts. */
	public static function ajax_retry_failed() {
		self::ajax_guard( true );
		DKNM_GDOCS_Queue::retry_failed();
		wp_send_json_success( array( 'state' => self::state() ) );
	}

	/** AJAX: clear the queue. */
	public static function ajax_clear_queue() {
		self::ajax_guard( true );
		DKNM_GDOCS_Queue::clear_queue();
		wp_send_json_success( array( 'state' => self::state() ) );
	}

	/* ---------- Form handlers ---------- */

	/**
	 * Capability check for admin-post handlers (each handler then checks its nonce).
	 */
	private static function guard() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'dk-post-sync-for-google-docs' ), '', array( 'response' => 403 ) );
		}
	}

	/**
	 * Saves the OAuth client and access level (Google Connection tab).
	 */
	public static function save_google() {
		self::guard();
		check_admin_referer( 'dknm_gdocs_save_google' );

		$old_client = DKNM_GDOCS_Settings::client_id();
		$values     = array();

		if ( ! DKNM_GDOCS_Settings::id_from_constant() ) {
			$id                  = isset( $_POST['client_id'] ) ? sanitize_text_field( wp_unslash( $_POST['client_id'] ) ) : '';
			$values['client_id'] = preg_replace( '/[^A-Za-z0-9._-]/', '', $id );
		}
		$values['access'] = ( isset( $_POST['access'] ) && 'full' === sanitize_key( wp_unslash( $_POST['access'] ) ) ) ? 'full' : 'file';
		DKNM_GDOCS_Settings::update( $values );

		if ( ! DKNM_GDOCS_Settings::secret_from_constant() ) {
			$secret = isset( $_POST['client_secret'] ) ? sanitize_text_field( wp_unslash( $_POST['client_secret'] ) ) : '';
			if ( '' !== $secret ) {
				DKNM_GDOCS_Settings::set_client_secret( $secret ); // Blank keeps the stored secret.
			}
		}

		// A token belongs to the client that issued it.
		$token = DKNM_GDOCS_Settings::token();
		if ( ! empty( $token['refresh_token'] ) && DKNM_GDOCS_Settings::client_id() !== $old_client ) {
			DKNM_GDOCS_Google::disconnect();
			DKNM_GDOCS_Queue::unschedule();
			self::back( 'google', __( 'Saved. The OAuth client changed, so the old Google connection was removed. Connect again.', 'dk-post-sync-for-google-docs' ) );
		}

		if ( DKNM_GDOCS_Settings::STATUS_RECONNECT === DKNM_GDOCS_Settings::status() ) {
			self::back( 'google', __( 'Saved. The new access level needs a fresh Google consent: click Reconnect with Google.', 'dk-post-sync-for-google-docs' ), 'warning' );
		}
		self::back( 'google', __( 'Google settings saved.', 'dk-post-sync-for-google-docs' ) );
	}

	/**
	 * Removes the saved client and disconnects.
	 */
	public static function reset() {
		self::guard();
		check_admin_referer( 'dknm_gdocs_reset' );
		DKNM_GDOCS_Google::disconnect();
		DKNM_GDOCS_Queue::unschedule();
		DKNM_GDOCS_Settings::update( array( 'client_id' => '' ) );
		DKNM_GDOCS_Settings::set_client_secret( '' );
		self::back( 'google', __( 'The saved OAuth client was removed and Google was disconnected.', 'dk-post-sync-for-google-docs' ) );
	}

	/**
	 * Lets wp_safe_redirect() send the browser to Google's consent screen.
	 *
	 * @param array $hosts Allowed hosts.
	 * @return array
	 */
	public static function allow_google_host( $hosts ) {
		$hosts[] = 'accounts.google.com';
		return $hosts;
	}

	/**
	 * Starts the OAuth flow.
	 */
	public static function connect() {
		self::guard();
		check_admin_referer( 'dknm_gdocs_connect' );
		if ( ! DKNM_GDOCS_Settings::client_configured() ) {
			self::back( 'google', __( 'Enter the OAuth client ID and secret, save, then connect.', 'dk-post-sync-for-google-docs' ), 'error' );
		}
		$state    = wp_generate_password( 40, false );
		$verifier = wp_generate_password( 64, false );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- PKCE code challenge (RFC 7636), not obfuscation.
		$challenge = rtrim( strtr( base64_encode( hash( 'sha256', $verifier, true ) ), '+/', '-_' ), '=' );
		set_transient(
			'dknm_gdocs_oauth_' . get_current_user_id(),
			array(
				'state'    => $state,
				'verifier' => $verifier,
			),
			15 * MINUTE_IN_SECONDS
		);
		add_filter( 'allowed_redirect_hosts', array( __CLASS__, 'allow_google_host' ) );
		wp_safe_redirect( DKNM_GDOCS_Google::auth_url( $state, $challenge ) );
		exit;
	}

	/**
	 * Google redirects here (admin-post.php?action=dknm_gdocs_oauth). Only
	 * logged-in administrators reach it; the state must match the one issued
	 * to this user, which also serves as the CSRF check.
	 */
	public static function oauth_callback() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'dk-post-sync-for-google-docs' ), '', array( 'response' => 403 ) );
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- The OAuth state below is the CSRF check.
		$state = isset( $_GET['state'] ) ? sanitize_text_field( wp_unslash( $_GET['state'] ) ) : '';
		$code  = isset( $_GET['code'] ) ? sanitize_text_field( wp_unslash( $_GET['code'] ) ) : '';
		$error = isset( $_GET['error'] ) ? sanitize_text_field( wp_unslash( $_GET['error'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$key      = 'dknm_gdocs_oauth_' . get_current_user_id();
		$expected = get_transient( $key );
		delete_transient( $key );
		if ( ! is_array( $expected ) || empty( $expected['state'] ) || '' === $state || ! hash_equals( (string) $expected['state'], $state ) ) {
			self::back( 'google', __( 'The Google sign-in expired or did not match. Click Connect with Google again.', 'dk-post-sync-for-google-docs' ), 'error' );
		}
		if ( '' !== $error ) {
			/* translators: %s: error code from Google. */
			self::back( 'google', sprintf( __( 'Google sign-in was cancelled or refused: %s', 'dk-post-sync-for-google-docs' ), $error ), 'error' );
		}
		if ( '' === $code ) {
			self::back( 'google', __( 'Google did not return an authorization code. Try again.', 'dk-post-sync-for-google-docs' ), 'error' );
		}

		$r = DKNM_GDOCS_Google::exchange_code( $code, (string) $expected['verifier'] );
		if ( is_wp_error( $r ) ) {
			/* translators: %s: error message. */
			self::back( 'google', sprintf( __( 'Google connection failed: %s', 'dk-post-sync-for-google-docs' ), $r->get_error_message() ), 'error' );
		}
		$token = DKNM_GDOCS_Settings::token();
		$about = DKNM_GDOCS_Google::about();
		if ( ! is_wp_error( $about ) ) {
			$token['email'] = sanitize_email( (string) ( $about['user']['emailAddress'] ?? '' ) );
			$token['name']  = sanitize_text_field( (string) ( $about['user']['displayName'] ?? '' ) );
			DKNM_GDOCS_Settings::set_token( $token );
		}
		DKNM_GDOCS_Queue::log( 0, 'connect', 'Connected to Google Drive as ' . ( '' !== $token['email'] ? $token['email'] : 'an unknown account' ) . '.' );

		if ( '' !== DKNM_GDOCS_Settings::folder_id() ) {
			$msg = self::verify_folder();
			if ( true !== $msg ) {
				/* translators: %s: error message. */
				self::back( 'settings', sprintf( __( 'Connected, but the folder check failed: %s', 'dk-post-sync-for-google-docs' ), $msg ), 'error' );
			}
			DKNM_GDOCS_Queue::schedule();
			self::back( 'sync', __( 'Connected to Google.', 'dk-post-sync-for-google-docs' ) );
		}
		self::back( 'settings', __( 'Connected to Google. Now choose or create the Drive folder for your Docs.', 'dk-post-sync-for-google-docs' ) );
	}

	/**
	 * Disconnects and revokes the grant.
	 */
	public static function disconnect() {
		self::guard();
		check_admin_referer( 'dknm_gdocs_disconnect' );
		DKNM_GDOCS_Google::disconnect();
		DKNM_GDOCS_Queue::unschedule();
		DKNM_GDOCS_Queue::log( 0, 'disconnect', 'Disconnected from Google. Existing Docs were left in place.' );
		self::back( 'google', __( 'Disconnected from Google and revoked access. The Docs already in Drive were left untouched.', 'dk-post-sync-for-google-docs' ) );
	}

	/**
	 * Saves the Drive folder (Settings tab). Refused until connected.
	 */
	public static function save_folder() {
		self::guard();
		check_admin_referer( 'dknm_gdocs_save_folder' );
		if ( ! DKNM_GDOCS_Settings::is_connected() ) {
			self::back( 'google', __( 'Connect Google before choosing a folder.', 'dk-post-sync-for-google-docs' ), 'error' );
		}
		$in        = isset( $_POST['folder'] ) ? sanitize_text_field( wp_unslash( $_POST['folder'] ) ) : '';
		$folder_id = '' === $in ? '' : DKNM_GDOCS_Settings::parse_folder_id( $in );
		if ( '' !== $in && '' === $folder_id ) {
			self::back( 'settings', __( 'That does not look like a Google Drive folder link or ID.', 'dk-post-sync-for-google-docs' ), 'error' );
		}
		$old     = DKNM_GDOCS_Settings::folder_id();
		$changed = '' !== $old && $folder_id !== $old;
		if ( $folder_id !== $old ) {
			DKNM_GDOCS_Settings::update(
				array(
					'folder_id'   => $folder_id,
					'folder_name' => '',
					'folder_url'  => '',
				)
			);
		}
		if ( '' === $folder_id ) {
			DKNM_GDOCS_Queue::unschedule();
			self::back( 'settings', __( 'Folder cleared. Syncing is off until you choose one.', 'dk-post-sync-for-google-docs' ) );
		}
		$msg = self::verify_folder();
		if ( true !== $msg ) {
			DKNM_GDOCS_Settings::update( array( 'folder_id' => $old ) );
			/* translators: %s: error message. */
			self::back( 'settings', sprintf( __( 'The folder was not saved: %s', 'dk-post-sync-for-google-docs' ), $msg ), 'error' );
		}
		DKNM_GDOCS_Queue::schedule();
		if ( $changed && DKNM_GDOCS_Queue::counts()['in_drive'] > 0 ) {
			self::back( 'sync', __( 'Folder saved. Run Sync All Posts to move every Doc into the new folder.', 'dk-post-sync-for-google-docs' ) );
		}
		self::back( 'sync', __( 'Folder saved. Click Sync All Posts to copy your posts.', 'dk-post-sync-for-google-docs' ) );
	}

	/**
	 * Creates a new folder in My Drive and selects it. Refused until connected.
	 */
	public static function create_folder() {
		self::guard();
		check_admin_referer( 'dknm_gdocs_create_folder' );
		if ( ! DKNM_GDOCS_Settings::is_connected() ) {
			self::back( 'google', __( 'Connect Google before creating a folder.', 'dk-post-sync-for-google-docs' ), 'error' );
		}
		$name = isset( $_POST['folder_name'] ) ? sanitize_text_field( wp_unslash( $_POST['folder_name'] ) ) : '';
		if ( '' === $name ) {
			$name = self::default_folder_name();
		}
		$r = DKNM_GDOCS_Google::create_folder( $name );
		if ( is_wp_error( $r ) || empty( $r['id'] ) ) {
			/* translators: %s: error message. */
			self::back( 'settings', sprintf( __( 'Could not create the folder: %s', 'dk-post-sync-for-google-docs' ), is_wp_error( $r ) ? $r->get_error_message() : 'no ID returned' ), 'error' );
		}
		$old = DKNM_GDOCS_Settings::folder_id();
		DKNM_GDOCS_Settings::update(
			array(
				'folder_id'   => (string) $r['id'],
				'folder_name' => (string) ( $r['name'] ?? $name ),
				'folder_url'  => (string) ( $r['webViewLink'] ?? '' ),
			)
		);
		DKNM_GDOCS_Queue::schedule();
		if ( '' !== $old && DKNM_GDOCS_Queue::counts()['in_drive'] > 0 ) {
			self::back( 'sync', __( 'Folder created. Run Sync All Posts to move every Doc into it.', 'dk-post-sync-for-google-docs' ) );
		}
		self::back( 'sync', __( 'Folder created in your Google Drive. Click Sync All Posts to copy your posts.', 'dk-post-sync-for-google-docs' ) );
	}

	/**
	 * Default name for a new folder.
	 *
	 * @return string
	 */
	private static function default_folder_name() {
		$site = trim( wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ) );
		/* translators: %s: site name. */
		return sprintf( __( '%s Posts', 'dk-post-sync-for-google-docs' ), '' !== $site ? $site : (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
	}

	/**
	 * Reads the folder from Drive, stores its name, confirms we can add files.
	 *
	 * @return true|string True or an error message.
	 */
	private static function verify_folder() {
		$f = DKNM_GDOCS_Google::get_folder( DKNM_GDOCS_Settings::folder_id() );
		if ( is_wp_error( $f ) ) {
			if ( 'dknm_gdocs_not_found' === $f->get_error_code() && 'file' === DKNM_GDOCS_Settings::access() ) {
				return __( 'Google Drive did not find that folder. With the recommended access level the plugin can only use folders it created; create one here, or switch the access level to full Drive access on the Google Connection tab.', 'dk-post-sync-for-google-docs' );
			}
			return $f->get_error_message();
		}
		if ( DKNM_GDOCS_Google::FOLDER_MIME !== ( $f['mimeType'] ?? '' ) ) {
			return __( 'That ID is not a folder.', 'dk-post-sync-for-google-docs' );
		}
		if ( ! empty( $f['trashed'] ) ) {
			return __( 'That folder is in the Drive trash.', 'dk-post-sync-for-google-docs' );
		}
		if ( isset( $f['capabilities']['canAddChildren'] ) && ! $f['capabilities']['canAddChildren'] ) {
			return __( 'The connected Google account cannot add files to that folder (it needs Editor or Content manager access).', 'dk-post-sync-for-google-docs' );
		}
		DKNM_GDOCS_Settings::update(
			array(
				'folder_name' => (string) ( $f['name'] ?? '' ),
				'folder_url'  => (string) ( $f['webViewLink'] ?? '' ),
			)
		);
		return true;
	}

	/* ---------- Page ---------- */

	/**
	 * Renders the settings page.
	 */
	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$tab  = self::current_tab();
		$tabs = array(
			'sync'     => __( 'Sync', 'dk-post-sync-for-google-docs' ),
			'settings' => __( 'Settings', 'dk-post-sync-for-google-docs' ),
			'google'   => __( 'Google Connection', 'dk-post-sync-for-google-docs' ),
		);

		echo '<div class="wrap dknm-gdocs">';
		echo '<h1>' . esc_html__( 'DK Post Sync for Google Docs', 'dk-post-sync-for-google-docs' ) . '</h1>';
		echo '<p class="description">' . esc_html__( 'This plugin syncs each published post to a Google Doc so Gemini or an MCP integration can use your site\'s content as a knowledge base, without needing access to the site.', 'dk-post-sync-for-google-docs' ) . '</p>';
		echo '<nav class="nav-tab-wrapper wp-clearfix" aria-label="' . esc_attr__( 'Secondary menu', 'dk-post-sync-for-google-docs' ) . '">';
		foreach ( $tabs as $key => $label ) {
			$cls = 'nav-tab' . ( $key === $tab ? ' nav-tab-active' : '' );
			$dot = '';
			if ( 'google' === $key ) {
				$dot = '<span class="dknm-gdocs-dot' . ( DKNM_GDOCS_Settings::is_connected() ? ' is-on' : '' ) . '" aria-hidden="true"></span>';
			}
			echo '<a href="' . esc_url( self::page_url( $key ) ) . '" class="' . esc_attr( $cls ) . '"' . ( $key === $tab ? ' aria-current="page"' : '' ) . '>' . $dot . esc_html( $label ) . '</a>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $dot is static markup.
		}
		echo '</nav>';

		if ( 'google' === $tab ) {
			self::render_google();
		} elseif ( 'settings' === $tab ) {
			self::render_settings();
		} else {
			self::render_sync();
		}

		$dknm_credit_dknm = '<a href="' . esc_url( 'https://dknewmedia.com/?utm_source=wp-admin&utm_medium=plugin&utm_campaign=dk-post-sync-for-google-docs&utm_content=author' ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'DK New Media', 'dk-post-sync-for-google-docs' ) . '</a>';
		$dknm_credit_mtz  = '<a href="' . esc_url( 'https://martech.zone/?utm_source=wp-admin&utm_medium=plugin&utm_campaign=dk-post-sync-for-google-docs&utm_content=docs' ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Martech Zone', 'dk-post-sync-for-google-docs' ) . '</a>';
		echo '<p class="description dknm-gdocs-credits">' . wp_kses(
			sprintf(
				/* translators: 1: link to DK New Media, 2: link to Martech Zone. */
				__( 'A plugin by %1$s. Documentation on %2$s.', 'dk-post-sync-for-google-docs' ),
				$dknm_credit_dknm,
				$dknm_credit_mtz
			),
			array(
				'a' => array(
					'href'   => array(),
					'target' => array(),
					'rel'    => array(),
				),
			)
		) . '</p>';
		echo '</div>';
	}

	/**
	 * Inline "turned off" box shown inside gated tabs.
	 *
	 * @param string $why Message.
	 */
	private static function gate_box( $why ) {
		echo '<div class="dknm-gdocs-gate notice notice-warning inline"><p><span class="dashicons dashicons-lock" aria-hidden="true"></span> '
			. esc_html( $why ) . ' <a href="' . esc_url( self::page_url( DKNM_GDOCS_Settings::is_connected() ? 'settings' : 'google' ) ) . '">'
			. ( DKNM_GDOCS_Settings::is_connected() ? esc_html__( 'Choose a folder', 'dk-post-sync-for-google-docs' ) : esc_html__( 'Set up the Google connection', 'dk-post-sync-for-google-docs' ) )
			. '</a></p></div>';
	}

	/**
	 * Sync tab.
	 */
	private static function render_sync() {
		$ready = DKNM_GDOCS_Settings::ready();
		if ( ! $ready ) {
			self::gate_box(
				DKNM_GDOCS_Settings::is_connected()
					? __( 'Syncing is turned off until you choose a Google Drive folder.', 'dk-post-sync-for-google-docs' )
					: __( 'Syncing is turned off until Google is connected. These controls stay disabled and nothing is sent to Google.', 'dk-post-sync-for-google-docs' )
			);
		}
		echo '<p class="description">' . esc_html__( 'Every published post is kept as a Google Doc in your Drive folder. Publishing or updating a post queues it, and the queue is sent to Google in the background every few minutes. Unpublishing or deleting a post moves its Doc to the Drive trash.', 'dk-post-sync-for-google-docs' ) . '</p>';

		echo '<div class="dknm-gdocs-body' . ( $ready ? '' : ' is-gated' ) . '"' . ( $ready ? '' : ' aria-disabled="true"' ) . '>';
		echo '<div class="dknm-gdocs-cards">';
		foreach ( array(
			'published' => __( 'Published posts', 'dk-post-sync-for-google-docs' ),
			'in_drive'  => __( 'Docs in Drive', 'dk-post-sync-for-google-docs' ),
			'missing'   => __( 'Not yet in Drive', 'dk-post-sync-for-google-docs' ),
			'queued'    => __( 'In queue', 'dk-post-sync-for-google-docs' ),
			'failed'    => __( 'Failed', 'dk-post-sync-for-google-docs' ),
		) as $key => $label ) {
			echo '<div class="dknm-gdocs-card dknm-gdocs-card-' . esc_attr( $key ) . '"><span class="dknm-gdocs-num" data-count="' . esc_attr( $key ) . '">…</span><span class="dknm-gdocs-label">' . esc_html( $label ) . '</span></div>';
		}
		echo '</div>';
		echo '<p class="dknm-gdocs-meta" id="dknm-gdocs-meta"></p>';

		$dis = disabled( ! $ready, true, false );
		echo '<div class="dknm-gdocs-panel"><h2>' . esc_html__( 'Sync', 'dk-post-sync-for-google-docs' ) . '</h2>';
		echo '<p class="dknm-gdocs-buttons">'
			. '<button type="button" class="button button-primary" id="dknm-gdocs-sync"' . $dis . '>' . esc_html__( 'Sync All Posts', 'dk-post-sync-for-google-docs' ) . '</button> ' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- disabled() output.
			. '<button type="button" class="button" id="dknm-gdocs-pause"' . $dis . '>' . esc_html__( 'Pause', 'dk-post-sync-for-google-docs' ) . '</button> ' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			. '<button type="button" class="button" id="dknm-gdocs-resume"' . $dis . '>' . esc_html__( 'Resume', 'dk-post-sync-for-google-docs' ) . '</button> ' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			. '<button type="button" class="button" id="dknm-gdocs-retry"' . $dis . '>' . esc_html__( 'Retry Failed', 'dk-post-sync-for-google-docs' ) . '</button> ' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			. '<button type="button" class="button-link button-link-delete" id="dknm-gdocs-clear"' . $dis . '>' . esc_html__( 'Clear Queue', 'dk-post-sync-for-google-docs' ) . '</button>' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			. '</p>';
		echo '<p class="description">' . esc_html__( 'Sync All Posts queues every published post and works through the queue while this page is open. Unchanged posts are skipped quickly. If you close the page, the background job keeps going, one batch every 5 minutes. Pause stops both.', 'dk-post-sync-for-google-docs' ) . '</p>';
		echo '<div class="dknm-gdocs-progress" id="dknm-gdocs-progress" hidden><div class="dknm-gdocs-bar"><span></span></div><p></p></div>';
		echo '<p class="dknm-gdocs-status" id="dknm-gdocs-status" role="status"></p>';
		echo '</div>';

		echo '<div class="dknm-gdocs-panel"><h2>' . esc_html__( 'Current Queue', 'dk-post-sync-for-google-docs' ) . ' <span class="count" id="dknm-gdocs-queue-count"></span></h2>'
			. '<table class="widefat striped dknm-gdocs-table"><thead><tr><th>' . esc_html__( 'Post', 'dk-post-sync-for-google-docs' ) . '</th><th>' . esc_html__( 'Status', 'dk-post-sync-for-google-docs' ) . '</th><th>' . esc_html__( 'Next action', 'dk-post-sync-for-google-docs' ) . '</th><th>' . esc_html__( 'Queued', 'dk-post-sync-for-google-docs' ) . '</th><th>' . esc_html__( 'Attempts', 'dk-post-sync-for-google-docs' ) . '</th><th>' . esc_html__( 'Last error', 'dk-post-sync-for-google-docs' ) . '</th></tr></thead><tbody id="dknm-gdocs-queue"></tbody></table></div>';
		echo '<div class="dknm-gdocs-panel" id="dknm-gdocs-failed-panel" hidden><h2>' . esc_html__( 'Failed', 'dk-post-sync-for-google-docs' ) . '</h2><p class="description">'
			/* translators: %d: number of attempts. */
			. esc_html( sprintf( __( 'These posts failed %d times in a row and were taken out of the queue. Editing a post, or Retry Failed, queues it again.', 'dk-post-sync-for-google-docs' ), DKNM_GDOCS_Queue::MAX_ATTEMPTS ) ) . '</p>'
			. '<table class="widefat striped dknm-gdocs-table"><thead><tr><th>' . esc_html__( 'Post', 'dk-post-sync-for-google-docs' ) . '</th><th>' . esc_html__( 'Status', 'dk-post-sync-for-google-docs' ) . '</th><th>' . esc_html__( 'Doc', 'dk-post-sync-for-google-docs' ) . '</th><th>' . esc_html__( 'Error', 'dk-post-sync-for-google-docs' ) . '</th></tr></thead><tbody id="dknm-gdocs-failed"></tbody></table></div>';
		echo '<div class="dknm-gdocs-panel"><h2>' . esc_html__( 'Recent Activity', 'dk-post-sync-for-google-docs' ) . '</h2><table class="widefat striped dknm-gdocs-table"><thead><tr><th>' . esc_html__( 'When', 'dk-post-sync-for-google-docs' ) . '</th><th>' . esc_html__( 'Event', 'dk-post-sync-for-google-docs' ) . '</th><th>' . esc_html__( 'Details', 'dk-post-sync-for-google-docs' ) . '</th><th>' . esc_html__( 'Doc', 'dk-post-sync-for-google-docs' ) . '</th><th>' . esc_html__( 'Via', 'dk-post-sync-for-google-docs' ) . '</th></tr></thead><tbody id="dknm-gdocs-log"></tbody></table></div>';
		echo '</div>';
	}

	/**
	 * Settings tab (Drive folder).
	 */
	private static function render_settings() {
		$connected = DKNM_GDOCS_Settings::is_connected();
		$folder_id = DKNM_GDOCS_Settings::folder_id();
		if ( ! $connected ) {
			self::gate_box( __( 'Folder settings are turned off until Google is connected.', 'dk-post-sync-for-google-docs' ) );
		}
		$dis = disabled( ! $connected, true, false );

		echo '<div class="dknm-gdocs-body' . ( $connected ? '' : ' is-gated' ) . '"' . ( $connected ? '' : ' aria-disabled="true"' ) . '>';
		echo '<div class="dknm-gdocs-panel"><h2>' . esc_html__( 'Google Drive Folder', 'dk-post-sync-for-google-docs' ) . '</h2>';
		if ( '' !== $folder_id ) {
			$fname = DKNM_GDOCS_Settings::get( 'folder_name' );
			$furl  = DKNM_GDOCS_Settings::get( 'folder_url' );
			if ( '' === $furl ) {
				$furl = 'https://drive.google.com/drive/folders/' . rawurlencode( $folder_id );
			}
			echo '<p>' . esc_html__( 'Docs are written to:', 'dk-post-sync-for-google-docs' ) . ' <a href="' . esc_url( $furl ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( '' !== $fname ? $fname : $folder_id ) . '</a></p>';
		} else {
			echo '<p>' . esc_html__( 'No folder chosen yet.', 'dk-post-sync-for-google-docs' ) . '</p>';
		}

		echo '<h3>' . esc_html__( 'Create a new folder', 'dk-post-sync-for-google-docs' ) . '</h3>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'dknm_gdocs_create_folder' );
		echo '<input type="hidden" name="action" value="dknm_gdocs_create_folder">';
		echo '<p><label for="dknm-gdocs-folder-name">' . esc_html__( 'Folder name', 'dk-post-sync-for-google-docs' ) . '</label><br>'
			. '<input type="text" class="regular-text" id="dknm-gdocs-folder-name" name="folder_name" value="' . esc_attr( self::default_folder_name() ) . '"' . $dis . '></p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- disabled() output.
		echo '<p class="description">' . esc_html__( 'Creates the folder in the root of the connected account\'s My Drive. You can rename it, move it, or share it in Drive afterwards.', 'dk-post-sync-for-google-docs' ) . '</p>';
		echo '<p><button type="submit" class="button button-primary"' . $dis . '>' . esc_html__( 'Create Folder in Google Drive', 'dk-post-sync-for-google-docs' ) . '</button></p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- disabled() output.
		echo '</form>';

		echo '<h3>' . esc_html__( 'Or use an existing folder', 'dk-post-sync-for-google-docs' ) . '</h3>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'dknm_gdocs_save_folder' );
		echo '<input type="hidden" name="action" value="dknm_gdocs_save_folder">';
		echo '<p><label for="dknm-gdocs-folder">' . esc_html__( 'Folder link or ID', 'dk-post-sync-for-google-docs' ) . '</label><br>'
			. '<input type="text" class="large-text code" id="dknm-gdocs-folder" name="folder" value="' . esc_attr( '' !== $folder_id ? 'https://drive.google.com/drive/folders/' . $folder_id : '' ) . '" placeholder="https://drive.google.com/drive/folders/…"' . $dis . '></p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- disabled() output.
		if ( 'file' === DKNM_GDOCS_Settings::access() ) {
			echo '<p class="description">' . esc_html__( 'With the recommended access level, Google only lets this plugin use folders it created itself, such as one made with the button above. To write into a folder you made in Drive (including a shared drive), switch to full Drive access on the Google Connection tab.', 'dk-post-sync-for-google-docs' ) . '</p>';
		} else {
			echo '<p class="description">' . esc_html__( 'Paste the folder\'s link. It can be in My Drive or a shared drive; the connected account needs Editor or Content manager access.', 'dk-post-sync-for-google-docs' ) . '</p>';
		}
		echo '<p><button type="submit" class="button"' . $dis . '>' . esc_html__( 'Save Folder', 'dk-post-sync-for-google-docs' ) . '</button></p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- disabled() output.
		echo '</form>';
		echo '</div></div>';

		echo '<div class="dknm-gdocs-panel"><h2>' . esc_html__( 'Doc Header', 'dk-post-sync-for-google-docs' ) . '</h2>';
		echo '<form method="post" action="' . esc_url( admin_url( 'options.php' ) ) . '">';
		settings_fields( 'dknm_gdocs_header' );
		echo '<p><label for="dknm-gdocs-doc-header">' . esc_html__( 'HTML added at the top of every synced Doc', 'dk-post-sync-for-google-docs' ) . '</label></p>';
		echo '<p><textarea class="large-text code" id="dknm-gdocs-doc-header" name="' . esc_attr( DKNM_GDOCS_Settings::HEADER ) . '" rows="8" cols="80">' . esc_textarea( DKNM_GDOCS_Settings::doc_header() ) . '</textarea></p>';
		echo '<p class="description">' . esc_html__( 'Optional HTML prepended to the top of every synced Google Doc. Leave this blank for no header. Allowed tags are the same as in posts. These placeholders are replaced for each post:', 'dk-post-sync-for-google-docs' )
			. ' <code>{post_title}</code>, <code>{permalink}</code>, '
			. esc_html__( 'and', 'dk-post-sync-for-google-docs' )
			. ' <code>{date}</code>. '
			. esc_html__( 'After you change this, run Sync All Posts to update Docs that already exist.', 'dk-post-sync-for-google-docs' ) . '</p>';
		submit_button( __( 'Save Doc Header', 'dk-post-sync-for-google-docs' ) );
		echo '</form></div>';
	}

	/**
	 * Google Connection tab.
	 */
	private static function render_google() {
		$status     = DKNM_GDOCS_Settings::status();
		$token      = DKNM_GDOCS_Settings::token();
		$configured = DKNM_GDOCS_Settings::client_configured();
		$id_const   = DKNM_GDOCS_Settings::id_from_constant();
		$sec_const  = DKNM_GDOCS_Settings::secret_from_constant();
		$has_secret = DKNM_GDOCS_Settings::has_client_secret();
		$access     = DKNM_GDOCS_Settings::access();
		$redirect   = DKNM_GDOCS_Settings::redirect_uri();
		$project    = DKNM_GDOCS_Settings::project_number();
		$project_q  = '' !== $project ? '?project=' . rawurlencode( $project ) : '';

		// Status.
		echo '<div class="dknm-gdocs-panel dknm-gdocs-connection"><h2>' . esc_html__( 'Connection Status', 'dk-post-sync-for-google-docs' ) . '</h2>';
		echo '<p class="dknm-gdocs-state"><span class="dknm-gdocs-dot' . ( DKNM_GDOCS_Settings::STATUS_CONNECTED === $status ? ' is-on' : '' ) . '" aria-hidden="true"></span> ';
		switch ( $status ) {
			case DKNM_GDOCS_Settings::STATUS_CONNECTED:
				$who = '' !== ( $token['email'] ?? '' ) ? $token['email'] : __( 'an unknown account', 'dk-post-sync-for-google-docs' );
				echo '<strong>' . esc_html__( 'Connected', 'dk-post-sync-for-google-docs' ) . '</strong> — ' . esc_html__( 'Google account:', 'dk-post-sync-for-google-docs' ) . ' <strong>' . esc_html( $who ) . '</strong>';
				if ( ! empty( $token['connected_at'] ) ) {
					/* translators: %s: date. */
					echo ' ' . esc_html( sprintf( __( '(since %s)', 'dk-post-sync-for-google-docs' ), wp_date( get_option( 'date_format' ), (int) $token['connected_at'] ) ) );
				}
				break;
			case DKNM_GDOCS_Settings::STATUS_LOST:
				echo '<strong>' . esc_html__( 'Access lost', 'dk-post-sync-for-google-docs' ) . '</strong> — ' . esc_html__( 'Google revoked or expired the connection. Reconnect to resume syncing.', 'dk-post-sync-for-google-docs' );
				break;
			case DKNM_GDOCS_Settings::STATUS_RECONNECT:
				echo '<strong>' . esc_html__( 'Reconnect needed', 'dk-post-sync-for-google-docs' ) . '</strong> — ' . esc_html__( 'The OAuth client or the access level changed since you connected.', 'dk-post-sync-for-google-docs' );
				break;
			case DKNM_GDOCS_Settings::STATUS_DISCONNECTED:
				echo '<strong>' . esc_html__( 'Not connected', 'dk-post-sync-for-google-docs' ) . '</strong> — ' . esc_html__( 'The OAuth client is saved. Click Connect with Google to authorize access.', 'dk-post-sync-for-google-docs' );
				break;
			default:
				echo '<strong>' . esc_html__( 'Not set up', 'dk-post-sync-for-google-docs' ) . '</strong> — ' . esc_html__( 'Follow the steps below to create a Google OAuth client, then save its client ID and secret here.', 'dk-post-sync-for-google-docs' );
		}
		echo '</p>';
		if ( DKNM_GDOCS_Settings::STATUS_CONNECTED === $status ) {
			echo '<p class="description">' . esc_html(
				'file' === $access
					? __( 'Access: only the files and folders this plugin creates in Google Drive.', 'dk-post-sync-for-google-docs' )
					: __( 'Access: full Google Drive access.', 'dk-post-sync-for-google-docs' )
			) . '</p>';
		}

		echo '<div class="dknm-gdocs-actions">';
		if ( $configured && DKNM_GDOCS_Settings::STATUS_CONNECTED !== $status ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			wp_nonce_field( 'dknm_gdocs_connect' );
			echo '<input type="hidden" name="action" value="dknm_gdocs_connect">';
			echo '<button type="submit" class="button button-primary dknm-gdocs-google-btn">' . esc_html( DKNM_GDOCS_Settings::STATUS_DISCONNECTED === $status ? __( 'Connect with Google', 'dk-post-sync-for-google-docs' ) : __( 'Reconnect with Google', 'dk-post-sync-for-google-docs' ) ) . '</button>';
			echo '</form>';
		} elseif ( ! $configured ) {
			echo '<button type="button" class="button button-primary dknm-gdocs-google-btn" disabled>' . esc_html__( 'Connect with Google', 'dk-post-sync-for-google-docs' ) . '</button>';
			echo '<span class="description">' . esc_html__( 'Save a client ID and secret first.', 'dk-post-sync-for-google-docs' ) . '</span>';
		}
		$token_exists = ! empty( $token['refresh_token'] );
		if ( $token_exists ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="dknm-gdocs-confirm" data-confirm="disc">';
			wp_nonce_field( 'dknm_gdocs_disconnect' );
			echo '<input type="hidden" name="action" value="dknm_gdocs_disconnect">';
			echo '<button type="submit" class="button">' . esc_html__( 'Disconnect', 'dk-post-sync-for-google-docs' ) . '</button>';
			echo '</form>';
		}
		echo '</div></div>';

		// Client form.
		echo '<div class="dknm-gdocs-panel"><h2>' . esc_html__( 'OAuth Client', 'dk-post-sync-for-google-docs' ) . '</h2>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'dknm_gdocs_save_google' );
		echo '<input type="hidden" name="action" value="dknm_gdocs_save_google">';
		echo '<table class="form-table" role="presentation">';

		echo '<tr><th scope="row"><label for="dknm-gdocs-redirect">' . esc_html__( 'Authorized redirect URI', 'dk-post-sync-for-google-docs' ) . '</label></th><td>'
			. '<div class="dknm-gdocs-copy"><input type="text" readonly class="large-text code" id="dknm-gdocs-redirect" value="' . esc_attr( $redirect ) . '">'
			. ' <button type="button" class="button dknm-gdocs-copy-btn" data-copy="#dknm-gdocs-redirect">' . esc_html__( 'Copy', 'dk-post-sync-for-google-docs' ) . '</button></div>'
			. '<p class="description">' . esc_html__( 'Add this exact URI to the OAuth client in Google Cloud Console.', 'dk-post-sync-for-google-docs' ) . '</p>';
		$host = (string) wp_parse_url( $redirect, PHP_URL_HOST );
		if ( 0 !== strpos( $redirect, 'https://' ) && ! in_array( $host, array( 'localhost', '127.0.0.1' ), true ) ) {
			echo '<p class="dknm-gdocs-warn">' . esc_html__( 'Google only accepts https redirect URIs (except for localhost). Turn on HTTPS for this site before connecting.', 'dk-post-sync-for-google-docs' ) . '</p>';
		}
		echo '</td></tr>';

		echo '<tr><th scope="row"><label for="dknm-gdocs-client-id">' . esc_html__( 'Client ID', 'dk-post-sync-for-google-docs' ) . '</label></th><td>';
		if ( $id_const ) {
			echo '<input type="text" class="large-text code" id="dknm-gdocs-client-id" value="' . esc_attr( DKNM_GDOCS_Settings::client_id() ) . '" disabled>';
			echo '<p class="description">' . esc_html__( 'Set in wp-config.php (DKNM_GDOCS_CLIENT_ID).', 'dk-post-sync-for-google-docs' ) . '</p>';
		} else {
			echo '<input type="text" class="large-text code" id="dknm-gdocs-client-id" name="client_id" value="' . esc_attr( DKNM_GDOCS_Settings::get( 'client_id' ) ) . '" autocomplete="off" spellcheck="false" placeholder="123456789012-abc…">';
		}
		echo '</td></tr>';

		echo '<tr><th scope="row"><label for="dknm-gdocs-client-secret">' . esc_html__( 'Client Secret', 'dk-post-sync-for-google-docs' ) . '</label></th><td>';
		if ( $sec_const ) {
			echo '<input type="password" class="regular-text code" id="dknm-gdocs-client-secret" value="" placeholder="••••••••" disabled>';
			echo '<p class="description">' . esc_html__( 'Set in wp-config.php (DKNM_GDOCS_CLIENT_SECRET).', 'dk-post-sync-for-google-docs' ) . '</p>';
		} else {
			echo '<input type="password" class="regular-text code" id="dknm-gdocs-client-secret" name="client_secret" value="" autocomplete="new-password" spellcheck="false" placeholder="' . esc_attr( $has_secret ? __( 'Saved. Leave blank to keep it.', 'dk-post-sync-for-google-docs' ) : '' ) . '">';
			echo '<p class="description">' . esc_html__( 'Stored in the database and never shown again. To keep it out of the database, define DKNM_GDOCS_CLIENT_ID and DKNM_GDOCS_CLIENT_SECRET in wp-config.php instead.', 'dk-post-sync-for-google-docs' ) . '</p>';
		}
		echo '</td></tr>';

		echo '<tr><th scope="row">' . esc_html__( 'Drive access', 'dk-post-sync-for-google-docs' ) . '</th><td><fieldset>'
			. '<label><input type="radio" name="access" value="file"' . checked( 'file', $access, false ) . '> <strong>' . esc_html__( 'Only files this plugin creates (recommended)', 'dk-post-sync-for-google-docs' ) . '</strong></label>'
			. '<p class="description">' . esc_html__( 'Scope drive.file. The plugin creates its own folder and can see nothing else in your Drive.', 'dk-post-sync-for-google-docs' ) . '</p>'
			. '<label><input type="radio" name="access" value="full"' . checked( 'full', $access, false ) . '> <strong>' . esc_html__( 'Full Google Drive access', 'dk-post-sync-for-google-docs' ) . '</strong></label>'
			. '<p class="description">' . esc_html__( 'Scope drive. Needed only to write into a folder you created yourself or one in a shared drive. Google treats this as a restricted scope; use an Internal consent screen or keep the app in Testing.', 'dk-post-sync-for-google-docs' ) . '</p>'
			. '</fieldset></td></tr>';
		echo '</table>';
		submit_button( __( 'Save Google Settings', 'dk-post-sync-for-google-docs' ) );
		echo '</form>';
		if ( ! $id_const && ( '' !== DKNM_GDOCS_Settings::get( 'client_id' ) || ( $has_secret && ! $sec_const ) ) ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="dknm-gdocs-confirm" data-confirm="reset">';
			wp_nonce_field( 'dknm_gdocs_reset' );
			echo '<input type="hidden" name="action" value="dknm_gdocs_reset">';
			echo '<button type="submit" class="button-link button-link-delete">' . esc_html__( 'Remove saved client ID and secret', 'dk-post-sync-for-google-docs' ) . '</button>';
			echo '</form>';
		}
		echo '</div>';

		// Setup steps.
		$console = 'https://console.cloud.google.com/';
		echo '<div class="dknm-gdocs-panel dknm-gdocs-steps"><h2>' . esc_html__( 'Set Up Google Cloud', 'dk-post-sync-for-google-docs' ) . '</h2><ol>';
		echo '<li>' . wp_kses_post(
			sprintf(
				/* translators: %s: link to Google Cloud Console. */
				__( 'Open %s and create a project (or pick an existing one).', 'dk-post-sync-for-google-docs' ),
				'<a href="' . esc_url( $console . 'projectcreate' ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Google Cloud Console', 'dk-post-sync-for-google-docs' ) . '</a>'
			)
		) . '</li>';
		echo '<li>' . wp_kses_post(
			sprintf(
				/* translators: %s: link to the Drive API library page. */
				__( 'Enable the %s for that project.', 'dk-post-sync-for-google-docs' ),
				'<a href="' . esc_url( $console . 'apis/library/drive.googleapis.com' . $project_q ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Google Drive API', 'dk-post-sync-for-google-docs' ) . '</a>'
			)
		) . '</li>';
		echo '<li>' . wp_kses_post(
			sprintf(
				/* translators: %s: link to the consent screen settings. */
				__( 'Configure the %s: enter an app name and support email. Choose Internal if you use Google Workspace and only your organization will connect; otherwise choose External and add your Google account as a test user.', 'dk-post-sync-for-google-docs' ),
				'<a href="' . esc_url( $console . 'auth/branding' . $project_q ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'OAuth consent screen', 'dk-post-sync-for-google-docs' ) . '</a>'
			)
		) . '</li>';
		echo '<li>' . esc_html(
			sprintf(
				/* translators: %s: OAuth scope URL. */
				__( 'Under Data Access, add the scope %s.', 'dk-post-sync-for-google-docs' ),
				DKNM_GDOCS_Settings::scope()
			)
		) . '</li>';
		echo '<li>' . wp_kses_post(
			sprintf(
				/* translators: %s: link to the OAuth clients page. */
				__( 'Go to %s, click Create client, and choose Web application as the type.', 'dk-post-sync-for-google-docs' ),
				'<a href="' . esc_url( $console . 'auth/clients' . $project_q ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Clients', 'dk-post-sync-for-google-docs' ) . '</a>'
			)
		) . '</li>';
		echo '<li>' . esc_html__( 'Under Authorized redirect URIs, add the redirect URI shown above (use the Copy button), then click Create.', 'dk-post-sync-for-google-docs' ) . '</li>';
		echo '<li>' . esc_html__( 'Copy the client ID and client secret into the fields above and click Save Google Settings.', 'dk-post-sync-for-google-docs' ) . '</li>';
		echo '<li>' . esc_html__( 'Click Connect with Google, sign in, and allow access. Then choose or create a folder on the Settings tab.', 'dk-post-sync-for-google-docs' ) . '</li>';
		echo '</ol>';
		echo '<p class="description">' . esc_html__( 'If the consent screen is External and its publishing status is Testing, Google expires the connection after 7 days and you will need to reconnect. An Internal consent screen, or publishing the app, avoids that. No API key is needed.', 'dk-post-sync-for-google-docs' ) . '</p>';
		echo '</div>';

		echo '<p class="description dknm-gdocs-disclaimer">' . esc_html__( 'This plugin is not affiliated with, endorsed by, or sponsored by Google LLC. Google, Google Docs, Google Drive, and Gemini are trademarks of Google LLC.', 'dk-post-sync-for-google-docs' ) . '</p>';
	}
}
