<?php
/**
 * Google OAuth 2.0 and the few Google Drive API v3 calls this plugin makes.
 *
 * Every remote call goes through this class, and each one first checks the
 * connection status, so nothing is sent to Google until an administrator
 * has entered an OAuth client and connected an account.
 *
 * @package DK_Post_Sync_For_Google_Docs
 */

defined( 'ABSPATH' ) || exit;

/**
 * Google client.
 */
final class DKNM_GDOCS_Google {

	const AUTH_URL         = 'https://accounts.google.com/o/oauth2/v2/auth';
	const TOKEN_URL        = 'https://oauth2.googleapis.com/token';
	const REVOKE_URL       = 'https://oauth2.googleapis.com/revoke';
	const API              = 'https://www.googleapis.com/drive/v3/';
	const UPLOAD           = 'https://www.googleapis.com/upload/drive/v3/files';
	const DOC_MIME         = 'application/vnd.google-apps.document';
	const FOLDER_MIME      = 'application/vnd.google-apps.folder';
	const ACCESS_TRANSIENT = 'dknm_gdocs_access_token';

	/* ---------- OAuth ---------- */

	/**
	 * Google's consent screen URL.
	 *
	 * @param string $state          Random state bound to the current user.
	 * @param string $code_challenge PKCE S256 challenge.
	 * @return string
	 */
	public static function auth_url( $state, $code_challenge ) {
		return self::AUTH_URL . '?' . http_build_query(
			array(
				'client_id'              => DKNM_GDOCS_Settings::client_id(),
				'redirect_uri'           => DKNM_GDOCS_Settings::redirect_uri(),
				'response_type'          => 'code',
				'scope'                  => DKNM_GDOCS_Settings::scope(),
				'access_type'            => 'offline',
				'prompt'                 => 'consent',
				'include_granted_scopes' => 'false',
				'state'                  => $state,
				'code_challenge'         => $code_challenge,
				'code_challenge_method'  => 'S256',
			),
			'',
			'&',
			PHP_QUERY_RFC3986
		);
	}

	/**
	 * Swaps the authorization code for tokens and stores the refresh token.
	 *
	 * @param string $code          Authorization code.
	 * @param string $code_verifier PKCE verifier.
	 * @return true|WP_Error
	 */
	public static function exchange_code( $code, $code_verifier ) {
		if ( ! DKNM_GDOCS_Settings::client_configured() ) {
			return new WP_Error( 'dknm_gdocs_not_configured', __( 'Enter the Google OAuth client ID and secret first.', 'dk-post-sync-for-google-docs' ) );
		}
		$res  = wp_remote_post(
			self::TOKEN_URL,
			array(
				'timeout' => 30,
				'body'    => array(
					'code'          => $code,
					'client_id'     => DKNM_GDOCS_Settings::client_id(),
					'client_secret' => DKNM_GDOCS_Settings::client_secret(),
					'redirect_uri'  => DKNM_GDOCS_Settings::redirect_uri(),
					'grant_type'    => 'authorization_code',
					'code_verifier' => $code_verifier,
				),
			)
		);
		$data = self::decode( $res );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		if ( empty( $data['refresh_token'] ) ) {
			return new WP_Error( 'dknm_gdocs_no_refresh', __( 'Google did not return a refresh token. Disconnect, then connect again.', 'dk-post-sync-for-google-docs' ) );
		}
		$scope = (string) ( $data['scope'] ?? DKNM_GDOCS_Settings::scope() );
		if ( false === strpos( ' ' . $scope . ' ', ' ' . DKNM_GDOCS_Settings::scope() . ' ' ) && false === strpos( ' ' . $scope . ' ', ' https://www.googleapis.com/auth/drive ' ) ) {
			self::revoke_token( (string) $data['refresh_token'] );
			return new WP_Error( 'dknm_gdocs_scope', __( 'Google Drive access was not granted. Connect again and allow access to Google Drive.', 'dk-post-sync-for-google-docs' ) );
		}
		DKNM_GDOCS_Settings::set_token(
			array(
				'refresh_token' => (string) $data['refresh_token'],
				'scope'         => $scope,
				'client_id'     => DKNM_GDOCS_Settings::client_id(),
				'connected_at'  => time(),
				'connected_by'  => get_current_user_id(),
				'email'         => '',
				'name'          => '',
			)
		);
		if ( ! empty( $data['access_token'] ) ) {
			set_transient( self::ACCESS_TRANSIENT, (string) $data['access_token'], max( 60, (int) ( $data['expires_in'] ?? 3600 ) - 120 ) );
		}
		return true;
	}

