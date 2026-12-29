<?php
/**
 * Export: scan files -> dump database -> pack archive -> write manifest.
 *
 * @package VinayPN_Migration
 */

defined( 'ABSPATH' ) || exit;

class VPNM_Exporter {

	/**
	 * Initial state for an export.
	 *
	 * @param array $opts no_media, no_plugins, no_themes, no_revisions, no_spam, no_transients,
	 *                    exclude (text), skip_tables (array), label, kind (manual|scheduled|safety|push).
	 */
	public static function init( array $opts ) {
		$opts = wp_parse_args(
			$opts,
			array(
				'no_media'      => false,
				'no_plugins'    => false,
				'no_themes'     => false,
				'no_revisions'  => false,
				'no_spam'       => true,
				'no_transients' => true,
				'exclude_paths' => '',
				'skip_tables'   => array(),
				'label'         => '',
				'kind'          => 'manual',
			)
		);
		return array(
			'opts'  => $opts,
			'step'  => 'scan',
			'scan'  => VPNM_Files::scan_init( $opts ),
			'db'    => null,
			'pack'  => null,
			'name'  => VPNM_Storage::new_backup_name(),
			'dbest' => self::db_estimate(),
		);
	}

	private static function db_estimate() {
		$total = 0;
		foreach ( VPNM_Database::table_sizes() as $t ) {
			$total += $t['bytes'];
		}
		return max( 1, $total );
	}

