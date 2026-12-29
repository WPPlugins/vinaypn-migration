<?php
/**
 * Import: check backup -> (optional safety backup) -> database into temp tables ->
 * files -> atomic switch -> clean up.
 *
 * The live database only changes in the final switch; files are placed just before it.
 *
 * @package VinayPN_Migration
 */

defined( 'ABSPATH' ) || exit;

class VPNM_Importer {

	/**
	 * Read a backup and describe what importing it would do.
	 */
	public static function preview( $archive ) {
		$m    = VPNM_Archive::read_manifest( $archive );
		$warn = array();
		if ( ! empty( $m['site']['multisite'] ) || is_multisite() ) {
			$warn[] = __( 'Multisite networks are not supported yet. Only single sites can be moved.', 'vinaypn-migration' );
		}
		if ( ! empty( $m['versions']['php'] ) && version_compare( PHP_VERSION, '7.4', '<' ) ) {
			$warn[] = __( 'This server runs a very old PHP version. Ask your host to upgrade to PHP 8.', 'vinaypn-migration' );
		}
		$need = (float) $m['archive_bytes'] * 1.1;
		$free = VPNM_Storage::free_space();
		if ( null !== $free && $free < $need ) {
			$warn[] = sprintf( /* translators: %1$s: free disk space, %2$s: space needed. */ __( 'This server may not have enough free disk space (%1$s free, about %2$s needed).', 'vinaypn-migration' ), size_format( $free ), size_format( $need ) );
		}
		$too_big = PHP_INT_SIZE < 8 && $m['archive_bytes'] > 2000000000;
		if ( $too_big ) {
			$warn[] = __( 'This server runs 32-bit PHP, which cannot read files larger than 2 GB. Ask your host to switch to 64-bit PHP.', 'vinaypn-migration' );
		}
		return array(
			'from'      => $m['site']['home'],
			'to'        => home_url(),
			'name'      => isset( $m['site']['name'] ) ? $m['site']['name'] : '',
			'created'   => $m['created'],
			'size'      => $m['archive_bytes'],
			'files'     => $m['files']['count'],
			'tables'    => $m['database']['tables'],
			'wordpress' => $m['versions']['wordpress'],
			'php'       => $m['versions']['php'],
			'theme'     => $m['theme'],
			'pairs'     => self::url_pairs( $m ),
			'warnings'  => $warn,
			'blocked'   => $too_big || ! empty( $m['site']['multisite'] ) || is_multisite(),
		);
	}

	/**
	 * Human view of the address changes (for the confirmation screen).
	 */
	private static function url_pairs( array $m ) {
		$out = array();
		if ( untrailingslashit( $m['site']['home'] ) !== untrailingslashit( home_url() ) ) {
			$out[] = array( $m['site']['home'], home_url() );
		}
		return $out;
	}

	/**
	 * Initial state.
	 *
	 * @param string $archive Full path to the .vpnm file.
	 * @param array  $opts    extra_pairs (array of [from,to]), safety (bool), delete_after (bool).
	 */
	public static function init( $archive, array $opts ) {
		$m = VPNM_Archive::read_manifest( $archive );
		if ( ! empty( $m['site']['multisite'] ) || is_multisite() ) {
			throw new VPNM_Exception( esc_html( __( 'Multisite networks are not supported yet.', 'vinaypn-migration' ) ) );
		}
		$db = VPNM_Archive::find_entry( $archive, '.vpnm/database.vpnmdb' );
		if ( ! $db ) {
			throw new VPNM_Exception( esc_html( __( 'This backup has no database.', 'vinaypn-migration' ) ) );
		}
		$up   = wp_upload_dir( null, false );
		$to   = array(
			'home'        => home_url(),
			'siteurl'     => site_url(),
			'path'        => wp_normalize_path( untrailingslashit( ABSPATH ) ),
			'uploads_url' => $up['baseurl'],
		);
		$from = array(
			'home'        => $m['site']['home'],
			'siteurl'     => $m['site']['siteurl'],
			'path'        => $m['site']['path'],
			'uploads_url' => $m['site']['uploads_url'],
		);
		$pairs = VPNM_Replace::build_pairs( $from, $to );
		// Content folder moved (e.g. custom WP_CONTENT_DIR)?
		if ( ! empty( $m['site']['content_dir'] ) && $m['site']['content_dir'] !== wp_normalize_path( untrailingslashit( WP_CONTENT_DIR ) ) ) {
			$pairs[] = array( $m['site']['content_dir'], wp_normalize_path( untrailingslashit( WP_CONTENT_DIR ) ) );
		}
		// Media library kept at a custom place on either site?
		$up_dir = wp_normalize_path( untrailingslashit( $up['basedir'] ) );
		if ( ! empty( $m['site']['uploads_dir'] ) && $m['site']['uploads_dir'] !== $up_dir ) {
			$pairs[] = array( $m['site']['uploads_dir'], $up_dir );
		}
		foreach ( (array) ( isset( $opts['extra_pairs'] ) ? $opts['extra_pairs'] : array() ) as $p ) {
			if ( ! empty( $p[0] ) ) {
				$pairs[] = array( (string) $p[0], (string) $p[1] );
			}
		}
		global $wpdb;
		return array(
			'archive'  => $archive,
			'manifest' => $m,
			'pairs'    => $pairs,
			'opts'     => $opts,
			'step'     => ! empty( $opts['safety'] ) ? 'safety' : 'db',
			'safety'   => null,
			'db'       => array(
				'pos'    => $db['content'],
				'end'    => $db['content'] + $db['size'],
				'start'  => $db['content'],
				'tables' => array(),
				'rows'   => 0,
			),
			'files'    => array(
				'offset' => $db['content'] + $db['size'],
				'cur'    => null,
			),
			'prefix_from' => $m['site']['prefix'],
			'prefix_to'   => $wpdb->prefix,
			'keep'        => self::keep_values(),
		);
	}

