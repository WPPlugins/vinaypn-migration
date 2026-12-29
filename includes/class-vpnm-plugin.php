<?php
/**
 * Wires everything into WordPress: admin page, AJAX actions, downloads, schedules.
 *
 * @package VinayPN_Migration
 */

defined( 'ABSPATH' ) || exit;

class VPNM_Plugin {

	const SUPPORT_URL = 'https://vinaypn.org/';

	const CAP = 'manage_options';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( VPNM_FILE ), array( __CLASS__, 'action_links' ) );
		add_filter( 'plugin_row_meta', array( __CLASS__, 'row_meta' ), 10, 2 );

		foreach ( array( 'start', 'step', 'cancel', 'upload_start', 'upload_chunk', 'upload_finish', 'preview', 'key', 'revoke', 'check_key', 'backups', 'delete', 'undo', 'drop_undo', 'settings', 'status' ) as $a ) {
			add_action( 'wp_ajax_vpnm_' . $a, array( __CLASS__, 'ajax_' . $a ) );
		}
		add_action( 'wp_ajax_vpnm_remote', array( 'VPNM_Remote', 'handle' ) );
		add_action( 'wp_ajax_nopriv_vpnm_remote', array( 'VPNM_Remote', 'handle' ) );
		add_action( 'wp_ajax_nopriv_vpnm_bg', array( __CLASS__, 'background' ) );
		add_action( 'wp_ajax_vpnm_bg', array( __CLASS__, 'background' ) );
		add_action( 'admin_post_vpnm_download', array( __CLASS__, 'download' ) );

		add_action( 'vpnm_scheduled_backup', array( __CLASS__, 'scheduled_backup' ) );
		add_action( 'vpnm_bg_cron', array( __CLASS__, 'background_cron' ) );
		add_action( 'vpnm_daily_cleanup', array( 'VPNM_Job', 'cleanup' ) );
		add_action( 'init', array( 'VPNM_Importer', 'after_import_cleanup' ), 1 );
		add_action( 'admin_init', array( 'VPNM_Importer', 'after_import_htaccess' ) );
		add_filter( 'cron_schedules', array( __CLASS__, 'cron_schedules' ) );

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			require_once VPNM_DIR . 'includes/class-vpnm-cli.php';
			WP_CLI::add_command( 'vinaypn', 'VPNM_CLI' );
		}
	}

	/** "Help & support" link under the plugin on the Plugins screen. */
	public static function row_meta( $links, $file ) {
		if ( plugin_basename( VPNM_FILE ) === $file ) {
			$links[] = '<a href="' . esc_url( self::SUPPORT_URL ) . '" target="_blank" rel="noopener">' . esc_html__( 'Help & support', 'vinaypn-migration' ) . '</a>';
		}
		return $links;
	}

	public static function activate() {
		VPNM_Storage::dir();
		if ( ! wp_next_scheduled( 'vpnm_daily_cleanup' ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'vpnm_daily_cleanup' );
		}
	}

	public static function deactivate() {
		wp_clear_scheduled_hook( 'vpnm_daily_cleanup' );
		wp_clear_scheduled_hook( 'vpnm_scheduled_backup' );
		wp_clear_scheduled_hook( 'vpnm_bg_cron' );
		VPNM_Remote::revoke();
	}

	public static function cron_schedules( $s ) {
		$s['vpnm_weekly'] = array(
			'interval' => WEEK_IN_SECONDS,
			'display'  => __( 'Once a week (VinayPN Migration)', 'vinaypn-migration' ),
		);
		return $s;
	}

	public static function menu() {
		add_menu_page(
			__( 'VinayPN Migration & Backup', 'vinaypn-migration' ),
			__( 'VinayPN Migration', 'vinaypn-migration' ),
			self::CAP,
			'vinaypn-migration',
			array( __CLASS__, 'page' ),
			'dashicons-migrate',
			76
		);
	}

	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'admin.php?page=vinaypn-migration' ) ) . '">' . esc_html__( 'Move or back up', 'vinaypn-migration' ) . '</a>' );
		return $links;
	}

	public static function assets( $hook ) {
		if ( 'toplevel_page_vinaypn-migration' !== $hook ) {
			return;
		}
		wp_enqueue_style( 'vpnm-admin', VPNM_URL . 'assets/css/admin.css', array(), VPNM_VERSION );
		wp_enqueue_script( 'vpnm-admin', VPNM_URL . 'assets/js/admin.js', array(), VPNM_VERSION, true );
		$up    = wp_convert_hr_to_bytes( ini_get( 'upload_max_filesize' ) );
		$post  = wp_convert_hr_to_bytes( ini_get( 'post_max_size' ) );
		$limit = min( $up > 0 ? $up : PHP_INT_MAX, $post > 0 ? $post : PHP_INT_MAX );
		$chunk = (int) max( 256 * KB_IN_BYTES, min( 8 * MB_IN_BYTES, $limit - 64 * KB_IN_BYTES ) );
		wp_localize_script(
			'vpnm-admin',
			'VPNM',
			array(
				'ajax'     => admin_url( 'admin-ajax.php' ),
				'nonce'    => wp_create_nonce( 'vpnm' ),
				'chunk'    => $chunk,
				'home'     => home_url(),
				'login'    => wp_login_url( admin_url( 'admin.php?page=vinaypn-migration' ) ),
				'download' => self::download_base(),
				'last'     => get_option( 'vpnm_last_import' ),
				'i18n'     => self::strings(),
			)
		);
	}

	/** Download link base (raw &, safe for JS). */
	private static function download_base() {
		return add_query_arg( array( 'action' => 'vpnm_download', '_wpnonce' => wp_create_nonce( 'vpnm_download' ) ), admin_url( 'admin-post.php' ) );
	}

	private static function strings() {
		return array(
			'working'      => __( 'Working…', 'vinaypn-migration' ),
			'keepOpen'     => __( 'Keep this tab open. If your internet drops, VinayPN Migration waits and carries on by itself.', 'vinaypn-migration' ),
			'retrying'     => __( 'Connection hiccup. Trying again in a few seconds…', 'vinaypn-migration' ),
			'failed'       => __( 'Something went wrong', 'vinaypn-migration' ),
			'uploading'    => /* translators: %1$s: amount uploaded, %2$s: total size. */ __( 'Uploading… %1$s of %2$s', 'vinaypn-migration' ),
			'confirmTitle' => __( 'Replace this site?', 'vinaypn-migration' ),
			'copied'       => __( 'Copied!', 'vinaypn-migration' ),
			'deleteAsk'    => __( 'Delete this backup? This cannot be undone.', 'vinaypn-migration' ),
			'undoAsk'      => __( 'Put the previous database back? Files that were replaced by the import stay as they are.', 'vinaypn-migration' ),
			'cancelAsk'    => __( 'Stop now?', 'vinaypn-migration' ),
			'safeNone'     => __( 'Nothing on this site was changed.', 'vinaypn-migration' ),
			'safeImport'   => __( 'The database of this site is only replaced in the very last step, but if files were already being placed, some files on this site may have been added or replaced. To bring the old files back, restore the “Before import” backup from the Backups tab, if you saved one.', 'vinaypn-migration' ),
			'safePush'     => __( 'This site was not changed. On the new site, the database is only replaced in the very last step, but if files were already being placed, some files there may have been added or replaced. To bring them back, restore the “Before import” backup from the Backups tab of the new site, if you saved one.', 'vinaypn-migration' ),
			'stopping'     => __( 'Stopping…', 'vinaypn-migration' ),
			'stopped'      => __( 'Stopped', 'vinaypn-migration' ),
			'tooLate'      => __( 'Too late to stop: the task had already finished.', 'vinaypn-migration' ),
			'stopUnknown'  => __( 'Could not confirm that the task stopped. Reload the page to check.', 'vinaypn-migration' ),
			'tryAgain'     => __( 'You can try again.', 'vinaypn-migration' ),
			'noFile'       => __( 'Please choose a .vpnm backup file.', 'vinaypn-migration' ),
			'eta'          => /* translators: %s: time remaining, for example "2 minutes". */ __( 'About %s left', 'vinaypn-migration' ),
		);
	}

	/* ------------------------------------------------------------ *
	 * AJAX
	 * ------------------------------------------------------------ */

	/**
	 * Every AJAX action of the admin page starts here: the request must carry a valid nonce
	 * and come from a user who can manage the site. Nothing is read or changed before this.
	 */
	private static function guard() {
		$nonce = isset( $_POST['nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['nonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, 'vpnm' ) ) {
			wp_send_json_error( array( 'message' => __( 'Your session has expired. Please reload the page.', 'vinaypn-migration' ) ), 403 );
		}
		if ( ! current_user_can( self::CAP ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'vinaypn-migration' ) ), 403 );
		}
	}

	/**
	 * A sanitized text field from the request. Only called after guard() has checked the nonce.
	 */
	private static function post( $key, $default = '' ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce checked in guard().
		return isset( $_POST[ $key ] ) && is_scalar( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) : $default;
	}

	/**
	 * A multi-line field (one path per line). Only called after guard() has checked the nonce.
	 */
	private static function post_lines( $key ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce checked in guard().
		return isset( $_POST[ $key ] ) && is_scalar( $_POST[ $key ] ) ? sanitize_textarea_field( wp_unslash( $_POST[ $key ] ) ) : '';
	}

	/**
	 * Extra search/replace pairs, sent as JSON. Each value is sanitized after decoding.
	 * Only called after guard() has checked the nonce.
	 */
	private static function post_pairs( $key ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce checked in guard(); decoded values are sanitized below.
		$raw   = isset( $_POST[ $key ] ) && is_scalar( $_POST[ $key ] ) ? wp_unslash( $_POST[ $key ] ) : '';
		$pairs = array();
		foreach ( (array) json_decode( (string) $raw, true ) as $p ) {
			if ( is_array( $p ) && isset( $p[0], $p[1] ) && is_scalar( $p[0] ) && is_scalar( $p[1] ) && '' !== trim( (string) $p[0] ) ) {
				$pairs[] = array( sanitize_text_field( (string) $p[0] ), sanitize_text_field( (string) $p[1] ) );
			}
		}
		return $pairs;
	}

	private static function bool( $key ) {
		return in_array( (string) self::post( $key ), array( '1', 'true', 'on' ), true );
	}

	public static function ajax_start() {
		self::guard();
		try {
			$type = sanitize_key( self::post( 'type' ) );
			if ( 'export' === $type ) {
				$job = VPNM_Job::create( 'export', array( 'task' => VPNM_Exporter::init( self::export_opts() ) ) );
			} elseif ( 'import' === $type ) {
				$path = VPNM_Storage::backup_path( self::post( 'file' ) );
				if ( ! $path ) {
					throw new VPNM_Exception( esc_html( __( 'Backup file not found.', 'vinaypn-migration' ) ) );
				}
				$extra = self::post_pairs( 'extra' );
				$job = VPNM_Job::create(
					'import',
					array(
						'task' => VPNM_Importer::init(
							$path,
							array(
								'safety'       => self::bool( 'safety' ),
								'extra_pairs'  => $extra,
								'delete_after' => self::bool( 'delete_after' ),
							)
						),
					)
				);
			} elseif ( 'push' === $type ) {
				$key   = VPNM_Remote::parse_key( self::post( 'key' ) );
				$hello = VPNM_Remote::check( self::post( 'key' ) );
				$opts  = self::export_opts();
				$opts['kind'] = 'push';
				$job   = VPNM_Job::create(
					'push',
					array(
						'task' => array(
							'step'      => 'export',
							'export'    => VPNM_Exporter::init( $opts ),
							'url'       => $key['url'],
							'secret'    => $key['secret'],
							'site'      => $hello['site'],
							'chunk'     => (int) $hello['max_chunk'],
							'safety'    => self::bool( 'safety' ),
							'keep_copy' => self::bool( 'keep_copy' ),
						),
					)
				);
			} elseif ( 'fetch' === $type ) {
				$url = esc_url_raw( trim( (string) self::post( 'url' ) ) );
				if ( ! wp_http_validate_url( $url ) ) {
					throw new VPNM_Exception( esc_html( __( 'Please paste a full link starting with https://', 'vinaypn-migration' ) ) );
				}
				$job = VPNM_Job::create(
					'fetch',
					array(
						'task' => array(
							'url'  => $url,
							'name' => VPNM_Storage::random_name( 'downloaded' ),
							'got'  => 0,
							'size' => null,
						),
					)
				);
			} else {
				throw new VPNM_Exception( esc_html( 'Unknown task.' ) );
			}
			wp_send_json_success( self::run_job( $job ) );
		} catch ( Exception $e ) {
			wp_send_json_error( array( 'message' => VPNM_Exception::text( $e ) ) );
		}
	}

	private static function export_opts() {
		return array(
			'no_media'      => self::bool( 'no_media' ),
			'no_plugins'    => self::bool( 'no_plugins' ),
			'no_themes'     => self::bool( 'no_themes' ),
			'no_revisions'  => self::bool( 'no_revisions' ),
			'no_spam'       => self::bool( 'no_spam' ),
			'no_transients' => true,
			'exclude_paths' => self::post_lines( 'exclude' ),
			'label'         => sanitize_text_field( self::post( 'label' ) ),
			'kind'          => 'manual',
		);
	}

	public static function ajax_step() {
		self::guard();
		$job = VPNM_Job::load( self::post( 'job' ) );
		if ( ! $job ) {
			wp_send_json_error( array( 'message' => __( 'This task no longer exists.', 'vinaypn-migration' ) ) );
		}
		wp_send_json_success( self::run_job( $job ) );
	}

	public static function ajax_status() {
		self::guard();
		$job = VPNM_Job::load( self::post( 'job' ) );
		wp_send_json_success( $job ? $job->public_state() : null );
	}

	public static function ajax_cancel() {
		self::guard();
		$job = VPNM_Job::load( self::post( 'job' ) );
		wp_send_json_success( $job ? self::cancel_job( $job ) : null );
	}

	/**
	 * Stop a job and return its final public state. A request that is working on the job sees the
	 * cancel flag and stops at its next safe point; this waits for that.
	 *
	 * @param VPNM_Job $job  Job.
	 * @param int      $wait Longest time to wait, in seconds.
	 */
	public static function cancel_job( VPNM_Job $job, $wait = 25 ) {
		@set_time_limit( 0 ); // phpcs:ignore
		@ignore_user_abort( true ); // phpcs:ignore
		if ( 'running' !== $job->state['status'] ) {
			return $job->public_state();
		}
		$job->request_cancel();
		$remote = 'push' === $job->state['type'];
		$told   = $remote && ! empty( $job->state['task']['rjob'] );
		if ( $told ) {
			VPNM_Remote::cancel_remote( $job->state['task'] );
		}
		$end = microtime( true ) + $wait;
		do {
			$s = self::run_job( $job ); // Takes the lock, sees the flag, marks the job cancelled.
			if ( empty( $s['busy'] ) ) {
				break;
			}
			usleep( 300000 );
		} while ( microtime( true ) < $end );
		if ( $remote && ! $told && 'cancelled' === $s['status'] ) {
			VPNM_Remote::cancel_remote( $job->state['task'] );
		}
		return $s;
	}

	/**
	 * Run one slice of a job and return its public state.
	 *
	 * @param VPNM_Job  $job     Job.
	 * @param int|null $seconds Time budget.
	 */
	public static function run_job( VPNM_Job $job, $seconds = null ) {
		if ( ! $job->lock() ) {
			$s         = $job->public_state();
			$s['busy'] = true;
			return $s;
		}
		if ( 'running' !== $job->state['status'] ) {
			$job->unlock();
			return $job->public_state();
		}
		$job->begin( $seconds );
		try {
			$st   = &$job->state['task'];
			$done = false;
			switch ( $job->state['type'] ) {
				case 'export':
					$done = VPNM_Exporter::step( $st, $job->dir, $job->clock(), $job );
					if ( $done ) {
						$job->state['result'] = self::backup_result( $st['file'] );
						$job->log( 'Backup finished: ' . $st['file'] );
					}
					break;
				case 'import':
					$done = VPNM_Importer::step( $st, $job->dir, $job->clock(), $job );
					if ( $done ) {
						$job->state['result'] = array(
							'from'   => $st['manifest']['site']['home'],
							'login'  => wp_login_url( admin_url( 'admin.php?page=vinaypn-migration' ) ),
							'safety' => isset( $st['safety_file'] ) ? $st['safety_file'] : null,
							'skipped'=> isset( $st['files']['skipped'] ) ? count( $st['files']['skipped'] ) : 0,
						);
						if ( ! empty( $st['opts']['delete_after'] ) ) {
							@unlink( $st['archive'] ); // phpcs:ignore
							@unlink( $st['archive'] . '.json' ); // phpcs:ignore
						}
					}
					break;
				case 'push':
					$done = VPNM_Remote::step( $st, $job->dir, $job->clock(), $job );
					if ( $done ) {
						$job->state['result'] = array( 'site' => $st['site'] );
					}
					break;
				case 'fetch':
					$done = self::fetch_step( $st, $job );
					if ( $done ) {
						$job->state['result'] = array(
							'file'    => $st['name'],
							'preview' => VPNM_Importer::preview( VPNM_Storage::dir() . '/' . $st['name'] ),
						);
					}
					break;
			}
			unset( $st );
			if ( $done ) {
				$job->state['status']   = 'done';
				$job->state['progress'] = 100;
				$job->state['message']  = __( 'Finished', 'vinaypn-migration' );
			} elseif ( $job->cancel_requested() ) {
				$job->state['status'] = 'cancelled';
				$job->log( 'Cancelled.' );
				self::cleanup_failed( $job );
			}
		} catch ( Exception $e ) {
			$job->state['status'] = 'error';
			$job->state['error']  = VPNM_Exception::text( $e );
			$job->log( 'Error: ' . VPNM_Exception::text( $e ) );
			self::cleanup_failed( $job );
		} catch ( Error $e ) {
			$job->state['status'] = 'error';
			$job->state['error']  = sprintf( 'PHP error: %s (%s:%d)', VPNM_Exception::text( $e ), basename( $e->getFile() ), $e->getLine() );
			$job->log( $job->state['error'] );
			self::cleanup_failed( $job );
		}
		$job->save();
		$job->unlock();
		return $job->public_state();
	}

	/**
	 * After a failure or cancel: drop half-imported temp tables and partial files.
	 * The live database is untouched because the switch happens only at the very end; files already placed stay.
	 */
	private static function cleanup_failed( VPNM_Job $job ) {
		if ( 'import' === $job->state['type'] ) {
			$step = isset( $job->state['task']['step'] ) ? $job->state['task']['step'] : '';
			if ( 'done' !== $step ) {
				VPNM_Database::drop_with( VPNM_Database::TMP );
			}
		}
		// The database copy and partial archives are no use to anyone now: do not leave them on the server.
		foreach ( array( '*.part', '*.vpnmdb', 'files.txt', 'piece.tmp' ) as $pattern ) {
			foreach ( (array) glob( $job->dir . '/' . $pattern ) as $f ) {
				wp_delete_file( $f );
			}
		}
		// Unfinished download from a link.
		if ( 'fetch' === $job->state['type'] && ! empty( $job->state['task']['name'] ) ) {
			$part = VPNM_Storage::dir() . '/' . wp_basename( $job->state['task']['name'] ) . '.part';
			if ( file_exists( $part ) ) {
				wp_delete_file( $part );
			}
		}
	}

	private static function backup_result( $file ) {
		$p = VPNM_Storage::dir() . '/' . $file;
		return array(
			'file'     => $file,
			'size'     => VPNM_Archive::filesize64( $p ),
			'download' => add_query_arg( 'file', rawurlencode( $file ), self::download_base() ),
		);
	}

	/**
	 * Download a backup from a link in pieces (Range requests), resumable.
	 */
	private static function fetch_step( array &$st, VPNM_Job $job ) {
		$dest = VPNM_Storage::dir() . '/' . $st['name'] . '.part';
		while ( $job->time_left() > 0 ) {
			$from = $st['got'];
			$to   = $from + 16 * MB_IN_BYTES - 1;
			$tmp  = $job->dir . '/piece.tmp';
			$res  = wp_safe_remote_get(
				$st['url'],
				array(
					'timeout'  => 60,
					'stream'   => true,
					'filename' => $tmp,
					'headers'  => array( 'Range' => 'bytes=' . $from . '-' . $to ),
				)
			);
			if ( is_wp_error( $res ) ) {
				throw new VPNM_Exception( esc_html( sprintf( /* translators: %s: error message from the server. */ __( 'Could not download the file: %s', 'vinaypn-migration' ), $res->get_error_message() ) ) );
			}
			$code = (int) wp_remote_retrieve_response_code( $res );
			if ( 200 !== $code && 206 !== $code ) {
				throw new VPNM_Exception( esc_html( sprintf( /* translators: %d: HTTP status code. */ __( 'The link answered with HTTP %d. Make sure it is a direct download link.', 'vinaypn-migration' ), $code ) ) );
			}
			$len = VPNM_Archive::filesize64( $tmp );
			if ( 200 === $code ) {
				// Server ignored Range: we received the whole file at once.
				VPNM_Storage::move( $tmp, $dest );
				$st['got']  = $len;
				$st['size'] = $len;
			} else {
				$range = wp_remote_retrieve_header( $res, 'content-range' );
				if ( preg_match( '~/(\d+)$~', (string) $range, $m ) ) {
					$st['size'] = (int) $m[1];
				}
				$out = fopen( $dest, 0 === $from ? 'wb' : 'ab' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
				$in  = fopen( $tmp, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
				stream_copy_to_stream( $in, $out );
				fclose( $in ); // phpcs:ignore
				fclose( $out ); // phpcs:ignore
				@unlink( $tmp ); // phpcs:ignore
				$st['got'] += $len;
			}
			$job->set( 'fetch', $st['size'] ? 100 * $st['got'] / $st['size'] : 0, sprintf( /* translators: %s: amount downloaded so far. */ __( 'Downloading… %s', 'vinaypn-migration' ), size_format( $st['got'], 1 ) ) );
			if ( $st['size'] && $st['got'] >= $st['size'] || 0 === $len ) {
				VPNM_Storage::move( $dest, VPNM_Storage::dir() . '/' . $st['name'] );
				file_put_contents( VPNM_Storage::dir() . '/' . $st['name'] . '.json', wp_json_encode( array( 'label' => __( 'Downloaded from a link', 'vinaypn-migration' ), 'kind' => 'incoming' ) ) ); // phpcs:ignore
				return true;
			}
		}
		return false;
	}

	/* Chunked upload: avoids PHP upload limits entirely. */

	public static function ajax_upload_start() {
		self::guard();
		$name = sanitize_file_name( (string) self::post( 'name' ) );
		if ( ! preg_match( '/\.vpnm$/i', $name ) ) {
			wp_send_json_error( array( 'message' => __( 'Please choose a VinayPN Migration backup (.vpnm file).', 'vinaypn-migration' ) ) );
		}
		$size = (float) self::post( 'size' );
		$free = VPNM_Storage::free_space();
		if ( null !== $free && $free < $size * 1.05 ) {
			wp_send_json_error( array( 'message' => sprintf( /* translators: %1$s: free disk space, %2$s: space needed. */ __( 'Not enough disk space on this server: %1$s free, %2$s needed.', 'vinaypn-migration' ), size_format( $free ), size_format( $size ) ) ) );
		}
		// Same file again? Resume instead of starting over. The id only finds the upload record;
		// the work file itself gets a random, unguessable name.
		$id   = substr( md5( $name . '|' . $size . '|' . get_current_user_id() ), 0, 16 );
		$meta = get_option( 'vpnm_upload_' . $id );
		$part = $meta && ! empty( $meta['part'] ) ? self::upload_part( $meta ) : null;
		if ( ! $part || ! file_exists( $part ) ) {
			$meta = array(
				'name' => $name,
				'size' => $size,
				'part' => 'upload-' . strtolower( wp_generate_password( 32, false ) ) . '.part',
			);
			$part = self::upload_part( $meta );
			file_put_contents( $part, '' ); // phpcs:ignore
			update_option( 'vpnm_upload_' . $id, $meta, false );
		}
		$have = VPNM_Archive::filesize64( $part );
		wp_send_json_success(
			array(
				'upload' => $id,
				'offset' => $have,
			)
		);
	}

	/**
	 * Work file of an upload in progress, from its record.
	 */
	private static function upload_part( $meta ) {
		$file = isset( $meta['part'] ) ? sanitize_file_name( wp_basename( (string) $meta['part'] ) ) : '';
		return preg_match( '/^upload-[a-z0-9]{32}\.part$/', $file ) ? VPNM_Storage::dir() . '/' . $file : null;
	}

	public static function ajax_upload_chunk() {
		self::guard();
		$id   = preg_replace( '/[^a-f0-9]/', '', (string) self::post( 'upload' ) );
		$meta = get_option( 'vpnm_upload_' . $id );
		$part = $meta ? self::upload_part( $meta ) : null;
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce checked in guard().
		if ( ! $part || ! file_exists( $part ) || empty( $_FILES['chunk']['tmp_name'] ) ) {
			wp_send_json_error( array( 'message' => __( 'Upload failed. Please try again.', 'vinaypn-migration' ) ) );
		}
		$have   = VPNM_Archive::filesize64( $part );
		$offset = (int) self::post( 'offset' );
		if ( $offset !== $have ) {
			wp_send_json_success( array( 'offset' => $have ) ); // Browser continues from what we have.
		}
		$tmp = $_FILES['chunk']['tmp_name']; // phpcs:ignore WordPress.Security
		if ( ! is_uploaded_file( $tmp ) ) {
			wp_send_json_error( array( 'message' => 'Invalid upload.' ) );
		}
		$in  = fopen( $tmp, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$out = fopen( $part, 'ab' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		stream_copy_to_stream( $in, $out );
		fclose( $in ); // phpcs:ignore
		fclose( $out ); // phpcs:ignore
		wp_send_json_success( array( 'offset' => VPNM_Archive::filesize64( $part ) ) );
	}

	public static function ajax_upload_finish() {
		self::guard();
		$id   = preg_replace( '/[^a-f0-9]/', '', (string) self::post( 'upload' ) );
		$meta = get_option( 'vpnm_upload_' . $id );
		$part = $meta ? self::upload_part( $meta ) : null;
		if ( ! $part || ! file_exists( $part ) || VPNM_Archive::filesize64( $part ) < $meta['size'] ) {
			wp_send_json_error( array( 'message' => __( 'The upload is not complete yet.', 'vinaypn-migration' ) ) );
		}
		$name = VPNM_Storage::random_name( $meta['name'] );
		try {
			VPNM_Storage::move( $part, VPNM_Storage::dir() . '/' . $name );
		} catch ( Exception $e ) {
			wp_send_json_error( array( 'message' => VPNM_Exception::text( $e ) ) );
		}
		file_put_contents( VPNM_Storage::dir() . '/' . $name . '.json', wp_json_encode( array( 'label' => __( 'Uploaded', 'vinaypn-migration' ), 'kind' => 'incoming' ) ) ); // phpcs:ignore
		delete_option( 'vpnm_upload_' . $id );
		try {
			wp_send_json_success(
				array(
					'file'    => $name,
					'preview' => VPNM_Importer::preview( VPNM_Storage::dir() . '/' . $name ),
				)
			);
		} catch ( Exception $e ) {
			wp_send_json_error( array( 'message' => VPNM_Exception::text( $e ) ) );
		}
	}

	public static function ajax_preview() {
		self::guard();
		$path = VPNM_Storage::backup_path( self::post( 'file' ) );
		if ( ! $path ) {
			wp_send_json_error( array( 'message' => __( 'Backup file not found.', 'vinaypn-migration' ) ) );
		}
		try {
			$preview = VPNM_Importer::preview( $path ); // First: an incomplete FTP upload stops here and keeps its name.
			wp_send_json_success(
				array(
					'file'    => basename( VPNM_Storage::secure_name( $path ) ),
					'preview' => $preview,
				)
			);
		} catch ( Exception $e ) {
			wp_send_json_error( array( 'message' => VPNM_Exception::text( $e ) ) );
		}
	}

	public static function ajax_key() {
		self::guard();
		wp_send_json_success( VPNM_Remote::get_key( self::bool( 'regenerate' ) ) );
	}

	public static function ajax_revoke() {
		self::guard();
		VPNM_Remote::revoke();
		wp_send_json_success();
	}

	public static function ajax_check_key() {
		self::guard();
		try {
			wp_send_json_success( VPNM_Remote::check( self::post( 'key' ) ) );
		} catch ( Exception $e ) {
			wp_send_json_error( array( 'message' => VPNM_Exception::text( $e ) ) );
		}
	}

	public static function ajax_backups() {
		self::guard();
		wp_send_json_success( self::backups_payload() );
	}

	public static function backups_payload() {
		$list = VPNM_Storage::backups();
		foreach ( $list as &$b ) {
			$b['download'] = add_query_arg( 'file', rawurlencode( $b['file'] ), self::download_base() );
			$b['size_h']   = size_format( $b['size'], 1 );
			$b['date_h']   = wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $b['time'] );
		}
		return array(
			'backups'  => $list,
			'undo'     => VPNM_Database::has_undo(),
			'settings' => self::settings(),
			'next'     => wp_next_scheduled( 'vpnm_scheduled_backup' ) ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), wp_next_scheduled( 'vpnm_scheduled_backup' ) ) : '',
			'free'     => VPNM_Storage::free_space() ? size_format( VPNM_Storage::free_space(), 1 ) : '',
		);
	}

	public static function ajax_delete() {
		self::guard();
		$path = VPNM_Storage::backup_path( self::post( 'file' ) );
		if ( $path ) {
			@unlink( $path ); // phpcs:ignore
			@unlink( $path . '.json' ); // phpcs:ignore
		}
		wp_send_json_success( self::backups_payload() );
	}

	public static function ajax_undo() {
		self::guard();
		try {
			VPNM_Database::undo();
			wp_send_json_success( array( 'login' => wp_login_url() ) );
		} catch ( Exception $e ) {
			wp_send_json_error( array( 'message' => VPNM_Exception::text( $e ) ) );
		}
	}

	public static function ajax_drop_undo() {
		self::guard();
		VPNM_Database::drop_with( VPNM_Database::BACKUP );
		wp_send_json_success( self::backups_payload() );
	}

	/* Settings & schedule */

	public static function settings() {
		return wp_parse_args(
			(array) get_option( 'vpnm_settings', array() ),
			array(
				'schedule' => 'off',
				'keep'     => 3,
				'no_media' => false,
			)
		);
	}

	public static function ajax_settings() {
		self::guard();
		$s = array(
			'schedule' => in_array( self::post( 'schedule' ), array( 'off', 'daily', 'weekly' ), true ) ? self::post( 'schedule' ) : 'off',
			'keep'     => max( 1, min( 30, (int) self::post( 'keep', 3 ) ) ),
			'no_media' => self::bool( 'no_media' ),
		);
		update_option( 'vpnm_settings', $s, false );
		wp_clear_scheduled_hook( 'vpnm_scheduled_backup' );
		if ( 'off' !== $s['schedule'] ) {
			$first = strtotime( 'tomorrow 03:00', current_time( 'timestamp' ) ) - (int) ( get_option( 'gmt_offset' ) * HOUR_IN_SECONDS ); // phpcs:ignore WordPress.DateTime
			wp_schedule_event( $first, 'daily' === $s['schedule'] ? 'daily' : 'vpnm_weekly', 'vpnm_scheduled_backup' );
		}
		wp_send_json_success( self::backups_payload() );
	}

	public static function scheduled_backup() {
		$s   = self::settings();
		$job = VPNM_Job::create(
			'export',
			array(
				'task' => VPNM_Exporter::init(
					array(
						'kind'     => 'scheduled',
						'label'    => __( 'Scheduled backup', 'vinaypn-migration' ),
						'no_media' => ! empty( $s['no_media'] ),
					)
				),
				'scheduled' => true,
			)
		);
		self::kick( $job );
	}

	/**
	 * Continue a job in the background: non-blocking loopback request, cron as fallback.
	 */
	public static function kick( VPNM_Job $job ) {
		wp_schedule_single_event( time() + 60, 'vpnm_bg_cron', array( $job->id ) );
		wp_remote_post(
			admin_url( 'admin-ajax.php' ),
			array(
				'timeout'   => 0.01,
				'blocking'  => false,
				'sslverify' => false,
				'body'      => array(
					'action' => 'vpnm_bg',
					'job'    => $job->id,
					'token'  => $job->state['token'],
				),
			)
		);
	}

	/**
	 * Background continuation of a scheduled backup, requested by this site itself (see kick()).
	 * It cannot carry a user nonce, so it must present the job's own random 32-character token,
	 * and only jobs created by the scheduler are accepted.
	 */
	public static function background() {
		$job = VPNM_Job::load( isset( $_POST['job'] ) ? sanitize_text_field( wp_unslash( $_POST['job'] ) ) : '' ); // phpcs:ignore WordPress.Security.NonceVerification
		$tok = isset( $_POST['token'] ) ? sanitize_text_field( wp_unslash( $_POST['token'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		if ( ! $job || empty( $job->state['scheduled'] ) || ! hash_equals( $job->state['token'], $tok ) ) {
			wp_die( '', '', array( 'response' => 403 ) );
		}
		self::background_cron( $job->id );
		wp_die();
	}

	public static function background_cron( $id ) {
		$job = VPNM_Job::load( $id );
		if ( ! $job || empty( $job->state['scheduled'] ) ) {
			return;
		}
		$state = self::run_job( $job );
		if ( 'running' === $state['status'] ) {
			self::kick( VPNM_Job::load( $id ) );
		} else {
			wp_clear_scheduled_hook( 'vpnm_bg_cron', array( $id ) );
			if ( 'done' === $state['status'] ) {
				self::retention();
			}
		}
	}

	/**
	 * Keep only the newest N scheduled backups.
	 */
	private static function retention() {
		$keep = (int) self::settings()['keep'];
		$n    = 0;
		foreach ( VPNM_Storage::backups() as $b ) {
			if ( isset( $b['kind'] ) && 'scheduled' === $b['kind'] && ++$n > $keep ) {
				$p = VPNM_Storage::dir() . '/' . $b['file'];
				@unlink( $p ); // phpcs:ignore
				@unlink( $p . '.json' ); // phpcs:ignore
			}
		}
	}

	/* Download with resume support (Range), for multi-GB files. */

	public static function download() {
		if ( ! current_user_can( self::CAP ) || ! check_admin_referer( 'vpnm_download' ) ) {
			wp_die( esc_html__( 'You are not allowed to download backups.', 'vinaypn-migration' ), '', array( 'response' => 403 ) );
		}
		$path = VPNM_Storage::backup_path( isset( $_GET['file'] ) ? sanitize_file_name( wp_unslash( $_GET['file'] ) ) : '' );
		if ( ! $path ) {
			wp_die( esc_html__( 'Backup not found.', 'vinaypn-migration' ), '', array( 'response' => 404 ) );
		}
		$size  = VPNM_Archive::filesize64( $path );
		$start = 0;
		$end   = $size - 1;
		if ( isset( $_SERVER['HTTP_RANGE'] ) && preg_match( '/bytes=(\d*)-(\d*)/', sanitize_text_field( wp_unslash( $_SERVER['HTTP_RANGE'] ) ), $m ) ) {
			$start = '' === $m[1] ? max( 0, $size - (int) $m[2] ) : (int) $m[1];
			$end   = ( '' === $m[2] || '' === $m[1] ) ? $end : min( $end, (int) $m[2] );
			status_header( 206 );
			header( "Content-Range: bytes $start-$end/$size" );
		}
		while ( ob_get_level() ) {
			ob_end_clean();
		}
		@set_time_limit( 0 ); // phpcs:ignore
		nocache_headers();
		header( 'Content-Type: application/octet-stream' );
		header( 'Content-Disposition: attachment; filename="' . basename( $path ) . '"' );
		header( 'Accept-Ranges: bytes' );
		header( 'Content-Length: ' . ( $end - $start + 1 ) );
		header( 'X-Content-Type-Options: nosniff' );
		$fh = fopen( $path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		fseek( $fh, $start );
		$left = $end - $start + 1;
		while ( $left > 0 && ! feof( $fh ) && ! connection_aborted() ) {
			$buf   = fread( $fh, (int) min( 1048576, $left ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			$left -= strlen( $buf );
			echo $buf; // phpcs:ignore WordPress.Security.EscapeOutput
			flush();
		}
		fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		exit;
	}

	/* ------------------------------------------------------------ *
	 * Page
	 * ------------------------------------------------------------ */

	public static function page() {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		include VPNM_DIR . 'includes/view-page.php';
	}
}
