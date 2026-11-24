<?php
/**
 * The sync queue: what triggers a post to be (re)synced, and the worker that
 * pushes queued posts to Google Drive.
 *
 * State lives in post meta so it travels with the post:
 *   _dknm_gdocs_queued    unix time the post entered the queue (present = queued)
 *   _dknm_gdocs_doc_id    Google Doc ID
 *   _dknm_gdocs_folder    folder the Doc was last written into
 *   _dknm_gdocs_hash      sha1 of the last uploaded HTML (skips unchanged posts)
 *   _dknm_gdocs_synced    unix time of the last successful write
 *   _dknm_gdocs_trashed   1 while the Doc sits in the Drive trash (post unpublished)
 *   _dknm_gdocs_error     last error message
 *   _dknm_gdocs_attempts  consecutive failures; at MAX_ATTEMPTS the post leaves the
 *                   queue and shows as Failed until retried or edited
 *
 * Saves never call Google. The worker runs from WP-Cron (every 5 minutes,
 * plus a one-off kick ~20s after anything is queued) and from the settings
 * page's Sync button; a lock stops the two from writing the same post at once.
 *
 * Nothing is queued, scheduled or sent until the Google connection is set
 * up and a folder is chosen (see DKNM_GDOCS_Settings::status()).
 *
 * @package DK_Post_Sync_For_Google_Docs
 */

defined( 'ABSPATH' ) || exit;

// The queue lives in post meta and its counts must be live, so the bulk
// queries below go straight to the database on purpose.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

/**
 * Sync queue and worker.
 */
final class DKNM_GDOCS_Queue {

	const M_QUEUED   = '_dknm_gdocs_queued';
	const M_DOC      = '_dknm_gdocs_doc_id';
	const M_FOLDER   = '_dknm_gdocs_folder';
	const M_HASH     = '_dknm_gdocs_hash';
	const M_SYNCED   = '_dknm_gdocs_synced';
	const M_TRASHED  = '_dknm_gdocs_trashed';
	const M_ERROR    = '_dknm_gdocs_error';
	const M_ATTEMPTS = '_dknm_gdocs_attempts';

	const HOOK         = 'dknm_gdocs_process_queue';
	const INTERVAL     = 'dknm_gdocs_five_minutes';
	const MAX_ATTEMPTS = 5;
	const LOG_OPTION   = 'dknm_gdocs_log';
	const LOG_MAX      = 200;
	const LOCK_OPTION  = 'dknm_gdocs_lock';
	const LOCK_TTL     = 300;
	const PAUSE_OPTION = 'dknm_gdocs_paused';
	const RUN_OPTION   = 'dknm_gdocs_run';
	const ORPHANS      = 'dknm_gdocs_orphans';

	/** Post meta keys whose change should resync the post. */
	const WATCHED_META = array( '_thumbnail_id' );

	/**
	 * Post IDs already queued in this request.
	 *
	 * @var array
	 */
	private static $queued_this_request = array();

	/**
	 * Init.
	 */
	public static function init(): void {
		add_filter( 'cron_schedules', array( __CLASS__, 'schedules' ) ); // phpcs:ignore WordPress.WP.CronInterval.CronSchedulesInterval -- 5-minute batches; each run exits at once when the queue is empty.
		add_action( 'init', array( __CLASS__, 'schedule' ) );
		add_action( self::HOOK, array( __CLASS__, 'cron' ) );

		add_action( 'wp_after_insert_post', array( __CLASS__, 'on_save' ), 20, 2 );
		add_action( 'transition_post_status', array( __CLASS__, 'on_transition' ), 20, 3 );
		add_action( 'set_object_terms', array( __CLASS__, 'on_terms' ), 20, 4 );
		add_action( 'added_post_meta', array( __CLASS__, 'on_meta' ), 20, 3 );
		add_action( 'updated_post_meta', array( __CLASS__, 'on_meta' ), 20, 3 );
		add_action( 'deleted_post_meta', array( __CLASS__, 'on_meta' ), 20, 3 );
		add_action( 'before_delete_post', array( __CLASS__, 'on_delete' ), 10, 2 );
	}

