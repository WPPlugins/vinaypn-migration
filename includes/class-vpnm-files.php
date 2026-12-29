<?php
/**
 * Resumable file scanner with sensible exclusions.
 *
 * The list of files is written to a plain text file (path TAB size) so sites with millions
 * of files never need to fit in memory.
 *
 * @package VinayPN_Migration
 */

defined( 'ABSPATH' ) || exit;

class VPNM_Files {

	/**
	 * Folders (relative to wp-content) that never belong in a migration.
	 */
	public static function default_excludes() {
		return apply_filters(
			'vpnm_default_excludes',
			array(
				'vinaypn-migration-backups',
				'plugins/vinaypn-migration',
				'cache',
				'et-cache',
				'wflogs',
				'upgrade',
				'upgrade-temp-backup',
				'ai1wm-backups',
				'updraft',
				'updraftplus',
				'backups-dup-lite',
				'backups-dup-pro',
				'wpvividbackups',
				'backup-guard',
				'uploads/backup-guard',
				'uploads/backwpup',
				'uploads/wp-migrate-db',
				'litespeed',
				'w3tc-cache',
				'debug.log',
			)
		);
	}

	/**
	 * Names skipped anywhere in the tree.
	 */
	public static function skip_names() {
		return array( '.git', '.svn', 'node_modules', '.DS_Store', 'Thumbs.db', '.sass-cache', 'error_log' );
	}

	/**
	 * Root files that are part of WordPress itself or server config (never copied from the root).
	 */
	public static function protected_root_file( $name ) {
		$name = strtolower( $name );
		if ( 0 === strpos( $name, 'wp-' ) || 0 === strpos( $name, '.' ) ) {
			return true;
		}
		return in_array( $name, array( 'index.php', 'xmlrpc.php', 'license.txt', 'readme.html', 'php.ini', '.user.ini', 'web.config', 'error_log' ), true );
	}

	/**
	 * Where the content folders really are on this site. Backups always store them under the
	 * logical names on the left (wp-content/uploads/..., wp-content/plugins/...), so a backup
	 * can move between sites that keep these folders in different places.
	 *
	 * @return array Logical folder (relative to wp-content, '' = wp-content itself) => real path.
	 */
	public static function roots() {
		$content = wp_normalize_path( untrailingslashit( WP_CONTENT_DIR ) );
		$up      = wp_upload_dir( null, false );
		$roots   = array(
			'uploads'    => empty( $up['error'] ) && ! empty( $up['basedir'] ) ? $up['basedir'] : $content . '/uploads',
			'plugins'    => WP_PLUGIN_DIR,
			'mu-plugins' => WPMU_PLUGIN_DIR,
			'themes'     => get_theme_root(),
		);
		foreach ( $roots as $k => $v ) {
			$roots[ $k ] = wp_normalize_path( untrailingslashit( (string) $v ) );
		}
		$roots[''] = $content;
		return $roots;
	}

	/**
	 * The logical root a path (relative to wp-content) belongs to.
	 *
	 * @param string $rel Path relative to wp-content.
	 * @return string Root key from roots().
	 */
	private static function root_of( $rel ) {
		foreach ( array( 'uploads', 'plugins', 'mu-plugins', 'themes' ) as $k ) {
			if ( $rel === $k || 0 === strpos( $rel, $k . '/' ) ) {
				return $k;
			}
		}
		return '';
	}

	/**
	 * Real path of a path relative to wp-content (logical name, see roots()).
	 *
	 * @param string $rel   Path relative to wp-content.
	 * @param array  $roots Result of roots().
	 * @return array array( real path, real root folder it must stay inside ).
	 */
	public static function resolve( $rel, $roots = null ) {
		$roots = $roots ? $roots : self::roots();
		$k     = self::root_of( $rel );
		$rest  = '' === $k ? $rel : ltrim( (string) substr( $rel, strlen( $k ) ), '/' );
		return array( '' === $rest ? $roots[ $k ] : $roots[ $k ] . '/' . $rest, $roots[ $k ] );
	}

	/**
	 * True when $path is inside $base once links are resolved.
	 */
	public static function inside( $path, $base ) {
		$real = realpath( $path );
		$root = realpath( $base );
		if ( false === $real || false === $root ) {
			return false;
		}
		$real = wp_normalize_path( $real );
		$root = untrailingslashit( wp_normalize_path( $root ) );
		return 0 === strpos( $real, $root . '/' );
	}