	/**
	 * A valid access token, refreshed with the stored refresh token when needed.
	 *
	 * @return string|WP_Error
	 */
	public static function access_token() {
		if ( ! DKNM_GDOCS_Settings::is_connected() ) {
			return new WP_Error( 'dknm_gdocs_not_connected', __( 'Google Drive is not connected.', 'dk-post-sync-for-google-docs' ) );
		}
		$cached = get_transient( self::ACCESS_TRANSIENT );
		if ( is_string( $cached ) && '' !== $cached ) {
			return $cached;
		}
		$token = DKNM_GDOCS_Settings::token();
		$res   = wp_remote_post(
			self::TOKEN_URL,
			array(
				'timeout' => 30,
				'body'    => array(
					'client_id'     => DKNM_GDOCS_Settings::client_id(),
					'client_secret' => DKNM_GDOCS_Settings::client_secret(),
					'refresh_token' => $token['refresh_token'],
					'grant_type'    => 'refresh_token',
				),
			)
		);
		$data  = self::decode( $res );
		if ( is_wp_error( $data ) ) {
			if ( in_array( $data->get_error_code(), array( 'invalid_grant', 'invalid_client', 'unauthorized_client' ), true ) ) {
				// Revoked, expired, or the client changed: only reconnecting fixes it.
				$token['refresh_token'] = '';
				$token['lost_at']       = time();
				DKNM_GDOCS_Settings::set_token( $token );
				return new WP_Error( 'dknm_gdocs_auth', __( 'Google access was revoked or expired. Reconnect on the Google Connection tab.', 'dk-post-sync-for-google-docs' ) );
			}
			return $data;
		}
		if ( empty( $data['access_token'] ) ) {
			return new WP_Error( 'dknm_gdocs_retry', __( 'Google returned no access token.', 'dk-post-sync-for-google-docs' ) );
		}
		set_transient( self::ACCESS_TRANSIENT, (string) $data['access_token'], max( 60, (int) ( $data['expires_in'] ?? 3600 ) - 120 ) );
		return (string) $data['access_token'];
	}

	/**
	 * Confirms the connection still works (uses a cached access token when
	 * there is one, so this is at most one request an hour).
	 *
	 * @return true|WP_Error
	 */
	public static function check() {
		$t = self::access_token();
		return is_wp_error( $t ) ? $t : true;
	}

	/**
	 * Disconnects: revokes the grant at Google and forgets the token.
	 */
	public static function disconnect() {
		$token = DKNM_GDOCS_Settings::token();
		if ( ! empty( $token['refresh_token'] ) ) {
			self::revoke_token( (string) $token['refresh_token'] );
		}
		delete_transient( self::ACCESS_TRANSIENT );
		DKNM_GDOCS_Settings::set_token( array() );
	}

	/**
	 * Revokes a token at Google.
	 *
	 * @param string $token Refresh or access token.
	 */
	public static function revoke_token( $token ) {
		if ( '' === $token ) {
			return;
		}
		wp_remote_post(
			self::REVOKE_URL,
			array(
				'timeout' => 15,
				'body'    => array( 'token' => $token ),
			)
		);
	}

	/* ---------- Drive ---------- */

	/**
	 * The connected account.
	 *
	 * @return array|WP_Error
	 */
	public static function about() {
		return self::request( 'GET', self::API . 'about?fields=' . rawurlencode( 'user(emailAddress,displayName)' ) );
	}

	/**
	 * Reads a folder's metadata.
	 *
	 * @param string $id Folder ID.
	 * @return array|WP_Error
	 */
	public static function get_folder( $id ) {
		$url = self::API . 'files/' . rawurlencode( $id ) . '?' . http_build_query(
			array(
				'fields'            => 'id,name,mimeType,webViewLink,trashed,capabilities(canAddChildren)',
				'supportsAllDrives' => 'true',
			)
		);
		return self::request( 'GET', $url );
	}

