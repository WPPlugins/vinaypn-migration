<?php
/**
 * Direct site-to-site moves with a migration key.
 *
 * The receiving site shows a key (its address + a secret). The sending site packs itself and
 * streams the backup straight to the receiving site in signed chunks, then drives the import
 * there step by step. No third-party server ever sees the data.
 *
 * Every request is signed with HMAC-SHA256 using the secret, includes a timestamp, and the
 * key expires after 24 hours (or when regenerated).
 *
 * @package VinayPN_Migration
 */

defined( 'ABSPATH' ) || exit;

class VPNM_Remote {

	const TTL = DAY_IN_SECONDS;

	/* ---------------- Receiving side ---------------- */

	public static function get_key( $regenerate = false ) {
		$secret  = get_option( 'vpnm_receive_secret' );
		$expires = (int) get_option( 'vpnm_receive_expires' );
		if ( $regenerate || ! $secret || $expires < time() ) {
			$secret  = wp_generate_password( 48, false );
			$expires = time() + self::TTL;
			update_option( 'vpnm_receive_secret', $secret, false );
			update_option( 'vpnm_receive_expires', $expires, false );
		}
		$payload = wp_json_encode(
			array(
				'u' => admin_url( 'admin-ajax.php' ),
				's' => $secret,
			),
			JSON_UNESCAPED_SLASHES
		);
		return array(
			'key'     => 'vpnm1.' . rtrim( strtr( base64_encode( $payload ), '+/', '-_' ), '=' ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
			'expires' => $expires,
		);
	}

	public static function revoke() {
		delete_option( 'vpnm_receive_secret' );
		delete_option( 'vpnm_receive_expires' );
	}

	public static function parse_key( $key ) {
		$key = trim( (string) $key );
		if ( 0 !== strpos( $key, 'vpnm1.' ) ) {
			return null;
		}
		$json = base64_decode( strtr( substr( $key, 6 ), '-_', '+/' ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
		$d    = json_decode( (string) $json, true );
		if ( empty( $d['u'] ) || empty( $d['s'] ) || ! self::valid_endpoint( $d['u'] ) ) {
			return null;
		}
		return array(
			'url'    => $d['u'],
			'secret' => $d['s'],
		);
	}

	/**
	 * The key must point at a WordPress admin-ajax.php over http(s). Local and private
	 * addresses are allowed on purpose (moves between local dev sites); only admins can paste a key.
	 */
	private static function valid_endpoint( $url ) {
		$p = wp_parse_url( $url );
		return $p && ! empty( $p['host'] ) && isset( $p['scheme'] ) && in_array( strtolower( $p['scheme'] ), array( 'http', 'https' ), true )
			&& isset( $p['path'] ) && '/admin-ajax.php' === substr( $p['path'], -15 ) && empty( $p['user'] );
	}

	private static function sign( $secret, $cmd, $t, $extra, $body ) {
		return hash_hmac( 'sha256', $cmd . '|' . $t . '|' . $extra . '|' . hash( 'sha256', $body ), $secret );
	}

	/**
	 * Entry point on the receiving site: admin-ajax.php?action=vpnm_remote
	 */
	public static function handle() {
		// This endpoint is called by the sending site, not by a logged-in browser, so it cannot
		// use a WordPress nonce. Instead every request must be signed (HMAC-SHA256) with the
		// one-time secret an administrator created on this site, carry a fresh timestamp, and
		// arrive before the key expires. Nothing is read or written before that check passes.
		$cmd   = isset( $_GET['cmd'] ) ? sanitize_key( wp_unslash( $_GET['cmd'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$t     = isset( $_GET['t'] ) ? (int) $_GET['t'] : 0; // phpcs:ignore WordPress.Security.NonceVerification
		$extra = isset( $_GET['x'] ) ? sanitize_text_field( wp_unslash( $_GET['x'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$sig   = isset( $_GET['sig'] ) ? sanitize_text_field( wp_unslash( $_GET['sig'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$body  = file_get_contents( 'php://input' ); // phpcs:ignore WordPress.WP.AlternativeFunctions

		$secret  = get_option( 'vpnm_receive_secret' );
		$expires = (int) get_option( 'vpnm_receive_expires' );
		if ( ! $secret || $expires < time() ) {
			self::out( array( 'error' => 'This site is not waiting for a migration, or its key has expired. Create a new key on the receiving site.' ), 403 );
		}
		if ( abs( time() - $t ) > HOUR_IN_SECONDS || ! hash_equals( self::sign( $secret, $cmd, $t, $extra, (string) $body ), $sig ) ) {
			self::out( array( 'error' => 'The migration key does not match. Copy the key again from the receiving site.' ), 403 );
		}

		try {
			switch ( $cmd ) {
				case 'hello':
					self::out( self::hello() );
					break;
				case 'begin':
					$d    = json_decode( (string) $body, true );
					$name = VPNM_Storage::random_name( 'incoming' );
					file_put_contents( VPNM_Storage::dir() . '/' . $name . '.part', '' ); // phpcs:ignore
					update_option(
						'vpnm_incoming',
						array(
							'name' => $name,
							'size' => (int) $d['size'],
						),
						false
					);
					self::out( array( 'name' => $name ) );
					break;
				case 'chunk':
					$in = get_option( 'vpnm_incoming' );
					if ( ! $in ) {
						throw new VPNM_Exception( esc_html( 'No transfer in progress.' ) );
					}
					$part = VPNM_Storage::dir() . '/' . $in['name'] . '.part';
					$have = VPNM_Archive::filesize64( $part );
					$at   = (int) $extra;
					if ( $at !== $have ) {
						self::out( array( 'size' => $have ) ); // Sender re-sends from here.
					}
					file_put_contents( $part, $body, FILE_APPEND ); // phpcs:ignore
					self::out( array( 'size' => $have + strlen( $body ) ) );
					break;
				case 'import':
					$in   = get_option( 'vpnm_incoming' );
					$part = VPNM_Storage::dir() . '/' . $in['name'] . '.part';
					if ( VPNM_Archive::filesize64( $part ) !== (int) $in['size'] ) {
						throw new VPNM_Exception( esc_html( 'The transfer is incomplete.' ) );
					}
					$final = VPNM_Storage::dir() . '/' . $in['name'];
					VPNM_Storage::move( $part, $final );
					file_put_contents( $final . '.json', wp_json_encode( array( 'label' => 'Received from another site', 'kind' => 'incoming' ) ) ); // phpcs:ignore
					delete_option( 'vpnm_incoming' );
					$opts = json_decode( (string) $body, true );
					$job  = VPNM_Job::create(
						'import',
						array(
							'task' => VPNM_Importer::init(
								$final,
								array(
									'safety'       => ! empty( $opts['safety'] ),
									'delete_after' => true,
								)
							),
						)
					);
					self::out( array( 'job' => $job->id ) );
					break;
				case 'step':
					$job = VPNM_Job::load( $extra );
					if ( ! $job || 'import' !== $job->state['type'] ) {
						throw new VPNM_Exception( esc_html( 'Unknown job.' ) );
					}
					self::out( VPNM_Plugin::run_job( $job, 15 ) );
					break;
				case 'cancel':
					$job = VPNM_Job::load( $extra );
					if ( ! $job || 'import' !== $job->state['type'] ) {
						throw new VPNM_Exception( esc_html( 'Unknown job.' ) );
					}
					self::out( VPNM_Plugin::cancel_job( $job, 20 ) );
					break;
				default:
					self::out( array( 'error' => 'Unknown command.' ), 400 );
			}
		} catch ( Exception $e ) {
			self::out( array( 'error' => VPNM_Exception::text( $e ) ), 500 );
		}
	}

	private static function hello() {
		$post = wp_convert_hr_to_bytes( ini_get( 'post_max_size' ) );
		$max  = $post > 0 ? min( 8 * MB_IN_BYTES, $post - 128 * KB_IN_BYTES ) : 8 * MB_IN_BYTES;
		global $wp_version;
		return array(
			'ok'        => true,
			'site'      => home_url(),
			'name'      => get_bloginfo( 'name' ),
			'wordpress' => $wp_version,
			'php'       => PHP_VERSION,
			'plugin'    => VPNM_VERSION,
			'max_chunk' => max( 256 * KB_IN_BYTES, $max ),
			'free'      => VPNM_Storage::free_space(),
			'multisite' => is_multisite(),
		);
	}

	private static function out( $data, $code = 200 ) {
		status_header( $code );
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Cache-Control: no-store' );
		echo wp_json_encode( $data ); // phpcs:ignore WordPress.Security.EscapeOutput
		exit;
	}

	/* ---------------- Sending side ---------------- */

	public static function call( array $key, $cmd, $extra = '', $body = '', $timeout = 60 ) {
		$t   = time();
		$url = add_query_arg(
			array(
				'action' => 'vpnm_remote',
				'cmd'    => $cmd,
				't'      => $t,
				'x'      => $extra,
				'sig'    => self::sign( $key['secret'], $cmd, $t, (string) $extra, (string) $body ),
			),
			$key['url']
		);
		$res = wp_remote_post(
			$url,
			array(
				'timeout'   => $timeout,
				'body'      => $body,
				'headers'   => array( 'Content-Type' => 'application/octet-stream' ),
				'sslverify' => apply_filters( 'vpnm_remote_sslverify', true ),
			)
		);
		if ( is_wp_error( $res ) ) {
			throw new VPNM_Exception( esc_html( sprintf( /* translators: %s: error message from the server. */ __( 'Could not reach the other site: %s', 'vinaypn-migration' ), $res->get_error_message() ) ) );
		}
		$data = json_decode( wp_remote_retrieve_body( $res ), true );
		if ( ! is_array( $data ) ) {
			$code = wp_remote_retrieve_response_code( $res );
			throw new VPNM_Exception( esc_html( sprintf( /* translators: %d: HTTP status code. */ __( 'The other site gave an unexpected answer (HTTP %d). Is VinayPN Migration active there, and can this server reach it? If the new site is on your own computer or behind a login wall, use Download a file instead.', 'vinaypn-migration' ), $code ) ) );
		}
		if ( ! empty( $data['error'] ) ) {
			throw new VPNM_Exception( esc_html( $data['error'] ) );
		}
		return $data;
	}

	/**
	 * Check a key before starting (shown to the user as "You are moving to …").
	 */
	public static function check( $key_text ) {
		$key = self::parse_key( $key_text );
		if ( ! $key ) {
			throw new VPNM_Exception( esc_html( __( 'That does not look like a VinayPN Migration key. Copy it again from the site you are moving to.', 'vinaypn-migration' ) ) );
		}
		$hello = self::call( $key, 'hello', '', '', 20 );
		if ( untrailingslashit( $hello['site'] ) === untrailingslashit( home_url() ) ) {
			throw new VPNM_Exception( esc_html( __( 'That key belongs to this same site. Create the key on the site you are moving to.', 'vinaypn-migration' ) ) );
		}
		if ( ! empty( $hello['multisite'] ) ) {
			throw new VPNM_Exception( esc_html( __( 'The receiving site is a multisite network, which is not supported yet.', 'vinaypn-migration' ) ) );
		}
		return $hello;
	}

	/**
	 * Push job: export -> upload -> remote import.
	 */
	public static function step( array &$st, $workdir, $time_left, VPNM_Job $job ) {
		$key = array(
			'url'    => $st['url'],
			'secret' => $st['secret'],
		);
		while ( call_user_func( $time_left ) > 0 ) {
			switch ( $st['step'] ) {
				case 'export':
					$done = VPNM_Exporter::step( $st['export'], $workdir, $time_left, null );
					$job->set( 'export', 0.4 * VPNM_Exporter::progress( $st['export'] ), self::export_message( $st['export'] ) );
					if ( $done ) {
						$st['file']  = VPNM_Storage::dir() . '/' . $st['export']['file'];
						$st['size']  = VPNM_Archive::filesize64( $st['file'] );
						$begin       = self::call( $key, 'begin', '', wp_json_encode( array( 'size' => $st['size'] ) ) );
						$st['sent']  = 0;
						$st['step']  = 'send';
						$st['rname'] = $begin['name'];
						$job->log( sprintf( 'Backup ready (%s). Sending to %s.', size_format( $st['size'] ), $st['site'] ) );
					}
					break;

				case 'send':
					$fh = fopen( $st['file'], 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
					while ( $st['sent'] < $st['size'] && call_user_func( $time_left ) > 0 ) {
						fseek( $fh, $st['sent'] );
						$chunk      = fread( $fh, (int) min( $st['chunk'], $st['size'] - $st['sent'] ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions
						$r          = self::call( $key, 'chunk', (string) $st['sent'], $chunk, 120 );
						$st['sent'] = (int) $r['size'];
						$job->set(
							'send',
							40 + 30 * $st['sent'] / max( 1, $st['size'] ),
							sprintf( /* translators: %1$s: amount sent, %2$s: total size. */ __( 'Sending to the new site… %1$s of %2$s', 'vinaypn-migration' ), size_format( $st['sent'], 1 ), size_format( $st['size'], 1 ) )
						);
					}
					fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions
					if ( $st['sent'] >= $st['size'] ) {
						$r            = self::call( $key, 'import', '', wp_json_encode( array( 'safety' => ! empty( $st['safety'] ) ) ), 120 );
						$st['rjob']   = $r['job'];
						$st['step']   = 'remote';
						if ( empty( $st['keep_copy'] ) ) {
							@unlink( $st['file'] ); // phpcs:ignore
							@unlink( $st['file'] . '.json' ); // phpcs:ignore
						}
						$job->log( 'Upload complete. The new site is importing.' );
					}
					break;

				case 'remote':
					$r = self::call( $key, 'step', $st['rjob'], '', 90 );
					$job->set( 'remote', 70 + 0.3 * (float) $r['progress'], $r['message'] ? $r['message'] : __( 'The new site is importing…', 'vinaypn-migration' ) );
					if ( 'error' === $r['status'] ) {
						throw new VPNM_Exception( esc_html( sprintf( /* translators: %s: error message from the new site. */ __( 'The new site reported a problem: %s', 'vinaypn-migration' ), $r['error'] ) ) );
					}
					if ( 'done' === $r['status'] ) {
						$st['step'] = 'done';
						return true;
					}
					return false; // One remote step per request keeps each request short.

				case 'done':
					return true;
			}
		}
		return false;
	}

	/**
	 * Tell the new site to stop importing. Best effort: an older version there, or a lost
	 * connection, is not an error, because the new site never continues on its own.
	 */
	public static function cancel_remote( array $task ) {
		if ( empty( $task['rjob'] ) ) {
			return;
		}
		try {
			self::call(
				array(
					'url'    => $task['url'],
					'secret' => $task['secret'],
				),
				'cancel',
				$task['rjob'],
				'',
				30
			);
		} catch ( Exception $e ) {
			return;
		}
	}

	private static function export_message( $ex ) {
		switch ( $ex['step'] ) {
			case 'scan':
				return __( 'Looking through your files…', 'vinaypn-migration' );
			case 'db':
				return __( 'Copying the database…', 'vinaypn-migration' );
			default:
				return __( 'Packing your files…', 'vinaypn-migration' );
		}
	}
}
