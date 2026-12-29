<?php
/**
 * WP-CLI commands. Best for very large sites: no browser, no web timeouts.
 *
 * @package VinayPN_Migration
 */

defined( 'ABSPATH' ) || exit;

/**
 * Move and back up this site.
 */
class VPNM_CLI {

	/**
	 * Create a backup (.vpnm) of this site.
	 *
	 * ## OPTIONS
	 *
	 * [--[no-]media]
	 * : Include wp-content/uploads. Use --no-media to leave it out.
	 * ---
	 * default: true
	 * ---
	 *
	 * [--[no-]plugins]
	 * : Include plugins. Use --no-plugins to leave them out.
	 * ---
	 * default: true
	 * ---
	 *
	 * [--[no-]themes]
	 * : Include themes. Use --no-themes to leave them out.
	 * ---
	 * default: true
	 * ---
	 *
	 * [--exclude=<folders>]
	 * : Comma-separated folders inside wp-content to leave out.
	 *
	 * [--label=<text>]
	 * : A note shown in the backup list.
	 *
	 * ## EXAMPLES
	 *
	 *     wp vinaypn export --no-media
	 *
	 * @when after_wp_load
	 */
	public function export( $args, $assoc ) {
		$job = VPNM_Job::create(
			'export',
			array(
				'task' => VPNM_Exporter::init(
					array(
						'no_media'   => ! \WP_CLI\Utils\get_flag_value( $assoc, 'media', true ),
						'no_plugins' => ! \WP_CLI\Utils\get_flag_value( $assoc, 'plugins', true ),
						'no_themes'  => ! \WP_CLI\Utils\get_flag_value( $assoc, 'themes', true ),
						'exclude_paths' => isset( $assoc['exclude'] ) ? $assoc['exclude'] : '',
						'label'      => isset( $assoc['label'] ) ? $assoc['label'] : 'WP-CLI backup',
					)
				),
			)
		);
		$s = $this->drive( $job );
		WP_CLI::success( sprintf( 'Backup saved: %s/%s (%s)', VPNM_Storage::dir(), $s['result']['file'], size_format( $s['result']['size'], 1 ) ) );
	}

	/**
	 * Import a .vpnm backup into this site (replaces it).
	 *
	 * ## OPTIONS
	 *
	 * <file>
	 * : Path to the .vpnm file.
	 *
	 * [--[no-]safety]
	 * : Back up this site before importing. Use --no-safety to skip.
	 * ---
	 * default: true
	 * ---
	 *
	 * [--yes]
	 * : Do not ask for confirmation.
	 *
	 * ## EXAMPLES
	 *
	 *     wp vinaypn import /home/me/old-site.vpnm --yes
	 *
	 * @when after_wp_load
	 */
	public function import( $args, $assoc ) {
		$src = $args[0];
		if ( ! is_file( $src ) ) {
			WP_CLI::error( 'File not found: ' . $src );
		}
		try {
			$p = VPNM_Importer::preview( $src );
		} catch ( Exception $e ) {
			WP_CLI::error( VPNM_Exception::text( $e ) );
		}
		WP_CLI::log( sprintf( 'Backup of %s, created %s, %s, %d files, %d tables.', $p['from'], $p['created'], size_format( $p['size'], 1 ), $p['files'], $p['tables'] ) );
		foreach ( $p['warnings'] as $w ) {
			WP_CLI::warning( $w );
		}
		if ( $p['blocked'] ) {
			WP_CLI::error( 'This backup cannot be imported here.' );
		}
		WP_CLI::confirm( sprintf( 'Replace %s with this backup?', home_url() ), $assoc );
		// Work from the backups folder so the file is protected like all others.
		$is_copy = realpath( dirname( $src ) ) !== realpath( VPNM_Storage::dir() );
		if ( $is_copy ) {
			$size = VPNM_Archive::filesize64( $src );
			$free = VPNM_Storage::free_space();
			if ( null !== $free && $free < $size * 1.05 ) {
				WP_CLI::error( sprintf( 'Not enough disk space: %s free, %s needed.', size_format( $free ), size_format( $size ) ) );
			}
			WP_CLI::log( 'Copying the backup into the VinayPN Migration folder…' );
			// The copy never keeps the name or extension of the original file.
			$dest = VPNM_Storage::dir() . '/' . VPNM_Storage::random_name( 'import' );
			if ( ! copy( $src, $dest ) || VPNM_Archive::filesize64( $dest ) !== $size ) {
				self::remove_copy( $dest );
				WP_CLI::error( 'Could not copy the backup. Check the free disk space and folder permissions.' );
			}
		} else {
			$dest = VPNM_Storage::secure_name( $src );
		}
		try {
			$job = VPNM_Job::create(
				'import',
				array(
					'task' => VPNM_Importer::init(
						$dest,
						array(
							'safety'       => \WP_CLI\Utils\get_flag_value( $assoc, 'safety', true ),
							'delete_after' => $is_copy, // Only our working copy; the original file is never touched.
						)
					),
				)
			);
		} catch ( Exception $e ) {
			if ( $is_copy ) {
				self::remove_copy( $dest );
			}
			WP_CLI::error( VPNM_Exception::text( $e ) );
		}
		$this->drive( $job, $is_copy ? $dest : '' );
		VPNM_Importer::after_import_cleanup();
		WP_CLI::success( 'Import finished. Log in with the username and password from ' . $p['from'] . '.' );
	}

	/**
	 * List backups.
	 *
	 * @subcommand list
	 * @when after_wp_load
	 */
	public function list_( $args, $assoc ) {
		$rows = array();
		foreach ( VPNM_Storage::backups() as $b ) {
			$rows[] = array(
				'file' => $b['file'],
				'size' => size_format( $b['size'], 1 ),
				'date' => gmdate( 'Y-m-d H:i', $b['time'] ),
				'kind' => isset( $b['kind'] ) ? $b['kind'] : '',
			);
		}
		WP_CLI\Utils\format_items( 'table', $rows, array( 'file', 'size', 'date', 'kind' ) );
	}

	/**
	 * Undo the last import (puts the previous database back).
	 *
	 * @when after_wp_load
	 */
	public function undo( $args, $assoc ) {
		WP_CLI::confirm( 'Put the previous database back?', $assoc );
		try {
			VPNM_Database::undo();
		} catch ( Exception $e ) {
			WP_CLI::error( VPNM_Exception::text( $e ) );
		}
		WP_CLI::success( 'Previous database restored.' );
	}

	/**
	 * Delete a working copy made by import.
	 *
	 * @param string $file Full path.
	 */
	private static function remove_copy( $file ) {
		if ( '' !== $file && file_exists( $file ) ) {
			wp_delete_file( $file );
		}
	}

	/**
	 * Run a job to the end.
	 *
	 * @param VPNM_Job $job  Job.
	 * @param string   $copy Working copy to delete if the job fails.
	 */
	private function drive( VPNM_Job $job, $copy = '' ) {
		$bar  = \WP_CLI\Utils\make_progress_bar( 'Working', 100 );
		$last = 0;
		do {
			$s = VPNM_Plugin::run_job( VPNM_Job::load( $job->id ), 60 );
			$p = (int) $s['progress'];
			if ( $p > $last ) {
				$bar->tick( $p - $last );
				$last = $p;
			}
		} while ( 'running' === $s['status'] );
		$bar->finish();
		if ( 'error' === $s['status'] ) {
			self::remove_copy( $copy );
			WP_CLI::error( $s['error'] );
		}
		return $s;
	}
}
