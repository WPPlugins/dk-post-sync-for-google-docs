<?php
/**
 * Settings, the Google OAuth client, and the connection status.
 *
 * Nothing here is autoloaded. The client secret and the token are each kept
 * in their own option and are never printed to a page. The constants
 * DKNM_GDOCS_CLIENT_ID and DKNM_GDOCS_CLIENT_SECRET, when defined in
 * wp-config.php, take priority over the stored values.
 *
 * @package DK_Post_Sync_For_Google_Docs
 */

defined( 'ABSPATH' ) || exit;

/**
 * Settings and connection state.
 */
final class DKNM_GDOCS_Settings {

	const OPTION        = 'dknm_gdocs_settings';
	const SECRET        = 'dknm_gdocs_client_secret';
	const TOKEN         = 'dknm_gdocs_token';
	const HEADER        = 'dknm_gdocs_doc_header';
	const SCHEMA_OPTION = 'dknm_gdocs_schema';
	const SCHEMA        = 2;

	/** Connection status values. */
	const STATUS_UNCONFIGURED = 'unconfigured';
	const STATUS_DISCONNECTED = 'disconnected';
	const STATUS_RECONNECT    = 'reconnect';
	const STATUS_LOST         = 'lost';
	const STATUS_CONNECTED    = 'connected';

	/**
	 * Creates the options (not autoloaded) once.
	 */
	public static function maybe_upgrade() {
		$schema = (int) get_option( self::SCHEMA_OPTION, 0 );
		if ( $schema >= self::SCHEMA ) {
			return;
		}
		if ( false === get_option( self::OPTION ) ) {
			add_option( self::OPTION, self::defaults(), '', false );
		}
		if ( false === get_option( self::SECRET ) ) {
			add_option( self::SECRET, '', '', false );
		}
		if ( false === get_option( self::TOKEN ) ) {
			add_option( self::TOKEN, array(), '', false );
		}
		if ( false === get_option( self::HEADER ) ) {
			add_option( self::HEADER, '', '', false );
		}
		update_option( self::SCHEMA_OPTION, self::SCHEMA, false );
	}

	/**
	 * Default settings.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'client_id'   => '',
			'access'      => 'file',
			'folder_id'   => '',
			'folder_name' => '',
			'folder_url'  => '',
		);
	}

	/**
	 * All settings merged with defaults.
	 *
	 * @return array
	 */
	public static function all() {
		$v = get_option( self::OPTION, array() );
		return array_merge( self::defaults(), is_array( $v ) ? $v : array() );
	}

	/**
	 * One setting as a string.
	 *
	 * @param string $key Setting key.
	 * @return string
	 */
	public static function get( $key ) {
		$all = self::all();
		return isset( $all[ $key ] ) ? (string) $all[ $key ] : '';
	}

	/**
	 * Merges values into the settings.
	 *
	 * @param array $values Values to store.
	 */
	public static function update( array $values ) {
		update_option( self::OPTION, array_merge( self::all(), $values ), false );
	}

	/**
	 * Optional HTML prepended to the top of every synced Doc. Empty means none.
	 *
	 * @return string
	 */
	public static function doc_header() {
		return (string) get_option( self::HEADER, '' );
	}

	/**
	 * True when the client ID is defined in wp-config.php.
	 *
	 * @return bool
	 */
	public static function id_from_constant() {
		return defined( 'DKNM_GDOCS_CLIENT_ID' ) && '' !== (string) constant( 'DKNM_GDOCS_CLIENT_ID' );
	}

	/**
	 * True when the client secret is defined in wp-config.php.
	 *
	 * @return bool
	 */
	public static function secret_from_constant() {
		return defined( 'DKNM_GDOCS_CLIENT_SECRET' ) && '' !== (string) constant( 'DKNM_GDOCS_CLIENT_SECRET' );
	}

	/**
	 * The OAuth client ID.
	 *
	 * @return string
	 */
	public static function client_id() {
		if ( self::id_from_constant() ) {
			return trim( (string) constant( 'DKNM_GDOCS_CLIENT_ID' ) );
		}
		return trim( self::get( 'client_id' ) );
	}

	/**
	 * The OAuth client secret. Never print this.
	 *
	 * @return string
	 */
	public static function client_secret() {
		if ( self::secret_from_constant() ) {
			return trim( (string) constant( 'DKNM_GDOCS_CLIENT_SECRET' ) );
		}
		return trim( (string) get_option( self::SECRET, '' ) );
	}

	/**
	 * Stores a new client secret.
	 *
	 * @param string $secret Secret.
	 */
	public static function set_client_secret( $secret ) {
		update_option( self::SECRET, (string) $secret, false );
	}