	/* ---------- Scheduling ---------- */

	/**
	 * Schedules.
	 *
	 * @param mixed $s S.
	 */
	public static function schedules( $s ) {
		// A 5-minute batch keeps Docs close to live; each run exits at once when the queue is empty.
		$s[ self::INTERVAL ] = array(
			'interval' => 300,
			'display'  => __( 'Every 5 minutes (DK Post Sync for Google Docs)', 'dk-post-sync-for-google-docs' ),
		);
		return $s;
	}

	/**
	 * Schedule.
	 */
	public static function schedule(): void {
		if ( ! DKNM_GDOCS_Settings::ready() ) {
			// Not connected (or no folder): no background job at all.
			if ( wp_next_scheduled( self::HOOK ) ) {
				self::unschedule();
			}
			return;
		}
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + 60, self::INTERVAL, self::HOOK );
		}
	}

	/**
	 * Unschedule.
	 */
	public static function unschedule(): void {
		wp_clear_scheduled_hook( self::HOOK );
		wp_clear_scheduled_hook( self::HOOK, array( 'kick' ) );
	}

	/**
	 * One-off run shortly after something is queued, so new posts appear within a minute or two.
	 */
	public static function kick(): void {
		if ( ! DKNM_GDOCS_Settings::ready() ) {
			return;
		}
		if ( ! wp_next_scheduled( self::HOOK, array( 'kick' ) ) ) {
			wp_schedule_single_event( time() + 20, self::HOOK, array( 'kick' ) );
		}
	}

	/**
	 * Cron.
	 */
	public static function cron(): void {
		self::process( 25, 45.0 );
	}

	/* ---------- Triggers ---------- */

	/**
	 * On save.
	 *
	 * @param mixed $post_id Post id.
	 * @param mixed $post    Post.
	 */
	public static function on_save( $post_id, $post ): void {
		self::maybe_enqueue( $post );
	}

	/**
	 * On transition.
	 *
	 * @param string  $new_status New status.
	 * @param string  $old_status Old status.
	 * @param WP_Post $post       Post.
	 */
	public static function on_transition( $new_status, $old_status, $post ): void {
		if ( $new_status !== $old_status ) {
			self::maybe_enqueue( $post );
		}
	}

	/**
	 * On terms.
	 *
	 * @param mixed $object_id Object id.
	 * @param mixed $terms     Terms.
	 * @param mixed $tt_ids    Tt ids.
	 * @param mixed $taxonomy  Taxonomy.
	 */
	public static function on_terms( $object_id, $terms, $tt_ids, $taxonomy ): void {
		if ( in_array( $taxonomy, array( 'category', 'post_tag' ), true ) ) {
			self::maybe_enqueue( get_post( (int) $object_id ) );
		}
	}

	/**
	 * On meta.
	 *
	 * @param mixed $meta_id   Meta id.
	 * @param mixed $object_id Object id.
	 * @param mixed $meta_key  Meta key.
	 */
	public static function on_meta( $meta_id, $object_id, $meta_key ): void {
		if ( in_array( $meta_key, self::WATCHED_META, true ) || in_array( $meta_key, DKNM_GDOCS_Exporter::seo_meta_keys(), true ) ) {
			self::maybe_enqueue( get_post( (int) $object_id ) );
		}
	}

	/**
	 * Permanent delete: the post meta is about to vanish, so remember the Doc to trash.
	 *
	 * @param mixed $post_id Post id.
	 * @param mixed $post    Post.
	 */
	public static function on_delete( $post_id, $post = null ): void {
		if ( ! DKNM_GDOCS_Settings::should_queue() ) {
			return;
		}
		$post = $post ? $post : get_post( $post_id );
		if ( ! $post || 'post' !== $post->post_type ) {
			return;
		}
		$doc = (string) get_post_meta( $post_id, self::M_DOC, true );
		if ( '' === $doc || get_post_meta( $post_id, self::M_TRASHED, true ) ) {
			return;
		}
		$orphans   = (array) get_option( self::ORPHANS, array() );
		$orphans[] = array(
			'doc'     => $doc,
			'post_id' => (int) $post_id,
			'title'   => $post->post_title,
		);
		update_option( self::ORPHANS, $orphans, false );
		self::kick();
	}

	/**
	 * Published posts, and any post that already has a Doc (so unpublishing trashes it).
	 *
	 * @param mixed $post Post.
	 */
	public static function maybe_enqueue( $post ): void {
		if ( ! DKNM_GDOCS_Settings::should_queue() ) {
			return;
		}
		if ( ! $post instanceof WP_Post || 'post' !== $post->post_type ) {
			return;
		}
		if ( ! self::is_public( $post ) && '' === (string) get_post_meta( $post->ID, self::M_DOC, true ) ) {
			return;
		}
		self::enqueue( $post->ID );
	}

	/**
	 * Published and not password-protected: the only posts whose content may go to Drive.
	 *
	 * @param WP_Post $post Post.
	 */
	public static function is_public( WP_Post $post ): bool {
		return 'publish' === $post->post_status && '' === (string) $post->post_password;
	}

	/**
	 * Enqueue.
	 *
	 * @param int $post_id Post id.
	 */
	public static function enqueue( int $post_id ): void {
		if ( isset( self::$queued_this_request[ $post_id ] ) ) {
			return;
		}
		self::$queued_this_request[ $post_id ] = true;
		if ( ! get_post_meta( $post_id, self::M_QUEUED, true ) ) {
			update_post_meta( $post_id, self::M_QUEUED, time() );
		}
		delete_post_meta( $post_id, self::M_ATTEMPTS );
		self::kick();
	}

	/**
	 * Queues every published post plus every post that has a Doc. Returns the queue size.
	 */
	public static function enqueue_all(): int {
		global $wpdb;
		$now = time();
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE meta_key IN (%s, %s)", self::M_QUEUED, self::M_ATTEMPTS ) );
		$wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$wpdb->postmeta} (post_id, meta_key, meta_value)
				 SELECT p.ID, %s, %s FROM {$wpdb->posts} p
				 WHERE p.post_type = 'post'
				   AND ( ( p.post_status = 'publish' AND p.post_password = '' )
				         OR EXISTS ( SELECT 1 FROM {$wpdb->postmeta} d WHERE d.post_id = p.ID AND d.meta_key = %s AND d.meta_value <> '' ) )",
				self::M_QUEUED,
				(string) $now,
				self::M_DOC
			)
		);
		self::flush_meta_cache();
		$total = self::count_queued();
		update_option(
			self::RUN_OPTION,
			array(
				'started' => $now,
				'total'   => $total,
			),
			false
		);
		self::log( 0, 'sync', sprintf( 'Sync all started: %d posts queued.', $total ) );
		self::kick();
		return $total;
	}

	/**
	 * Puts failed posts back in the queue.
	 */
	public static function retry_failed(): int {
		$ids = self::failed_ids( 1000 );
		foreach ( $ids as $id ) {
			delete_post_meta( $id, self::M_ATTEMPTS );
			update_post_meta( $id, self::M_QUEUED, time() );
		}
		if ( $ids ) {
			self::log( 0, 'retry', sprintf( 'Re-queued %d failed posts.', count( $ids ) ) );
			self::kick();
		}
		return count( $ids );
	}

	/**
	 * Clear queue.
	 */
	public static function clear_queue(): int {
		global $wpdb;
		$n = (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE meta_key = %s", self::M_QUEUED ) );
		self::flush_meta_cache();
		delete_option( self::RUN_OPTION );
		self::log( 0, 'clear', sprintf( 'Queue cleared (%d posts removed).', $n ) );
		return $n;
	}

	/**
	 * Direct SQL above bypasses the meta cache, so drop it.
	 */
	private static function flush_meta_cache(): void {
		if ( function_exists( 'wp_cache_supports' ) && wp_cache_supports( 'flush_group' ) ) {
			wp_cache_flush_group( 'post_meta' );
		} else {
			wp_cache_flush();
		}
	}

	/* ---------- Pause / lock ---------- */

	/**
	 * Paused.
	 */
	public static function paused(): bool {
		return (bool) get_option( self::PAUSE_OPTION, false );
	}

	/**
	 * Set paused.
	 *
	 * @param bool $paused Paused.
	 */
	public static function set_paused( bool $paused ): void {
		update_option( self::PAUSE_OPTION, $paused ? 1 : 0, false );
		self::log( 0, $paused ? 'pause' : 'resume', $paused ? 'Sync paused.' : 'Sync resumed.' );
		if ( ! $paused ) {
			self::kick();
		}
	}

	/**
	 * Lock.
	 */
	private static function lock(): bool {
		$now = time();
		if ( add_option( self::LOCK_OPTION, $now, '', false ) ) {
			return true;
		}
		$held = (int) get_option( self::LOCK_OPTION, 0 );
		if ( $now - $held > self::LOCK_TTL ) {
			update_option( self::LOCK_OPTION, $now, false );
			return true;
		}
		return false;
	}

	/**
	 * Unlock.
	 */
	private static function unlock(): void {
		delete_option( self::LOCK_OPTION );
	}

	/* ---------- Worker ---------- */

	/**
	 * Processes up to $max queued posts within $budget seconds.
	 *
	 * @param int   $max    Most posts to process.
	 * @param float $budget Seconds to spend.
	 * @return array{processed:int,results:array,status:string,message:string}
	 */
	public static function process( int $max = 10, float $budget = 20.0 ): array {
		$out = array(
			'processed' => 0,
			'results'   => array(),
			'status'    => 'ok',
			'message'   => '',
		);
		// Gate: no remote call of any kind until the connection is valid.
		if ( ! DKNM_GDOCS_Settings::is_connected() ) {
			return array_merge(
				$out,
				array(
					'status'  => 'blocked',
					'message' => __( 'Set up the Google connection first.', 'dk-post-sync-for-google-docs' ),
				)
			);
		}
		if ( '' === DKNM_GDOCS_Settings::folder_id() ) {
			return array_merge(
				$out,
				array(
					'status'  => 'blocked',
					'message' => __( 'Choose a Google Drive folder first.', 'dk-post-sync-for-google-docs' ),
				)
			);
		}
		if ( self::paused() ) {
			return array_merge(
				$out,
				array(
					'status'  => 'paused',
					'message' => 'Sync is paused.',
				)
			);
		}
		if ( ! self::lock() ) {
			return array_merge(
				$out,
				array(
					'status'  => 'busy',
					'message' => 'Another sync batch is running (cron).',
				)
			);
		}

		$start = microtime( true );
		try {
			self::process_orphans();
			foreach ( self::queued_ids( $max ) as $id ) {
				if ( microtime( true ) - $start > $budget ) {
					break;
				}
				$r = self::process_one( $id );
				++$out['processed'];
				$out['results'][] = array(
					'post_id' => $id,
					'result'  => $r['result'],
					'message' => $r['message'],
				);
				if ( 'stop' === $r['result'] ) {
					$out['status']  = 'error';
					$out['message'] = $r['message'];
					break;
				}
			}
		} finally {
			self::unlock();
		}

		if ( 0 === self::count_queued() && get_option( self::RUN_OPTION ) ) {
			$run = (array) get_option( self::RUN_OPTION );
			if ( empty( $run['finished'] ) ) {
				$run['finished'] = time();
				update_option( self::RUN_OPTION, $run, false );
				self::log( 0, 'sync', 'Queue empty — sync complete.' );
			}
		}
		return $out;
	}

	/**
	 * Process one.
	 *
	 * @param int $id Id.
	 */
	private static function process_one( int $id ): array {
		$post = get_post( $id );
		if ( ! $post || 'post' !== $post->post_type ) {
			delete_post_meta( $id, self::M_QUEUED );
			return array(
				'result'  => 'removed',
				'message' => 'Not a blog post any more; skipped.',
			);
		}

		$folder  = DKNM_GDOCS_Settings::folder_id();
		$doc_id  = (string) get_post_meta( $id, self::M_DOC, true );
		$trashed = (bool) get_post_meta( $id, self::M_TRASHED, true );

		// Not public (unpublished or password-protected): move its Doc to the
		// Drive trash; making it public again restores the same Doc.
		if ( ! self::is_public( $post ) ) {
			$why = 'publish' === $post->post_status ? 'password-protected' : $post->post_status;
			if ( '' !== $doc_id && ! $trashed ) {
				$r = DKNM_GDOCS_Google::set_trashed( $doc_id, true );
				if ( is_wp_error( $r ) && 'dknm_gdocs_not_found' !== $r->get_error_code() ) {
					return self::fail( $id, $r );
				}
				update_post_meta( $id, self::M_TRASHED, 1 );
				self::log( $id, 'trashed', 'Post is ' . $why . '; Doc moved to Drive trash.', $doc_id );
			}
			self::done( $id );
			return array(
				'result'  => 'trashed',
				'message' => 'Not public (' . $why . '); no Doc kept.',
			);
		}

		$built = DKNM_GDOCS_Exporter::build( $post );
		$hash  = sha1( $folder . "\n" . $built['name'] . "\n" . $built['description'] . "\n" . $built['html'] );
		if ( '' !== $doc_id && ! $trashed && $hash === get_post_meta( $id, self::M_HASH, true ) && get_post_meta( $id, self::M_FOLDER, true ) === $folder ) { // phpcs:ignore WordPress.PHP.YodaConditions.NotYoda -- Both sides are variables.
			self::done( $id );
			return array(
				'result'  => 'unchanged',
				'message' => 'Unchanged since last sync.',
			);
		}

		$meta = array(
			'name'          => $built['name'],
			'description'   => $built['description'],
			'appProperties' => array(
				'dknm_gdocs_post_id' => (string) $id,
				'dknm_gdocs_site'    => (string) wp_parse_url( home_url(), PHP_URL_HOST ),
			),
		);

		if ( '' === $doc_id ) {
			$found = DKNM_GDOCS_Google::find_doc( $id, $folder );
			if ( is_wp_error( $found ) ) {
				return self::fail( $id, $found );
			}
			$doc_id = $found;
		}

		$action = 'updated';
		if ( '' !== $doc_id ) {
			$old_folder = (string) get_post_meta( $id, self::M_FOLDER, true );
			$moving     = '' !== $old_folder && $old_folder !== $folder;
			$r          = DKNM_GDOCS_Google::update_doc( $doc_id, $meta + array( 'trashed' => false ), $built['html'], $moving ? $folder : '', $moving ? $old_folder : '' );
			if ( is_wp_error( $r ) ) {
				if ( 'dknm_gdocs_not_found' !== $r->get_error_code() ) {
					return self::fail( $id, $r );
				}
				$doc_id = ''; // Deleted in Drive by hand: make a fresh one.
			}
		}
		if ( '' === $doc_id ) {
			$r = DKNM_GDOCS_Google::create_doc( $meta + array( 'parents' => array( $folder ) ), $built['html'] );
			if ( is_wp_error( $r ) ) {
				return self::fail( $id, $r );
			}
			if ( empty( $r['id'] ) ) {
				return self::fail( $id, new WP_Error( 'dknm_gdocs_http', 'Drive returned no file ID.' ) );
			}
			$doc_id = (string) $r['id'];
			$action = 'created';
		}

		update_post_meta( $id, self::M_DOC, $doc_id );
		update_post_meta( $id, self::M_FOLDER, $folder );
		update_post_meta( $id, self::M_HASH, $hash );
		update_post_meta( $id, self::M_SYNCED, time() );
		delete_post_meta( $id, self::M_TRASHED );
		self::done( $id );
		self::log( $id, $action, ( 'created' === $action ? 'Doc created: ' : 'Doc updated: ' ) . $built['name'], $doc_id );
		return array(
			'result'  => $action,
			'message' => $built['name'],
		);
	}

	/**
	 * Done.
	 *
	 * @param int $id Id.
	 */
	private static function done( int $id ): void {
		delete_post_meta( $id, self::M_QUEUED );
		delete_post_meta( $id, self::M_ERROR );
		delete_post_meta( $id, self::M_ATTEMPTS );
	}

	/**
	 * Fail.
	 *
	 * @param int      $id  Id.
	 * @param WP_Error $err Err.
	 */
	private static function fail( int $id, WP_Error $err ): array {
		$code     = $err->get_error_code();
		$message  = $err->get_error_message();
		$attempts = (int) get_post_meta( $id, self::M_ATTEMPTS, true ) + 1;
		update_post_meta( $id, self::M_ERROR, $message );

		// Auth / rate-limit / outage problems are not this post's fault: keep it
		// queued without spending an attempt, and stop the batch.
		if ( in_array( $code, array( 'dknm_gdocs_auth', 'dknm_gdocs_not_connected', 'dknm_gdocs_retry', 'invalid_grant' ), true ) ) {
			self::log( $id, 'error', 'Paused batch: ' . $message );
			return array(
				'result'  => 'stop',
				'message' => $message,
			);
		}

		update_post_meta( $id, self::M_ATTEMPTS, $attempts );
		if ( $attempts >= self::MAX_ATTEMPTS ) {
			delete_post_meta( $id, self::M_QUEUED );
			self::log( $id, 'failed', sprintf( 'Gave up after %d attempts: %s', $attempts, $message ) );
		} else {
			// Move to the back of the queue so one bad post can't block the rest.
			update_post_meta( $id, self::M_QUEUED, time() );
			self::log( $id, 'error', sprintf( 'Attempt %d/%d failed: %s', $attempts, self::MAX_ATTEMPTS, $message ) );
		}
		return array(
			'result'  => 'failed',
			'message' => $message,
		);
	}

	/**
	 * Process orphans.
	 */
	private static function process_orphans(): void {
		$orphans = (array) get_option( self::ORPHANS, array() );
		if ( ! $orphans ) {
			return;
		}
		$left = array();
		foreach ( $orphans as $o ) {
			$r = DKNM_GDOCS_Google::set_trashed( (string) $o['doc'], true );
			if ( is_wp_error( $r ) && 'dknm_gdocs_not_found' !== $r->get_error_code() ) {
				$o['tries'] = (int) ( $o['tries'] ?? 0 ) + 1;
				if ( $o['tries'] < self::MAX_ATTEMPTS ) {
					$left[] = $o;
				}
				self::log( (int) $o['post_id'], 'error', 'Could not trash Doc of deleted post: ' . $r->get_error_message(), (string) $o['doc'] );
				continue;
			}
			self::log( (int) $o['post_id'], 'trashed', 'Post deleted; Doc moved to Drive trash: ' . $o['title'], (string) $o['doc'] );
		}
		update_option( self::ORPHANS, $left, false );
	}

	/* ---------- Reporting ---------- */

	/**
	 * Queued ids.
	 *
	 * @param int $limit Limit.
	 */
	private static function queued_ids( int $limit ): array {
		global $wpdb;
		return array_map(
			'intval',
			$wpdb->get_col(
				$wpdb->prepare(
					"SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s ORDER BY CAST(meta_value AS UNSIGNED), post_id LIMIT %d",
					self::M_QUEUED,
					$limit
				)
			)
		);
	}

	/**
	 * Failed ids.
	 *
	 * @param int $limit Limit.
	 */
	private static function failed_ids( int $limit ): array {
		global $wpdb;
		return array_map(
			'intval',
			$wpdb->get_col(
				$wpdb->prepare(
					"SELECT a.post_id FROM {$wpdb->postmeta} a
					 LEFT JOIN {$wpdb->postmeta} q ON q.post_id = a.post_id AND q.meta_key = %s
					 WHERE a.meta_key = %s AND CAST(a.meta_value AS UNSIGNED) >= %d AND q.meta_id IS NULL
					 LIMIT %d",
					self::M_QUEUED,
					self::M_ATTEMPTS,
					self::MAX_ATTEMPTS,
					$limit
				)
			)
		);
	}

	/**
	 * Count queued.
	 */
	public static function count_queued(): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = %s", self::M_QUEUED ) );
	}

	/**
	 * Counts.
	 */
	public static function counts(): array {
		global $wpdb;
		$published = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'post' AND post_status = 'publish' AND post_password = ''" );
		$in_drive  = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->posts} p
				 JOIN {$wpdb->postmeta} d ON d.post_id = p.ID AND d.meta_key = %s AND d.meta_value <> ''
				 LEFT JOIN {$wpdb->postmeta} t ON t.post_id = p.ID AND t.meta_key = %s
				 WHERE p.post_type = 'post' AND p.post_status = 'publish' AND p.post_password = '' AND t.meta_id IS NULL",
				self::M_DOC,
				self::M_TRASHED
			)
		);
		$trashed   = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = %s", self::M_TRASHED ) );
		$last      = (int) $wpdb->get_var( $wpdb->prepare( "SELECT MAX(CAST(meta_value AS UNSIGNED)) FROM {$wpdb->postmeta} WHERE meta_key = %s", self::M_SYNCED ) );
		return array(
			'published' => $published,
			'in_drive'  => $in_drive,
			'missing'   => max( 0, $published - $in_drive ),
			'queued'    => self::count_queued(),
			'failed'    => count( self::failed_ids( 100000 ) ),
			'trashed'   => $trashed,
			'last_sync' => $last,
		);
	}

	/**
	 * Rows for the queue and failed tables.
	 *
	 * @param string $which Which.
	 * @param int    $limit Limit.
	 */
	public static function items( string $which, int $limit = 50 ): array {
		$ids  = 'failed' === $which ? self::failed_ids( $limit ) : self::queued_ids( $limit );
		$rows = array();
		foreach ( $ids as $id ) {
			$post   = get_post( $id );
			$doc    = (string) get_post_meta( $id, self::M_DOC, true );
			$rows[] = array(
				'id'       => $id,
				'title'    => $post ? ( '' !== $post->post_title ? wp_specialchars_decode( $post->post_title, ENT_QUOTES ) : '(no title)' ) : '(deleted)',
				'status'   => $post ? $post->post_status : '',
				'edit'     => $post ? (string) get_edit_post_link( $id, 'raw' ) : '',
				'queued'   => (int) get_post_meta( $id, self::M_QUEUED, true ),
				'action'   => ! $post || ! self::is_public( $post ) ? 'Trash Doc' : ( '' === $doc ? 'Create Doc' : 'Update Doc' ),
				'attempts' => (int) get_post_meta( $id, self::M_ATTEMPTS, true ),
				'error'    => (string) get_post_meta( $id, self::M_ERROR, true ),
				'doc'      => '' === $doc ? '' : DKNM_GDOCS_Google::doc_url( $doc ),
			);
		}
		return $rows;
	}

	/**
	 * Log.
	 *
	 * @param int    $post_id Post id.
	 * @param string $action  Action.
	 * @param string $message Message.
	 * @param string $doc_id  Doc id.
	 */
	public static function log( int $post_id, string $action, string $message, string $doc_id = '' ): void {
		$log = get_option( self::LOG_OPTION, array() );
		$log = is_array( $log ) ? $log : array();
		array_unshift(
			$log,
			array(
				't'       => time(),
				'post_id' => $post_id,
				'action'  => $action,
				'msg'     => $message,
				'doc'     => $doc_id,
				'via'     => wp_doing_cron() ? 'cron' : ( wp_doing_ajax() ? 'admin' : 'site' ),
			)
		);
		update_option( self::LOG_OPTION, array_slice( $log, 0, self::LOG_MAX ), false );
	}

	/**
	 * Get log.
	 *
	 * @param int $limit Limit.
	 */
	public static function get_log( int $limit = 50 ): array {
		$log = get_option( self::LOG_OPTION, array() );
		$out = array();
		foreach ( array_slice( is_array( $log ) ? $log : array(), 0, $limit ) as $e ) {
			$e['doc_url'] = ! empty( $e['doc'] ) ? DKNM_GDOCS_Google::doc_url( $e['doc'] ) : '';
			$out[]        = $e;
		}
		return $out;
	}
}
