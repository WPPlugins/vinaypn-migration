<?php
/**
 * Database export and import.
 *
 * Export writes one JSON object per line (table definitions and batches of rows), so it can
 * stop after any batch and resume. Import loads into temporary tables (vpnmt_*), runs the
 * search & replace on each value as it is inserted (one pass, no second scan of the data),
 * and only then swaps the tables in with a single atomic RENAME. The previous tables are kept
 * (vpnmb_*) so the import can be undone with one click.
 *
 * @package VinayPN_Migration
 */

defined( 'ABSPATH' ) || exit;

class VPNM_Database {

	const TMP    = 'vpnmt_';
	const BACKUP = 'vpnmb_';
	const LINE   = 2097152; // Aim for ~2 MB per JSON line.

	/* ------------------------------------------------------------------ *
	 * Export
	 * ------------------------------------------------------------------ */

	/**
	 * Tables of this site (base tables only, matching the table prefix).
	 */
	public static function site_tables() {
		global $wpdb;
		$like = $wpdb->esc_like( $wpdb->prefix ) . '%';
		$rows = $wpdb->get_results( $wpdb->prepare( 'SHOW FULL TABLES WHERE `Table_type` = %s', 'BASE TABLE' ), ARRAY_N ); // phpcs:ignore WordPress.DB
		$out  = array();
		foreach ( (array) $rows as $r ) {
			$name = $r[0];
			if ( 0 === strpos( $name, $wpdb->prefix ) ) {
				$out[] = $name;
			}
		}
		unset( $like );
		return $out;
	}

	public static function table_sizes() {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT TABLE_NAME n, (DATA_LENGTH + INDEX_LENGTH) s, TABLE_ROWS r FROM information_schema.TABLES WHERE TABLE_SCHEMA = %s AND TABLE_NAME LIKE %s', DB_NAME, $wpdb->esc_like( $wpdb->prefix ) . '%' ), ARRAY_A ); // phpcs:ignore WordPress.DB
		$out  = array();
		foreach ( (array) $rows as $r ) {
			$out[ $r['n'] ] = array(
				'bytes' => (int) $r['s'],
				'rows'  => (int) $r['r'],
			);
		}
		return $out;
	}

	/**
	 * Prepare export state.
	 */
	public static function export_init( array $opts ) {
		global $wpdb;
		$tables = array();
		$skip   = isset( $opts['skip_tables'] ) ? (array) $opts['skip_tables'] : array();
		foreach ( self::site_tables() as $t ) {
			if ( in_array( $t, $skip, true ) ) {
				continue;
			}
			$tables[] = $t;
		}
		return array(
			'tables'   => $tables,
			'ti'       => 0,
			'last'     => null,
			'offset'   => 0,
			'rows'     => 0,
			'size'     => 0,
			'started'  => false,
			'opts'     => $opts,
			'prefix'   => $wpdb->prefix,
			'total'    => max( 1, count( $tables ) ),
		);
	}