	/**
	 * Creates a folder in the root of My Drive.
	 *
	 * @param string $name Folder name.
	 * @return array|WP_Error
	 */
	public static function create_folder( $name ) {
		return self::request(
			'POST',
			self::API . 'files?fields=' . rawurlencode( 'id,name,webViewLink' ),
			array(
				'headers' => array( 'Content-Type' => 'application/json; charset=UTF-8' ),
				'body'    => wp_json_encode(
					array(
						'name'     => $name,
						'mimeType' => self::FOLDER_MIME,
					)
				),
			)
		);
	}

	/**
	 * Looks for a Doc this plugin already made for the post (by app property).
	 *
	 * @param int    $post_id   Post ID.
	 * @param string $folder_id Folder ID.
	 * @return string|WP_Error Doc ID or ''.
	 */
	public static function find_doc( $post_id, $folder_id ) {
		$q   = sprintf(
			"'%s' in parents and appProperties has { key='dknm_gdocs_post_id' and value='%d' }",
			str_replace( array( '\\', "'" ), array( '\\\\', "\\'" ), $folder_id ),
			(int) $post_id
		);
		$url = self::API . 'files?' . http_build_query(
			array(
				'q'                         => $q,
				'fields'                    => 'files(id,trashed)',
				'pageSize'                  => 5,
				'supportsAllDrives'         => 'true',
				'includeItemsFromAllDrives' => 'true',
				'corpora'                   => 'allDrives',
			)
		);
		$res = self::request( 'GET', $url );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		return empty( $res['files'][0]['id'] ) ? '' : (string) $res['files'][0]['id'];
	}

	/**
	 * Uploads HTML as a new Google Doc.
	 *
	 * @param array  $meta Drive file metadata.
	 * @param string $html Document HTML.
	 * @return array|WP_Error
	 */
	public static function create_doc( array $meta, $html ) {
		$meta['mimeType'] = self::DOC_MIME;
		$url              = self::UPLOAD . '?' . http_build_query(
			array(
				'uploadType'        => 'multipart',
				'supportsAllDrives' => 'true',
				'fields'            => 'id,webViewLink',
			)
		);
		return self::multipart( 'POST', $url, $meta, $html );
	}

	/**
	 * Replaces a Doc's content (Drive re-converts the HTML) and metadata.
	 *
	 * @param string $id            Doc ID.
	 * @param array  $meta          Metadata.
	 * @param string $html          HTML.
	 * @param string $add_parent    Folder to move into.
	 * @param string $remove_parent Folder to move out of.
	 * @return array|WP_Error
	 */
	public static function update_doc( $id, array $meta, $html, $add_parent = '', $remove_parent = '' ) {
		$args = array(
			'uploadType'        => 'multipart',
			'supportsAllDrives' => 'true',
			'fields'            => 'id,webViewLink',
		);
		if ( $add_parent ) {
			$args['addParents'] = $add_parent;
		}
		if ( $remove_parent ) {
			$args['removeParents'] = $remove_parent;
		}
		return self::multipart( 'PATCH', self::UPLOAD . '/' . rawurlencode( $id ) . '?' . http_build_query( $args ), $meta, $html );
	}

	/**
	 * Moves a Doc to or from the Drive trash.
	 *
	 * @param string $id      Doc ID.
	 * @param bool   $trashed Trash state.
	 * @return array|WP_Error
	 */
	public static function set_trashed( $id, $trashed ) {
		$url = self::API . 'files/' . rawurlencode( $id ) . '?supportsAllDrives=true&fields=id';
		return self::request(
			'PATCH',
			$url,
			array(
				'headers' => array( 'Content-Type' => 'application/json; charset=UTF-8' ),
				'body'    => wp_json_encode( array( 'trashed' => (bool) $trashed ) ),
			)
		);
	}

	/**
	 * Link to a Doc.
	 *
	 * @param string $id Doc ID.
	 * @return string
	 */
	public static function doc_url( $id ) {
		return 'https://docs.google.com/document/d/' . rawurlencode( $id ) . '/edit';
	}