	/**
	 * Where to read an archive entry from on this site when making a backup. Null = skip.
	 * Linked files are never read, and the file must really be inside its folder.
	 */
	public static function source( $name, $roots = null ) {
		if ( 0 === strpos( $name, 'wp-content/' ) ) {
			list( $path, $base ) = self::resolve( substr( $name, 11 ), $roots );
		} elseif ( 0 === strpos( $name, 'root/' ) && false === strpos( substr( $name, 5 ), '/' ) ) {
			$base = untrailingslashit( ABSPATH );
			$path = $base . '/' . substr( $name, 5 );
		} else {
			return null;
		}
		if ( false !== strpos( $name, '..' ) || is_link( $path ) || ! is_file( $path ) || ! self::inside( $path, $base ) ) {
			return null;
		}
		return $path;
	}

	/**
	 * Accept a destination only if no part of it below $base is a link (a link could send the
	 * write somewhere else) and it cannot climb out of $base. Missing folders are fine: they
	 * are created fresh.
	 *
	 * @return string|null The path, or null when it is not safe.
	 */
	public static function safe_target( $path, $base ) {
		$base = untrailingslashit( wp_normalize_path( $base ) );
		$path = wp_normalize_path( $path );
		if ( 0 !== strpos( $path, $base . '/' ) || ! is_dir( $base ) ) {
			return null;
		}
		$cur = $base;
		foreach ( explode( '/', substr( $path, strlen( $base ) + 1 ) ) as $part ) {
			if ( '' === $part || '.' === $part || '..' === $part ) {
				return null;
			}
			$cur .= '/' . $part;
			if ( is_link( $cur ) ) {
				return null;
			}
			if ( ! file_exists( $cur ) ) {
				break;
			}
		}
		return $path;
	}

	/**
	 * Build the scanner state.
	 */
	public static function scan_init( array $opts ) {
		$ex   = self::default_excludes();
		$ex[] = 'plugins/' . dirname( plugin_basename( VPNM_FILE ) );
		if ( ! empty( $opts['no_media'] ) ) {
			$ex[] = 'uploads';
		}
		if ( ! empty( $opts['no_plugins'] ) ) {
			$ex[] = 'plugins';
			$ex[] = 'mu-plugins';
		}
		if ( ! empty( $opts['no_themes'] ) ) {
			$ex[] = 'themes';
		}
		if ( ! empty( $opts['exclude_paths'] ) ) {
			foreach ( preg_split( '/[\r\n,]+/', (string) $opts['exclude_paths'] ) as $e ) {
				$e = trim( str_replace( '\\', '/', $e ), "/ \t" );
				$e = preg_replace( '~^wp-content/~', '', $e );
				if ( '' !== $e && false === strpos( $e, '..' ) ) {
					$ex[] = $e;
				}
			}
		}
		return array(
			'stack'    => array( '', 'uploads', 'plugins', 'mu-plugins', 'themes' ),
			'excludes' => array_values( array_unique( $ex ) ),
			'root'     => empty( $opts['no_root'] ),
			'root_done'=> false,
			'count'    => 0,
			'bytes'    => 0,
			'max_file' => isset( $opts['max_file_mb'] ) && $opts['max_file_mb'] > 0 ? (int) $opts['max_file_mb'] * 1048576 : 0,
			'big'      => array(),
		);
	}