	/**
	 * Export as much as time allows. Returns true when done.
	 */
	public static function export_step( array &$st, $file, $time_left ) {
		global $wpdb;
		$fh = fopen( $file, file_exists( $file ) ? 'r+b' : 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		ftruncate( $fh, $st['size'] );
		fseek( $fh, $st['size'] );
		$wpdb->query( 'SET SESSION sql_mode = ""' ); // phpcs:ignore WordPress.DB

		while ( $st['ti'] < count( $st['tables'] ) ) {
			$table = $st['tables'][ $st['ti'] ];
			$short = substr( $table, strlen( $st['prefix'] ) );

			if ( ! $st['started'] ) {
				$create = $wpdb->get_row( $wpdb->prepare( 'SHOW CREATE TABLE %i', $table ), ARRAY_N ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				if ( ! $create ) {
					++$st['ti'];
					continue;
				}
				$sql = preg_replace( '/^CREATE TABLE `[^`]+`/', 'CREATE TABLE `{{TABLE}}`', $create[1] );
				$sql = preg_replace( '/\s+AUTO_INCREMENT=\d+/', '', $sql );
				$sql = str_replace( array( "\r\n", "\n" ), ' ', $sql );
				$pk  = self::primary_key( $table );
				self::write( $fh, $st, array( 'k' => 'table', 'n' => $short, 'sql' => $sql ) );
				$st['started'] = true;
				$st['pk']      = $pk;
				$st['last']    = null;
				$st['offset']  = 0;
				$st['batch']   = 500;
			}

			$f     = self::filter_where( $short, $st['opts'] );
			$pk    = $st['pk'];
			$first = null === $st['last'] ? 1 : 0;
			$last  = (int) $st['last'];
			$lim   = (int) $st['batch'];
			$off   = (int) $st['offset'];
			if ( $pk && $f ) {
				$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE ( %d = 1 OR %i > %d ) AND %i NOT LIKE %s AND %i NOT LIKE %s ORDER BY %i LIMIT %d', $table, $first, $pk, $last, $f[0], $f[1], $f[0], $f[2], $pk, $lim ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			} elseif ( $pk ) {
				$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE ( %d = 1 OR %i > %d ) ORDER BY %i LIMIT %d', $table, $first, $pk, $last, $pk, $lim ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			} elseif ( $f ) {
				$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE %i NOT LIKE %s AND %i NOT LIKE %s LIMIT %d, %d', $table, $f[0], $f[1], $f[0], $f[2], $off, $lim ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			} else {
				$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i LIMIT %d, %d', $table, $off, $lim ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			}
			if ( $wpdb->last_error ) {
				throw new VPNM_Exception( esc_html( sprintf( 'Database error on %s: %s', $table, $wpdb->last_error ) ) );
			}

			if ( empty( $rows ) ) {
				++$st['ti'];
				$st['started'] = false;
			} else {
				$cols  = array_keys( $rows[0] );
				$batch = array();
				$bytes = 0;
				foreach ( $rows as $row ) {
					$enc = array();
					foreach ( $row as $v ) {
						$enc[] = self::encode_value( $v );
					}
					$batch[] = $enc;
					$bytes  += 64;
					foreach ( $row as $v ) {
						$bytes += null === $v ? 4 : strlen( $v );
					}
					if ( $bytes >= self::LINE ) {
						self::write( $fh, $st, array( 'k' => 'rows', 'n' => $short, 'c' => $cols, 'r' => $batch ) );
						$batch = array();
						$bytes = 0;
					}
				}
				if ( $batch ) {
					self::write( $fh, $st, array( 'k' => 'rows', 'n' => $short, 'c' => $cols, 'r' => $batch ) );
				}
				$n           = count( $rows );
				$st['rows'] += $n;
				if ( $pk ) {
					$st['last'] = (int) $rows[ $n - 1 ][ $pk ];
				} else {
					$st['offset'] += $n;
				}
				// Adapt the batch to row size: big rows -> smaller batches (protects memory).
				$avg         = max( 1, $bytes / max( 1, $n ) );
				$st['batch'] = (int) max( 20, min( 2000, self::LINE / max( 200, $avg ) ) );
			}

			if ( call_user_func( $time_left ) <= 0 ) {
				fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions
				return false;
			}
		}
		self::write( $fh, $st, array( 'k' => 'end' ) );
		fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		return true;
	}

	private static function write( $fh, array &$st, array $obj ) {
		$line = wp_json_encode( $obj, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		if ( false === $line ) {
			throw new VPNM_Exception( esc_html( 'Could not encode database rows.' ) );
		}
		fwrite( $fh, $line . "\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$st['size'] += strlen( $line ) + 1;
	}

	/**
	 * Values: null stays null, valid UTF-8 text stays a string, anything else becomes {"b": base64}.
	 */
	public static function encode_value( $v ) {
		if ( null === $v ) {
			return null;
		}
		if ( preg_match( '//u', $v ) ) {
			return $v;
		}
		return array( 'b' => base64_encode( $v ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
	}

	public static function decode_value( $v ) {
		if ( is_array( $v ) ) {
			return base64_decode( $v['b'] ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
		}
		return $v;
	}

	/**
	 * Single integer primary key (fast keyset paging), or null.
	 */
	private static function primary_key( $table ) {
		global $wpdb;
		$keys = $wpdb->get_results( $wpdb->prepare( 'SHOW KEYS FROM %i WHERE Key_name = %s', $table, 'PRIMARY' ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( 1 !== count( (array) $keys ) ) {
			return null;
		}
		$col  = $keys[0]['Column_name'];
		$type = $wpdb->get_row( $wpdb->prepare( 'SHOW COLUMNS FROM %i WHERE Field = %s', $table, $col ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return ( $type && preg_match( '/int/i', $type['Type'] ) ) ? $col : null;
	}

	/**
	 * Optional data filters (smaller, cleaner migrations).
	 */
	private static function filter_where( $short, $opts ) {
		global $wpdb;
		if ( 'posts' === $short && ! empty( $opts['no_revisions'] ) ) {
			return array( 'post_type', $wpdb->esc_like( 'revision' ), $wpdb->esc_like( 'revision' ) );
		}
		if ( 'options' === $short && ! empty( $opts['no_transients'] ) ) {
			return array( 'option_name', $wpdb->esc_like( '_transient_' ) . '%', $wpdb->esc_like( '_site_transient_' ) . '%' );
		}
		if ( 'comments' === $short && ! empty( $opts['no_spam'] ) ) {
			return array( 'comment_approved', $wpdb->esc_like( 'spam' ), $wpdb->esc_like( 'trash' ) );
		}
		return null;
	}

	/**
	 * Short table names read from a backup: letters, digits and underscores only.
	 */
	private static function safe_short( $name ) {
		if ( ! is_string( $name ) || ! preg_match( '/^[A-Za-z0-9_]{1,48}$/', $name ) ) {
			throw new VPNM_Exception( esc_html( __( 'The backup contains an invalid table name.', 'vinaypn-migration' ) ) );
		}
		return $name;
	}

	/**
	 * Column names read from a backup.
	 */
	private static function safe_cols( $cols ) {
		foreach ( (array) $cols as $c ) {
			if ( ! is_string( $c ) || ! preg_match( '/^[A-Za-z0-9_$\-]{1,64}$/', $c ) ) {
				throw new VPNM_Exception( esc_html( __( 'The backup contains an invalid column name.', 'vinaypn-migration' ) ) );
			}
		}
		return array_values( (array) $cols );
	}

	/* ------------------------------------------------------------------ *
	 * Import
	 * ------------------------------------------------------------------ */

	/**
	 * Import as much as time allows from the dump that sits inside the archive.
	 *
	 * $st: pos (absolute byte offset in archive), end, tables (short names created),
	 * prefix_from, rows.
	 *
	 * @return bool True when done.
	 */
	public static function import_step( array &$st, $archive, VPNM_Replace $replace, $time_left ) {
		global $wpdb;
		self::session();
		$fh = fopen( $archive, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		fseek( $fh, $st['pos'] );
		$max = self::max_packet();

		while ( $st['pos'] < $st['end'] ) {
			$line = fgets( $fh );
			if ( false === $line ) {
				break;
			}
			$len = strlen( $line );
			$obj = json_decode( $line, true );
			if ( ! is_array( $obj ) ) {
				fclose( $fh ); // phpcs:ignore
				throw new VPNM_Exception( esc_html( __( 'The database part of the backup is damaged.', 'vinaypn-migration' ) ) );
			}
			if ( 'table' === $obj['k'] ) {
				$tmp = self::TMP . self::safe_short( $obj['n'] );
				$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $tmp ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$create = self::compat_create( (string) $obj['sql'], $st );
				// Only a single CREATE TABLE statement for the placeholder table is accepted:
				// no statement separators outside quoted strings.
				$bare = preg_replace( "/'(?:[^'\\\\]|\\\\.|'')*'/s", "''", $create );
				if ( ! preg_match( '/^CREATE TABLE `\{\{TABLE\}\}` \(/', $create ) || false !== strpos( (string) $bare, ';' ) ) {
					fclose( $fh ); // phpcs:ignore
					throw new VPNM_Exception( esc_html( __( 'The database part of the backup is damaged.', 'vinaypn-migration' ) ) );
				}
				// The table name goes in through the %i identifier placeholder; literal % signs are escaped.
				$tpl = 'CREATE TABLE %i' . str_replace( '%', '%%', substr( $create, strlen( 'CREATE TABLE `{{TABLE}}`' ) ) );
				$wpdb->check_current_query = false;
				if ( false === $wpdb->query( $wpdb->prepare( $tpl, $tmp ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Restoring a backup needs the CREATE TABLE column definitions it holds (validated above as one CREATE TABLE statement); the table name is passed through the %i placeholder.
					fclose( $fh ); // phpcs:ignore
					throw new VPNM_Exception( esc_html( sprintf( 'Could not create table %s: %s', $obj['n'], $wpdb->last_error ) ) );
				}
				$st['tables'][] = $obj['n'];
				$st['current']  = $obj['n'];
			} elseif ( 'rows' === $obj['k'] ) {
				self::insert_rows( self::TMP . self::safe_short( $obj['n'] ), self::safe_cols( $obj['c'] ), (array) $obj['r'], $replace, $max, ! empty( $st['resumed'] ) );
				$st['rows']   += count( $obj['r'] );
				$st['resumed'] = false;
			} elseif ( 'end' === $obj['k'] ) {
				$st['pos'] = $st['end'];
				break;
			}
			$st['pos'] += $len;
			if ( call_user_func( $time_left ) <= 0 ) {
				break;
			}
		}
		fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		// If this request is killed before state is saved, the next run repeats the last batch:
		// duplicates are then ignored.
		$st['resumed'] = true;
		return $st['pos'] >= $st['end'];
	}

	private static function insert_rows( $table, $cols, $rows, VPNM_Replace $replace, $max, $ignore_dupes ) {
		global $wpdb;
		$head = $wpdb->prepare( 'INSERT INTO %i (' . implode( ',', array_fill( 0, count( $cols ), '%i' ) ) . ') VALUES ', array_merge( array( $table ), $cols ) ); // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders -- One %i per column.
		$sql  = '';
		foreach ( $rows as $row ) {
			$ph   = array();
			$vals = array();
			foreach ( (array) $row as $v ) {
				$v = self::decode_value( $v );
				if ( null === $v ) {
					$ph[] = 'NULL';
					continue;
				}
				$ph[]   = '%s';
				$vals[] = $replace->run( $v );
			}
			$tuple = $vals ? $wpdb->prepare( '(' . implode( ',', $ph ) . ')', $vals ) : '(' . implode( ',', $ph ) . ')'; // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders, WordPress.DB.PreparedSQL.NotPrepared -- One %s per value; NULL is a literal.
			if ( '' !== $sql && strlen( $sql ) + strlen( $tuple ) + 1 > $max ) {
				self::run_insert( $head, $sql, $ignore_dupes );
				$sql = '';
			}
			$sql .= ( '' === $sql ? '' : ',' ) . $tuple;
		}
		if ( '' !== $sql ) {
			self::run_insert( $head, $sql, $ignore_dupes );
		}
	}

	private static function run_insert( $head, $values, $ignore_dupes ) {
		global $wpdb;
		$q = $ignore_dupes ? str_replace( 'INSERT INTO', 'INSERT IGNORE INTO', $head ) : $head;
		// Binary and non-UTF-8 values are already escaped; stop wpdb from "cleaning" them.
		$wpdb->check_current_query = false;
		if ( false === $wpdb->query( $q . $values ) ) { // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $q and $values are both built with $wpdb->prepare() in insert_rows().
			if ( false !== stripos( $wpdb->last_error, 'Duplicate entry' ) ) {
				$wpdb->check_current_query = false;
				$wpdb->query( str_replace( 'INSERT INTO', 'INSERT IGNORE INTO', $head ) . $values ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Built with $wpdb->prepare() in insert_rows().
				return;
			}
			throw new VPNM_Exception( esc_html( 'Database insert failed: ' . $wpdb->last_error ) );
		}
	}

	public static function session() {
		global $wpdb;
		$wpdb->query( "SET SESSION sql_mode = 'NO_AUTO_VALUE_ON_ZERO'" ); // phpcs:ignore WordPress.DB
		$wpdb->query( 'SET SESSION foreign_key_checks = 0' ); // phpcs:ignore WordPress.DB
		$wpdb->query( 'SET SESSION unique_checks = 0' ); // phpcs:ignore WordPress.DB
	}

	private static function max_packet() {
		global $wpdb;
		$p = (int) $wpdb->get_var( 'SELECT @@max_allowed_packet' ); // phpcs:ignore WordPress.DB
		return (int) max( 262144, min( 8388608, $p ? $p * 0.75 : 1048576 ) );
	}

	/**
	 * Make a CREATE TABLE from another server work here:
	 * utf8mb4 on old MySQL, MySQL 8 collations on MariaDB, and so on.
	 */
	private static function compat_create( $sql, array &$st ) {
		global $wpdb;
		if ( ! isset( $st['collations'] ) ) {
			$st['collations'] = array_map( 'strtolower', (array) $wpdb->get_col( 'SHOW COLLATION', 0 ) ); // phpcs:ignore WordPress.DB
			$st['utf8mb4']    = $wpdb->has_cap( 'utf8mb4' );
		}
		if ( ! $st['utf8mb4'] ) {
			$sql = str_ireplace( 'utf8mb4', 'utf8', $sql );
		}
		$have = array_flip( $st['collations'] );
		return preg_replace_callback(
			'/(COLLATE[= ])(\w+)/i',
			function ( $m ) use ( $have ) {
				$c = strtolower( $m[2] );
				if ( isset( $have[ $c ] ) ) {
					return $m[0];
				}
				$cs = 0 === strpos( $c, 'utf8mb4' ) ? 'utf8mb4' : ( 0 === strpos( $c, 'utf8' ) ? 'utf8' : null );
				foreach ( $cs ? array( $cs . '_unicode_520_ci', $cs . '_unicode_ci', $cs . '_general_ci' ) : array() as $try ) {
					if ( isset( $have[ $try ] ) ) {
						return $m[1] . $try;
					}
				}
				return $m[0];
			},
			$sql
		);
	}

	/**
	 * Fix keys that contain the table prefix (roles, capabilities, user settings).
	 */
	public static function fix_prefix_keys( $from, $to ) {
		global $wpdb;
		if ( $from === $to ) {
			return;
		}
		$opt = self::TMP . 'options';
		$um  = self::TMP . 'usermeta';
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET option_name = %s WHERE option_name = %s', $opt, $to . 'user_roles', $from . 'user_roles' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET meta_key = CONCAT(%s, SUBSTRING(meta_key, %d)) WHERE meta_key LIKE %s', $um, $to, strlen( $from ) + 1, $wpdb->esc_like( $from ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Atomically swap the imported tables in. Current tables are kept as vpnmb_* for undo.
	 */
	public static function switch_tables( array $imported ) {
		global $wpdb;
		$prefix = $wpdb->prefix;
		// Old undo copy is replaced by this one.
		foreach ( self::tables_with( self::BACKUP ) as $t ) {
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $t ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		$renames = array();
		foreach ( self::site_tables() as $t ) {
			array_push( $renames, $t, self::BACKUP . substr( $t, strlen( $prefix ) ) );
		}
		foreach ( array_unique( $imported ) as $short ) {
			array_push( $renames, self::TMP . self::safe_short( $short ), $prefix . $short );
		}
		if ( false === self::rename_tables( $renames ) ) {
			throw new VPNM_Exception( esc_html( 'Could not switch to the imported database: ' . $wpdb->last_error ) );
		}
		$wpdb->flush();
		wp_cache_flush();
	}

	/**
	 * Undo the last import: put the previous tables back.
	 */
	public static function undo() {
		global $wpdb;
		$prefix = $wpdb->prefix;
		$backup = self::tables_with( self::BACKUP );
		if ( ! $backup ) {
			throw new VPNM_Exception( esc_html( __( 'There is nothing to undo.', 'vinaypn-migration' ) ) );
		}
		foreach ( self::tables_with( self::TMP ) as $t ) {
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $t ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		$renames = array();
		foreach ( self::site_tables() as $t ) {
			array_push( $renames, $t, self::TMP . substr( $t, strlen( $prefix ) ) );
		}
		foreach ( $backup as $t ) {
			array_push( $renames, $t, $prefix . substr( $t, strlen( self::BACKUP ) ) );
		}
		self::rename_tables( $renames );
		foreach ( self::tables_with( self::TMP ) as $t ) {
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $t ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		wp_cache_flush();
	}

	/**
	 * One atomic RENAME TABLE a TO b, c TO d ... with every name as a %i placeholder.
	 *
	 * @param string[] $names Flat list: from, to, from, to...
	 */
	private static function rename_tables( array $names ) {
		global $wpdb;
		if ( ! $names ) {
			return true;
		}
		$pairs = implode( ', ', array_fill( 0, (int) ( count( $names ) / 2 ), '%i TO %i' ) );
		return $wpdb->query( $wpdb->prepare( 'RENAME TABLE ' . $pairs, $names ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQLPlaceholders, WordPress.DB.PreparedSQL.NotPrepared -- Two %i per pair.
	}

	public static function drop_with( $prefix ) {
		global $wpdb;
		foreach ( self::tables_with( $prefix ) as $t ) {
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $t ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
	}

	public static function tables_with( $prefix ) {
		global $wpdb;
		return (array) $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $prefix ) . '%' ) ); // phpcs:ignore WordPress.DB
	}

	public static function has_undo() {
		return (bool) self::tables_with( self::BACKUP );
	}
}