	/* ---------- HTTP ---------- */

	/**
	 * Multipart (metadata + HTML) upload.
	 *
	 * @param string $method HTTP method.
	 * @param string $url    URL.
	 * @param array  $meta   Metadata.
	 * @param string $html   HTML.
	 * @return array|WP_Error
	 */
	private static function multipart( $method, $url, array $meta, $html ) {
		$boundary = 'dknm' . wp_generate_password( 24, false );
		$body     = "--{$boundary}\r\n"
			. "Content-Type: application/json; charset=UTF-8\r\n\r\n"
			. wp_json_encode( $meta ) . "\r\n"
			. "--{$boundary}\r\n"
			. "Content-Type: text/html; charset=UTF-8\r\n\r\n"
			. $html . "\r\n"
			. "--{$boundary}--";
		return self::request(
			$method,
			$url,
			array(
				'headers' => array( 'Content-Type' => 'multipart/related; boundary=' . $boundary ),
				'body'    => $body,
				'timeout' => 90,
			)
		);
	}

	/**
	 * Authorized request; refreshes the access token once on a 401.
	 *
	 * @param string $method  HTTP method.
	 * @param string $url     URL.
	 * @param array  $args    Request args.
	 * @param bool   $retried Internal.
	 * @return array|WP_Error
	 */
	public static function request( $method, $url, array $args = array(), $retried = false ) {
		$token = self::access_token();
		if ( is_wp_error( $token ) ) {
			return $token;
		}
		$args            = array_merge( array( 'timeout' => 30 ), $args );
		$args['method']  = $method;
		$args['headers'] = array_merge( $args['headers'] ?? array(), array( 'Authorization' => 'Bearer ' . $token ) );

		$res  = wp_remote_request( $url, $args );
		$code = is_wp_error( $res ) ? 0 : (int) wp_remote_retrieve_response_code( $res );
		if ( 401 === $code && ! $retried ) {
			delete_transient( self::ACCESS_TRANSIENT );
			return self::request( $method, $url, $args, true );
		}
		return self::decode( $res );
	}

	/**
	 * Normalizes a response into decoded JSON or a WP_Error with a useful code.
	 *
	 * @param array|WP_Error $res Response.
	 * @return array|WP_Error
	 */
	private static function decode( $res ) {
		if ( is_wp_error( $res ) ) {
			/* translators: %s: network error message. */
			return new WP_Error( 'dknm_gdocs_retry', sprintf( __( 'Network error: %s', 'dk-post-sync-for-google-docs' ), $res->get_error_message() ) );
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		$body = (string) wp_remote_retrieve_body( $res );
		$data = '' === $body ? array() : json_decode( $body, true );
		if ( $code >= 200 && $code < 300 ) {
			return is_array( $data ) ? $data : array();
		}

		$message = 'HTTP ' . $code;
		$reason  = '';
		if ( is_array( $data ) ) {
			if ( isset( $data['error'] ) && is_string( $data['error'] ) ) {
				$reason  = $data['error'];
				$message = $data['error'] . ( isset( $data['error_description'] ) ? ': ' . $data['error_description'] : '' );
			} elseif ( isset( $data['error']['message'] ) ) {
				$message = (string) $data['error']['message'];
				$reason  = (string) ( $data['error']['errors'][0]['reason'] ?? '' );
			}
		}

		if ( in_array( $reason, array( 'invalid_grant', 'invalid_client', 'unauthorized_client' ), true ) ) {
			return new WP_Error( $reason, $message );
		}
		if ( 404 === $code ) {
			return new WP_Error( 'dknm_gdocs_not_found', $message );
		}
		if ( 429 === $code || $code >= 500 || in_array( $reason, array( 'rateLimitExceeded', 'userRateLimitExceeded' ), true ) ) {
			return new WP_Error( 'dknm_gdocs_retry', $message );
		}
		if ( 401 === $code ) {
			return new WP_Error( 'dknm_gdocs_auth', $message );
		}
		return new WP_Error( 'dknm_gdocs_http', $message );
	}
}