	/**
	 * Values of this site that must survive the import.
	 */
	private static function keep_values() {
		return array(
			'siteurl' => site_url(),
			'home'    => home_url(),
			'secret'  => get_option( 'vpnm_receive_secret' ),
			'expires' => get_option( 'vpnm_receive_expires' ),
		);
	}

	public static function step( array &$st, $workdir, $time_left, $job = null ) {
		while ( call_user_func( $time_left ) > 0 ) {
			switch ( $st['step'] ) {
				case 'safety':
					if ( null === $st['safety'] ) {
						$st['safety'] = VPNM_Exporter::init(
							array(
								'kind'  => 'safety',
								'label' => __( 'Automatic backup before import', 'vinaypn-migration' ),
							)
						);
					}
					$done = VPNM_Exporter::step( $st['safety'], $workdir, $time_left );
					if ( $job ) {
						$job->set( 'safety', 0.15 * VPNM_Exporter::progress( $st['safety'] ), __( 'Saving a backup of this site first (just in case)…', 'vinaypn-migration' ) );
					}
					if ( $done ) {
						$st['safety_file'] = $st['safety']['file'];
						$st['safety']      = array( 'file' => $st['safety']['file'] );
						$st['step']        = 'db';
						if ( $job ) {
							$job->log( 'Safety backup saved: ' . $st['safety_file'] );
						}
					}
					break;

				case 'db':
					$replace = new VPNM_Replace( $st['pairs'] );
					$done    = VPNM_Database::import_step( $st['db'], $st['archive'], $replace, $time_left );
					$span    = max( 1, $st['db']['end'] - $st['db']['start'] );
					if ( $job ) {
						$job->set(
							'import',
							self::base( $st ) + self::db_share( $st ) * ( ( $st['db']['pos'] - $st['db']['start'] ) / $span ),
							sprintf( /* translators: %s: number of database rows loaded. */ __( 'Loading the database… %s rows', 'vinaypn-migration' ), number_format_i18n( $st['db']['rows'] ) )
						);
					}
					if ( $done ) {
						$st['step'] = 'files';
						if ( $job ) {
							$job->log( sprintf( 'Database loaded into temporary tables: %d tables, %s rows.', count( $st['db']['tables'] ), number_format( $st['db']['rows'] ) ) );
						}
					}
					break;

				case 'files':
					$done  = VPNM_Archive::extract( $st['files'], $st['archive'], array( 'VPNM_Files', 'destination' ), $time_left );
					$total = max( 1, $st['manifest']['files']['count'] );
					if ( $job ) {
						$job->set(
							'import',
							self::base( $st ) + self::db_share( $st ) + ( 95 - self::base( $st ) - self::db_share( $st ) ) * min( 1, ( isset( $st['files']['count'] ) ? $st['files']['count'] : 0 ) / $total ),
							sprintf( /* translators: %1$s: files placed so far, %2$s: total files. */ __( 'Placing files… %1$s of %2$s', 'vinaypn-migration' ), number_format_i18n( isset( $st['files']['count'] ) ? $st['files']['count'] : 0 ), number_format_i18n( $total ) )
						);
					}
					if ( $done ) {
						$st['step'] = 'switch';
					}
					break;

				case 'switch':
					if ( $job && $job->cancel_requested() ) {
						return false; // Last chance to stop: nothing in the database has been replaced yet.
					}
					if ( $job ) {
						$job->set( 'import', 97, __( 'Switching to the new site…', 'vinaypn-migration' ) );
					}
					VPNM_Database::fix_prefix_keys( $st['prefix_from'], $st['prefix_to'] );
					VPNM_Database::switch_tables( $st['db']['tables'] );
					self::after_switch( $st );
					$st['step'] = 'done';
					if ( $job ) {
						$job->log( 'Switched to the imported database.' );
						if ( ! empty( $st['files']['skipped'] ) ) {
							$job->log( sprintf( '%d files could not be written (permissions).', count( $st['files']['skipped'] ) ) );
						}
						if ( ! empty( $st['files']['crc_errors'] ) ) {
							$job->log( sprintf( '%d files failed the checksum test.', count( $st['files']['crc_errors'] ) ) );
						}
					}
					return true;

				case 'done':
					return true;
			}
		}
		return 'done' === $st['step'];
	}