	/**
	 * True when a client secret is saved (in the database or wp-config.php).
	 *
	 * @return bool
	 */
	public static function has_client_secret() {
		return '' !== self::client_secret();
	}

	/**
	 * True when both a client ID and secret are available.
	 *
	 * @return bool
	 */
	public static function client_configured() {
		return '' !== self::client_id() && self::has_client_secret();
	}

	/**
	 * Requested Drive access: "file" (only files this plugin creates) or
	 * "full" (all of Drive, needed to write into a folder made elsewhere).
	 *
	 * @return string
	 */
	public static function access() {
		return 'full' === self::get( 'access' ) ? 'full' : 'file';
	}

	/**
	 * The Drive scope for the chosen access level.
	 *
	 * @return string
	 */
	public static function scope() {
		return 'full' === self::access() ? 'https://www.googleapis.com/auth/drive' : 'https://www.googleapis.com/auth/drive.file';
	}

	/**
	 * The OAuth redirect URI to register on the Google client.
	 *
	 * @return string
	 */
	public static function redirect_uri() {
		return admin_url( 'admin-post.php?action=dknm_gdocs_oauth' );
	}

	/**
	 * Google Cloud project number (the client ID's numeric prefix), for console links.
	 *
	 * @return string
	 */
	public static function project_number() {
		return preg_match( '/^(\d+)-/', self::client_id(), $m ) ? $m[1] : '';
	}

	/**
	 * The chosen Drive folder ID.
	 *
	 * @return string
	 */
	public static function folder_id() {
		return self::get( 'folder_id' );
	}

	/**
	 * Accepts a Drive folder URL or a bare folder ID.
	 *
	 * @param string $input Link or ID.
	 * @return string Folder ID, or '' when it does not look like one.
	 */
	public static function parse_folder_id( $input ) {
		$input = trim( (string) $input );
		if ( preg_match( '~/folders/([A-Za-z0-9_-]{10,})~', $input, $m ) ) {
			return $m[1];
		}
		if ( preg_match( '~[?&]id=([A-Za-z0-9_-]{10,})~', $input, $m ) ) {
			return $m[1];
		}
		return preg_match( '~^[A-Za-z0-9_-]{10,}$~', $input ) ? $input : '';
	}

	/**
	 * The stored token record. Never print this.
	 *
	 * @return array
	 */
	public static function token() {
		$t = get_option( self::TOKEN, array() );
		return is_array( $t ) ? $t : array();
	}

	/**
	 * Stores the token record.
	 *
	 * @param array $token Token record.
	 */
	public static function set_token( array $token ) {
		update_option( self::TOKEN, $token, false );
	}

	/**
	 * Works out, without calling Google, whether the connection is usable.
	 *
	 * - unconfigured: no OAuth client ID and secret yet.
	 * - disconnected: a client is set but nobody has connected.
	 * - reconnect:    connected with a different client or a narrower scope
	 *                 than the settings now need.
	 * - lost:         Google refused the refresh token (revoked or expired).
	 * - connected:    ready to talk to Google.
	 *
	 * @return string
	 */
	public static function status() {
		if ( ! self::client_configured() ) {
			return self::STATUS_UNCONFIGURED;
		}
		$t = self::token();
		if ( empty( $t['refresh_token'] ) ) {
			return empty( $t['lost_at'] ) ? self::STATUS_DISCONNECTED : self::STATUS_LOST;
		}
		if ( ( $t['client_id'] ?? '' ) !== self::client_id() ) {
			return self::STATUS_RECONNECT;
		}
		$granted = preg_split( '/\s+/', (string) ( $t['scope'] ?? '' ) );
		if ( ! in_array( self::scope(), (array) $granted, true ) && ! in_array( 'https://www.googleapis.com/auth/drive', (array) $granted, true ) ) {
			return self::STATUS_RECONNECT;
		}
		return self::STATUS_CONNECTED;
	}

	/**
	 * True when the plugin may call Google.
	 *
	 * @return bool
	 */
	public static function is_connected() {
		return self::STATUS_CONNECTED === self::status();
	}

	/**
	 * True when everything a sync needs is in place.
	 *
	 * @return bool
	 */
	public static function ready() {
		return self::is_connected() && '' !== self::folder_id();
	}

	/**
	 * True when post changes should be queued: connected, or connected
	 * before and waiting to reconnect (so nothing is missed meanwhile).
	 *
	 * @return bool
	 */
	public static function should_queue() {
		if ( '' === self::folder_id() ) {
			return false;
		}
		return in_array( self::status(), array( self::STATUS_CONNECTED, self::STATUS_LOST, self::STATUS_RECONNECT ), true );
	}
}
