<?php
/**
 * VinayPN Migration archive format (.vpnm).
 *
 * A plain, documented, streamable container. No ZIP limits (4 GB / 65k files),
 * no ZipArchive dependency, and every write can stop and resume at any byte.
 *
 * Layout:
 *   "VPNMAR1\n"                                   8-byte file magic
 *   entry*                                        one per file
 *   footer                                        24 bytes
 *
 * Entry:
 *   "VPNE"                                        4-byte entry magic
 *   N  path length      (uint32 big endian)
 *   J  content size     (uint64 big endian)
 *   N  mtime            (uint32)
 *   N  crc32b of content, 0 = not computed (uint32)
 *   path bytes
 *   content bytes
 *
 * Footer:
 *   "VPNMEND1"                                    8 bytes
 *   J  offset of the manifest entry               8 bytes
 *   J  number of entries                          8 bytes
 *
 * @package VinayPN_Migration
 */

defined( 'ABSPATH' ) || exit;

class VPNM_Archive {

	const MAGIC        = "VPNMAR1\n";
	const ENTRY_MAGIC  = 'VPNE';
	const FOOTER_MAGIC = 'VPNMEND1';
	const HEADER_FIXED = 24; // 4 + 4 + 8 + 4 + 4.
	const FOOTER_SIZE  = 24;
	const BUFFER       = 1048576; // 1 MB.
	const CRC_MAX      = 52428800; // Compute CRC for files up to 50 MB.