	private static function base( array $st ) {
		return empty( $st['opts']['safety'] ) ? 0 : 15;
	}

	private static function db_share( array $st ) {
		$db    = max( 1, $st['db']['end'] - $st['db']['start'] );
		$files = max( 1, $st['manifest']['files']['bytes'] );
		return ( 95 - self::base( $st ) ) * $db / ( $db + $files );
	}

	/**
	 * Settings that must point at THIS site after the switch.
	 */
	private static function after_switch( array $st ) {
		global $wpdb;
		$o = $wpdb->options;
		$wpdb->update( $o, array( 'option_value' => $st['keep']['siteurl'] ), array( 'option_name' => 'siteurl' ) ); // phpcs:ignore WordPress.DB
		$wpdb->update( $o, array( 'option_value' => $st['keep']['home'] ), array( 'option_name' => 'home' ) ); // phpcs:ignore WordPress.DB

		// Keep this plugin active so the user can finish (and undo).
		$raw    = $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $o, 'active_plugins' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$active = ( $raw && is_serialized( $raw ) ) ? @unserialize( $raw, array( 'allowed_classes' => false ) ) : array(); // phpcs:ignore
		$active = is_array( $active ) ? $active : array();
		$me     = plugin_basename( VPNM_FILE );
		if ( ! in_array( $me, $active, true ) ) {
			$active[] = $me;
			sort( $active );
			self::set_option( 'active_plugins', $active );
		}
		// Keep this site's "receive" key if it had one.
		if ( $st['keep']['secret'] ) {
			self::set_option( 'vpnm_receive_secret', $st['keep']['secret'] );
			self::set_option( 'vpnm_receive_expires', $st['keep']['expires'] );
		}
		self::set_option(
			'vpnm_after_import',
			array(
				'time' => time(),
				'from' => $st['manifest']['site']['home'],
			)
		);
		wp_cache_flush();
	}

	private static function set_option( $name, $value ) {
		global $wpdb;
		$v = maybe_serialize( $value );
		$e = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE option_name = %s', $wpdb->options, $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( $e ) {
			$wpdb->update( $wpdb->options, array( 'option_value' => $v ), array( 'option_name' => $name ) ); // phpcs:ignore WordPress.DB
		} else {
			$wpdb->insert( // phpcs:ignore WordPress.DB
				$wpdb->options,
				array(
					'option_name'  => $name,
					'option_value' => $v,
					'autoload'     => 'yes',
				)
			);
		}
	}

	/**
	 * Runs once on the first page load after an import: rebuild permalinks/.htaccess for the
	 * new address, clear caches and page-builder CSS that has old addresses baked in.
	 */
	public static function after_import_cleanup() {
		$info = get_option( 'vpnm_after_import' );
		if ( ! $info ) {
			return;
		}
		delete_option( 'vpnm_after_import' );
		global $wpdb;
		// Transients may hold the old address.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name LIKE %s OR option_name LIKE %s', $wpdb->options, $wpdb->esc_like( '_transient_' ) . '%', $wpdb->esc_like( '_site_transient_' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		// Elementor and similar builders cache CSS files with full URLs.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE meta_key IN (%s, %s)', $wpdb->postmeta, '_elementor_css', '_elementor_element_cache' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$up  = wp_upload_dir( null, false );
		$css = $up['basedir'] . '/elementor/css';
		if ( is_dir( $css ) ) {
			foreach ( (array) glob( $css . '/*.css' ) as $f ) {
				@unlink( $f ); // phpcs:ignore
			}
		}
		// Permalinks. The .htaccess file (its RewriteBase changes when moving to or from a
		// subfolder) is rewritten in the dashboard, where WordPress has the tools for it loaded.
		flush_rewrite_rules( false );
		update_option( 'vpnm_flush_htaccess', 1, false );
		wp_cache_flush();
		if ( function_exists( 'opcache_reset' ) ) {
			@opcache_reset(); // phpcs:ignore
		}
		update_option( 'vpnm_last_import', $info, false );
	}

	/**
	 * First dashboard visit after an import: rewrite .htaccess for the new address.
	 * Hooked to admin_init, where WordPress has already loaded what it needs to write it.
	 */
	public static function after_import_htaccess() {
		if ( ! get_option( 'vpnm_flush_htaccess' ) || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		delete_option( 'vpnm_flush_htaccess' );
		flush_rewrite_rules( true );
	}
}