	/**
	 * Run until done or out of time.
	 *
	 * @param array  $st      Export state (by reference).
	 * @param string $workdir Job folder.
	 * @param callable $time_left Seconds left.
	 * @param VPNM_Job|null $job For progress messages.
	 * @return bool True when the archive is complete.
	 */
	public static function step( array &$st, $workdir, $time_left, $job = null ) {
		$list = $workdir . '/files.txt';
		$dump = $workdir . '/database.vpnmdb';
		$arch = $workdir . '/' . $st['name'] . '.part';

		while ( call_user_func( $time_left ) > 0 ) {
			switch ( $st['step'] ) {
				case 'scan':
					if ( VPNM_Files::scan_step( $st['scan'], $list, $time_left ) ) {
						if ( PHP_INT_SIZE < 8 && $st['scan']['bytes'] > 2000000000 ) {
							throw new VPNM_Exception( esc_html( __( 'This server runs 32-bit PHP, which cannot create files larger than 2 GB. Ask your host to switch to 64-bit PHP (almost all hosts use it), or leave out the media library and move it separately.', 'vinaypn-migration' ) ) );
						}
						$st['step'] = 'db';
						$st['db']   = VPNM_Database::export_init( $st['opts'] );
						if ( $job ) {
							$job->log( sprintf( 'Found %d files (%s).', $st['scan']['count'], size_format( $st['scan']['bytes'] ) ) );
						}
					}
					self::report( $job, $st, sprintf( /* translators: %s: number of files found so far. */ __( 'Looking through your files… %s found', 'vinaypn-migration' ), number_format_i18n( $st['scan']['count'] ) ) );
					break;

				case 'db':
					$done = VPNM_Database::export_step( $st['db'], $dump, $time_left );
					self::report(
						$job,
						$st,
						sprintf(
							/* translators: 1: table number, 2: total tables */
							__( 'Copying the database… table %1$s of %2$s', 'vinaypn-migration' ),
							number_format_i18n( min( $st['db']['ti'] + 1, $st['db']['total'] ) ),
							number_format_i18n( $st['db']['total'] )
						)
					);
					if ( $done ) {
						$st['step'] = 'pack';
						$st['pack'] = array(
							'archive_size' => VPNM_Archive::create( $arch ),
							'cur'          => null,
							'list_pos'     => 0,
							'db_done'      => false,
							'files'        => 0,
							'bytes'        => 0,
						);
						if ( $job ) {
							$job->log( sprintf( 'Database copied: %d tables, %s rows.', count( $st['db']['tables'] ), number_format( $st['db']['rows'] ) ) );
						}
					}
					break;

				case 'pack':
					$p = &$st['pack'];
					if ( ! $p['db_done'] ) {
						if ( ! VPNM_Archive::add_file( $p, $arch, $dump, '.vpnm/database.vpnmdb', $time_left ) ) {
							break;
						}
						$p['db_done'] = true;
					}
					$fh = fopen( $list, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
					fseek( $fh, $p['list_pos'] );
					while ( ( $line = fgets( $fh ) ) !== false ) { // phpcs:ignore
						$parts = explode( "\t", rtrim( $line, "\n" ) );
						$name  = $parts[0];
						$src   = self::source_path( $name );
						if ( $src && ! VPNM_Archive::add_file( $p, $arch, $src, $name, $time_left ) ) {
							break; // Mid-file: same line again next time.
						}
						$p['list_pos'] += strlen( $line );
						++$p['files'];
						$p['bytes'] += isset( $parts[1] ) ? (int) $parts[1] : 0;
						if ( call_user_func( $time_left ) <= 0 ) {
							break;
						}
					}
					$eof = feof( $fh ) || false === fgets( $fh );
					fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions
					self::report(
						$job,
						$st,
						sprintf(
							/* translators: 1: files packed, 2: total files */
							__( 'Packing your files… %1$s of %2$s', 'vinaypn-migration' ),
							number_format_i18n( $p['files'] ),
							number_format_i18n( $st['scan']['count'] )
						)
					);
					if ( $eof && empty( $p['cur'] ) && $p['files'] >= $st['scan']['count'] ) {
						$st['step'] = 'finish';
					}
					unset( $p );
					break;

				case 'finish':
					$man = self::manifest( $st );
					VPNM_Archive::finish( $st['pack'], $arch, $man, $st['pack']['files'] + 1 );
					$final = VPNM_Storage::dir() . '/' . $st['name'];
					if ( ! @rename( $arch, $final ) ) { // phpcs:ignore
						throw new VPNM_Exception( esc_html( __( 'Could not save the backup file.', 'vinaypn-migration' ) ) );
					}
					file_put_contents( // phpcs:ignore
						$final . '.json',
						wp_json_encode(
							array(
								'label' => $st['opts']['label'],
								'kind'  => $st['opts']['kind'],
								'site'  => home_url(),
							)
						)
					);
					@unlink( $dump ); // phpcs:ignore
					@unlink( $list ); // phpcs:ignore
					$st['file'] = $st['name'];
					$st['size'] = VPNM_Archive::filesize64( $final );
					$st['step'] = 'done';
					return true;

				case 'done':
					return true;
			}
		}
		return 'done' === $st['step'];
	}

	/**
	 * Archive name -> path on this site.
	 */
	private static function source_path( $name ) {
		return VPNM_Files::source( $name );
	}

	/**
	 * Overall progress 0..100, weighted by bytes.
	 */
	public static function progress( array $st ) {
		$files = max( 1, $st['scan']['bytes'] );
		$db    = $st['dbest'];
		switch ( $st['step'] ) {
			case 'scan':
				return 2;
			case 'db':
				$t = $st['db']['total'];
				return 3 + 30 * ( $db / ( $db + $files ) ) * ( $st['db']['ti'] / max( 1, $t ) ) / 1;
			case 'pack':
				$dbw = 3 + 30 * ( $db / ( $db + $files ) );
				return $dbw + ( 97 - $dbw ) * min( 1, $st['pack']['bytes'] / $files );
			default:
				return 99;
		}
	}

	private static function report( $job, array $st, $msg ) {
		if ( $job ) {
			$job->set( 'export', self::progress( $st ), $msg );
		}
	}

	/**
	 * What the destination needs to know about this site.
	 */
	public static function manifest( array $st ) {
		global $wpdb, $wp_version;
		$up = wp_upload_dir( null, false );
		return array(
			'format'    => 1,
			'plugin'    => VPNM_VERSION,
			'created'   => gmdate( 'c' ),
			'site'      => array(
				'name'        => get_bloginfo( 'name' ),
				'home'        => home_url(),
				'siteurl'     => site_url(),
				'path'        => wp_normalize_path( untrailingslashit( ABSPATH ) ),
				'content_dir' => wp_normalize_path( untrailingslashit( WP_CONTENT_DIR ) ),
				'uploads_dir' => wp_normalize_path( untrailingslashit( $up['basedir'] ) ),
				'content_url' => content_url(),
				'uploads_url' => $up['baseurl'],
				'prefix'      => $wpdb->prefix,
				'multisite'   => is_multisite(),
			),
			'versions'  => array(
				'wordpress' => $wp_version,
				'php'       => PHP_VERSION,
				'mysql'     => $wpdb->db_version(),
			),
			'theme'     => get_stylesheet(),
			'plugins'   => (array) get_option( 'active_plugins', array() ),
			'database'  => array(
				'tables' => count( $st['db']['tables'] ),
				'rows'   => $st['db']['rows'],
				'bytes'  => $st['db']['size'],
			),
			'files'     => array(
				'count'   => $st['pack']['files'],
				'bytes'   => $st['scan']['bytes'],
				'skipped' => $st['scan']['big'],
			),
			'options'   => $st['opts'],
		);
	}
}