	/**
	 * Create a new empty archive.
	 *
	 * @param string $path Archive path.
	 * @return int Bytes written.
	 */
	public static function create( $path ) {
		$fh = fopen( $path, 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( ! $fh ) {
			throw new VPNM_Exception( esc_html( sprintf( 'Cannot create archive: %s', $path ) ) );
		}
		fwrite( $fh, self::MAGIC ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		return strlen( self::MAGIC );
	}

	/**
	 * Build an entry header.
	 */
	public static function entry_header( $name, $size, $mtime, $crc ) {
		return self::ENTRY_MAGIC . pack( 'N', strlen( $name ) ) . pack( 'J', $size ) . pack( 'N', $mtime & 0xFFFFFFFF ) . pack( 'N', $crc ) . $name;
	}

	/**
	 * Append (part of) a file to the archive. Resumable.
	 *
	 * $state keys: archive_size (int, trusted length of the archive), cur (array|null current file
	 * being copied: name, src, size, done).
	 *
	 * @param array    $state    Writer state (by reference).
	 * @param string   $archive  Archive path.
	 * @param string   $src      Source file path.
	 * @param string   $name     Path stored inside the archive.
	 * @param callable $time_left Returns seconds left in this request.
	 * @return bool True when the file was fully written, false if time ran out.
	 */
	public static function add_file( &$state, $archive, $src, $name, $time_left ) {
		$fh = self::open_append( $archive, $state['archive_size'] );

		if ( empty( $state['cur'] ) || $state['cur']['name'] !== $name ) {
			clearstatcache( true, $src );
			$size = @filesize( $src ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			if ( false === $size || ! is_readable( $src ) ) {
				fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions
				return true; // Vanished or unreadable: skip it.
			}
			$crc = ( $size <= self::CRC_MAX ) ? self::crc_file( $src ) : 0;
			fwrite( $fh, self::entry_header( $name, $size, (int) @filemtime( $src ), $crc ) ); // phpcs:ignore
			$state['cur']           = array(
				'name' => $name,
				'size' => $size,
				'done' => 0,
			);
			$state['archive_size'] += self::HEADER_FIXED + strlen( $name );
		}

		$cur = &$state['cur'];
		$in  = fopen( $src, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( $in && $cur['done'] > 0 ) {
			fseek( $in, $cur['done'] );
		}
		while ( $cur['done'] < $cur['size'] ) {
			$want = (int) min( self::BUFFER, $cur['size'] - $cur['done'] );
			$data = $in ? fread( $in, $want ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions
			if ( false === $data || '' === $data ) {
				// File shrank while copying: pad with zeros so the declared size stays true.
				$data = str_repeat( "\0", $want );
			}
			fwrite( $fh, $data ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			$len                    = strlen( $data );
			$cur['done']           += $len;
			$state['archive_size'] += $len;
			if ( $cur['done'] < $cur['size'] && call_user_func( $time_left ) <= 0 ) {
				if ( $in ) {
					fclose( $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions
				}
				fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions
				return false;
			}
		}
		if ( $in ) {
			fclose( $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		}
		fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$state['cur'] = null;
		return true;
	}

	/**
	 * Add a small in-memory string as an entry.
	 */
	public static function add_string( &$state, $archive, $name, $data ) {
		$fh = self::open_append( $archive, $state['archive_size'] );
		fwrite( $fh, self::entry_header( $name, strlen( $data ), time(), crc32( $data ) ) . $data ); // phpcs:ignore
		fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$state['archive_size'] += self::HEADER_FIXED + strlen( $name ) + strlen( $data );
	}

	/**
	 * Finish: write manifest entry and footer.
	 */
	public static function finish( &$state, $archive, array $manifest, $entries ) {
		$offset = $state['archive_size'];
		self::add_string( $state, $archive, '.vpnm/manifest.json', wp_json_encode( $manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
		$fh = self::open_append( $archive, $state['archive_size'] );
		fwrite( $fh, self::FOOTER_MAGIC . pack( 'J', $offset ) . pack( 'J', $entries + 1 ) ); // phpcs:ignore
		fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$state['archive_size'] += self::FOOTER_SIZE;
	}

	/**
	 * Open archive for appending at a trusted length (truncates anything a killed request left behind).
	 */
	private static function open_append( $archive, $size ) {
		$fh = fopen( $archive, 'r+b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( ! $fh ) {
			throw new VPNM_Exception( esc_html( 'Cannot open archive for writing.' ) );
		}
		ftruncate( $fh, $size );
		fseek( $fh, $size );
		return $fh;
	}

	public static function crc_file( $path ) {
		$h = @hash_file( 'crc32b', $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		return $h ? (int) hexdec( $h ) : 0;
	}

	/**
	 * Read the manifest without scanning the whole archive.
	 *
	 * @return array Manifest plus 'entries' and 'archive_bytes'.
	 */
	public static function read_manifest( $archive ) {
		$size = self::filesize64( $archive );
		$fh   = fopen( $archive, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( ! $fh || $size < strlen( self::MAGIC ) + self::FOOTER_SIZE ) {
			throw new VPNM_Exception( esc_html( __( 'This file is not a VinayPN Migration backup, or it is incomplete.', 'vinaypn-migration' ) ) );
		}
		if ( fread( $fh, 8 ) !== self::MAGIC ) { // phpcs:ignore WordPress.WP.AlternativeFunctions
			fclose( $fh ); // phpcs:ignore
			throw new VPNM_Exception( esc_html( __( 'This file is not a VinayPN Migration backup.', 'vinaypn-migration' ) ) );
		}
		fseek( $fh, $size - self::FOOTER_SIZE );
		$foot = fread( $fh, self::FOOTER_SIZE ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( substr( $foot, 0, 8 ) !== self::FOOTER_MAGIC ) {
			fclose( $fh ); // phpcs:ignore
			throw new VPNM_Exception( esc_html( __( 'This backup is incomplete (the upload or download may have stopped early). Please copy it again.', 'vinaypn-migration' ) ) );
		}
		$off     = unpack( 'J', substr( $foot, 8, 8 ) )[1];
		$entries = unpack( 'J', substr( $foot, 16, 8 ) )[1];
		$entry   = self::read_header( $fh, $off );
		if ( ! $entry || '.vpnm/manifest.json' !== $entry['name'] ) {
			fclose( $fh ); // phpcs:ignore
			throw new VPNM_Exception( esc_html( __( 'The backup index is damaged.', 'vinaypn-migration' ) ) );
		}
		$json = fread( $fh, (int) $entry['size'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$man = json_decode( $json, true );
		if ( ! is_array( $man ) ) {
			throw new VPNM_Exception( esc_html( __( 'The backup index is damaged.', 'vinaypn-migration' ) ) );
		}
		$man['entries']       = $entries;
		$man['archive_bytes'] = $size;
		$man['manifest_at']   = $off;
		return $man;
	}

	/**
	 * Read an entry header at $offset. Leaves the handle positioned at the entry content.
	 */
	public static function read_header( $fh, $offset ) {
		fseek( $fh, $offset );
		$fixed = fread( $fh, self::HEADER_FIXED ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( strlen( $fixed ) < self::HEADER_FIXED || substr( $fixed, 0, 4 ) !== self::ENTRY_MAGIC ) {
			return null;
		}
		$nlen = unpack( 'N', substr( $fixed, 4, 4 ) )[1];
		if ( $nlen < 1 || $nlen > 65535 ) {
			return null;
		}
		$name = fread( $fh, $nlen ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		return array(
			'name'    => $name,
			'size'    => unpack( 'J', substr( $fixed, 8, 8 ) )[1],
			'mtime'   => unpack( 'N', substr( $fixed, 16, 4 ) )[1],
			'crc'     => unpack( 'N', substr( $fixed, 20, 4 ) )[1],
			'content' => $offset + self::HEADER_FIXED + $nlen,
		);
	}

	/**
	 * Extract entries one after another, resumable.
	 *
	 * $state keys: offset (next header offset), cur (current entry being written: name, size, done, content, dest).
	 *
	 * @param array    $state     Reader state (by reference).
	 * @param string   $archive   Archive path.
	 * @param callable $map       fn( $name ) => destination path or null to skip.
	 * @param callable $time_left Seconds left.
	 * @param callable $on_file   fn( $entry ) called after each entry finishes (optional).
	 * @return bool True when all entries are done.
	 */
	public static function extract( &$state, $archive, $map, $time_left, $on_file = null ) {
		$fh = fopen( $archive, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( ! $fh ) {
			throw new VPNM_Exception( esc_html( 'Cannot open backup file.' ) );
		}
		$end = isset( $state['end'] ) ? $state['end'] : null;
		if ( null === $end ) {
			$man          = self::read_manifest( $archive );
			$end          = $man['manifest_at'];
			$state['end'] = $end;
		}
		while ( true ) {
			if ( empty( $state['cur'] ) ) {
				if ( $state['offset'] >= $end ) {
					fclose( $fh ); // phpcs:ignore
					return true;
				}
				$e = self::read_header( $fh, $state['offset'] );
				if ( ! $e ) {
					fclose( $fh ); // phpcs:ignore
					throw new VPNM_Exception( esc_html( sprintf( /* translators: %s: byte position in the file. */ __( 'The backup is damaged near byte %s.', 'vinaypn-migration' ), number_format_i18n( $state['offset'] ) ) ) );
				}
				$dest         = call_user_func( $map, $e['name'] );
				$state['cur'] = array(
					'name'    => $e['name'],
					'size'    => $e['size'],
					'crc'     => $e['crc'],
					'mtime'   => $e['mtime'],
					'content' => $e['content'],
					'done'    => 0,
					'dest'    => $dest,
				);
				if ( $dest && ( is_link( $dest ) || is_link( dirname( $dest ) ) ) ) {
					$state['cur']['dest'] = null; // Never write through a link: it could point outside the site.
					$state['skipped'][]   = $e['name'];
					$dest                 = null;
				}
				if ( $dest ) {
					wp_mkdir_p( dirname( $dest ) );
					$out = @fopen( $dest, 'wb' ); // phpcs:ignore
					if ( $out ) {
						fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions
					} else {
						$state['cur']['dest'] = null; // Not writable: skip but keep going.
						$state['skipped'][]   = $e['name'];
					}
				}
			}
			$cur = &$state['cur'];
			if ( $cur['dest'] && is_link( $cur['dest'] ) ) {
				$state['skipped'][] = $cur['name']; // Became a link since the last request: leave it alone.
				$cur['dest']        = null;
			}
			if ( $cur['dest'] && $cur['size'] > 0 ) {
				$out = fopen( $cur['dest'], 'r+b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
				ftruncate( $out, $cur['done'] );
				fseek( $out, $cur['done'] );
				fseek( $fh, $cur['content'] + $cur['done'] );
				while ( $cur['done'] < $cur['size'] ) {
					$data = fread( $fh, (int) min( self::BUFFER, $cur['size'] - $cur['done'] ) ); // phpcs:ignore
					if ( false === $data || '' === $data ) {
						fclose( $out ); // phpcs:ignore
						fclose( $fh ); // phpcs:ignore
						throw new VPNM_Exception( esc_html( __( 'The backup ended early. It may be incomplete.', 'vinaypn-migration' ) ) );
					}
					fwrite( $out, $data ); // phpcs:ignore WordPress.WP.AlternativeFunctions
					$cur['done'] += strlen( $data );
					if ( $cur['done'] < $cur['size'] && call_user_func( $time_left ) <= 0 ) {
						fclose( $out ); // phpcs:ignore
						fclose( $fh ); // phpcs:ignore
						return false;
					}
				}
				fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			} else {
				$cur['done'] = $cur['size'];
			}
			if ( $cur['dest'] ) {
				if ( $cur['crc'] && $cur['size'] <= self::CRC_MAX && self::crc_file( $cur['dest'] ) !== $cur['crc'] ) {
					$state['crc_errors'][] = $cur['name'];
				}
				if ( $cur['mtime'] && ! is_link( $cur['dest'] ) ) {
					@touch( $cur['dest'], $cur['mtime'] ); // phpcs:ignore
				}
			}
			if ( $on_file ) {
				call_user_func( $on_file, $cur );
			}
			$state['offset'] = $cur['content'] + $cur['size'];
			$state['bytes']  = ( isset( $state['bytes'] ) ? $state['bytes'] : 0 ) + $cur['size'];
			$state['count']  = ( isset( $state['count'] ) ? $state['count'] : 0 ) + 1;
			$state['cur']    = null;
			unset( $cur );
			if ( call_user_func( $time_left ) <= 0 ) {
				fclose( $fh ); // phpcs:ignore
				return false;
			}
		}
	}

	/**
	 * Locate one entry by name (scans headers only; skips content).
	 */
	public static function find_entry( $archive, $wanted ) {
		$fh  = fopen( $archive, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$man = self::read_manifest( $archive );
		$off = strlen( self::MAGIC );
		while ( $off < $man['manifest_at'] ) {
			$e = self::read_header( $fh, $off );
			if ( ! $e ) {
				break;
			}
			if ( $e['name'] === $wanted ) {
				fclose( $fh ); // phpcs:ignore
				return $e;
			}
			$off = $e['content'] + $e['size'];
		}
		fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		return null;
	}

	/**
	 * File size that works past 2 GB on all platforms.
	 */
	public static function filesize64( $path ) {
		clearstatcache( true, $path );
		$s = @filesize( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( false !== $s && $s >= 0 ) {
			return $s;
		}
		$fh = @fopen( $path, 'rb' ); // phpcs:ignore
		if ( ! $fh ) {
			return 0;
		}
		fseek( $fh, 0, SEEK_END );
		$s = ftell( $fh );
		fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		return (int) $s;
	}
}