	/**
	 * Scan until done or out of time. Writes "archive-name\tsize\n" lines to $list.
	 */
	public static function scan_step( array &$st, $list, $time_left ) {
		$roots = self::roots();
		$seen  = array();
		foreach ( $roots as $k => $v ) {
			$seen[ $v ] = $k; // A real folder is scanned once, under its own logical name.
		}
		$out  = fopen( $list, 'ab' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$skip = array_flip( self::skip_names() );
		$ex   = array_flip( $st['excludes'] );

		if ( $st['root'] && ! $st['root_done'] ) {
			// Extra files in the site root such as ads.txt, robots.txt or verification files.
			foreach ( (array) @scandir( ABSPATH ) as $f ) { // phpcs:ignore
				if ( '.' === $f || '..' === $f || self::protected_root_file( $f ) ) {
					continue;
				}
				$p = trailingslashit( ABSPATH ) . $f;
				if ( is_file( $p ) && ! is_link( $p ) && preg_match( '/\.(txt|html?|xml|json|ico|png|jpe?g|svg|webmanifest|pdf)$/i', $f ) ) {
					fwrite( $out, 'root/' . $f . "\t" . filesize( $p ) . "\n" ); // phpcs:ignore
					++$st['count'];
					$st['bytes'] += filesize( $p );
				}
			}
			$st['root_done'] = true;
		}

		while ( $st['stack'] ) {
			$rel = array_pop( $st['stack'] );
			if ( isset( $ex[ $rel ] ) ) {
				continue;
			}
			list( $abs ) = self::resolve( $rel, $roots );
			if ( isset( $seen[ $abs ] ) && $seen[ $abs ] !== $rel ) {
				continue; // This folder is one of the other content folders: scanned under its own name.
			}
			if ( is_link( $abs ) && '' !== $rel && ! isset( $seen[ $abs ] ) ) {
				continue;
			}
			$h   = @opendir( $abs ); // phpcs:ignore
			if ( ! $h ) {
				continue;
			}
			while ( false !== ( $f = readdir( $h ) ) ) { // phpcs:ignore
				if ( '.' === $f || '..' === $f || isset( $skip[ $f ] ) ) {
					continue;
				}
				$r = '' === $rel ? $f : $rel . '/' . $f;
				if ( isset( $ex[ $r ] ) ) {
					continue;
				}
				if ( '' === $rel && isset( $roots[ $f ] ) && '' !== $f ) {
					continue; // uploads, plugins, mu-plugins, themes: scanned from their real location.
				}
				$p = $abs . '/' . $f;
				if ( is_link( $p ) ) {
					continue; // Never follow links: they can point outside the site (loops, other sites, system files).
				}
				if ( is_dir( $p ) ) {
					if ( isset( $seen[ wp_normalize_path( $p ) ] ) ) {
						continue; // One of the content folders kept at a custom place inside another one.
					}
					$st['stack'][] = $r;
				} elseif ( is_file( $p ) ) {
					$size = @filesize( $p ); // phpcs:ignore
					if ( false === $size ) {
						continue;
					}
					if ( $st['max_file'] && $size > $st['max_file'] ) {
						$st['big'][] = $r;
						continue;
					}
					fwrite( $out, 'wp-content/' . $r . "\t" . $size . "\n" ); // phpcs:ignore
					++$st['count'];
					$st['bytes'] += $size;
				}
			}
			closedir( $h );
			if ( call_user_func( $time_left ) <= 0 ) {
				break;
			}
		}
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		return empty( $st['stack'] );
	}

	/**
	 * Where an archive entry goes on this site. Null = skip.
	 */
	public static function destination( $name ) {
		$name = str_replace( '\\', '/', $name );
		if ( false !== strpos( $name, '../' ) || false !== strpos( $name, "\0" ) || 0 === strpos( $name, '.vpnm/' ) ) {
			return null;
		}
		if ( 0 === strpos( $name, 'wp-content/' ) ) {
			$rel = substr( $name, 11 );
			foreach ( array( 'plugins/' . dirname( plugin_basename( VPNM_FILE ) ) . '/', 'vinaypn-migration-backups/' ) as $mine ) {
				if ( 0 === strpos( $rel . '/', $mine ) ) {
					return null;
				}
			}
			// Executable files must not land in uploads (classic malware trick).
			if ( 0 === strpos( $rel, 'uploads/' ) && preg_match( '/\.(php\d?|phtml|phar)$/i', $rel ) ) {
				return null;
			}
			if ( '' === $rel ) {
				return null;
			}
			list( $path, $base ) = self::resolve( $rel );
			return self::safe_target( $path, $base );
		}
		if ( 0 === strpos( $name, 'root/' ) ) {
			$f = substr( $name, 5 );
			if ( '' === $f || false !== strpos( $f, '/' ) || self::protected_root_file( $f ) ) {
				return null;
			}
			// Small files from the site root, such as robots.txt or ads.txt (scanned the same way on export).
			$base = untrailingslashit( wp_normalize_path( ABSPATH ) );
			return self::safe_target( $base . '/' . $f, $base );
		}
		return null;
	}
}
