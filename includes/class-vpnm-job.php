<?php
/**
 * Storage paths, job state and time budgets.
 *
 * Every long task is a "job": a folder with state.json that is saved after each small unit
 * of work. Each web request runs the job for a few seconds and stops, so no host timeout or
 * dropped connection can break a migration; the next request continues where it stopped.
 *
 * @package VinayPN_Migration
 */

defined( 'ABSPATH' ) || exit;

class VPNM_Exception extends Exception {

	/**
	 * Plain-text message of any error, for JSON replies, logs and WP-CLI.
	 * Messages are escaped with esc_html() when thrown, so decode them here.
	 *
	 * @param Throwable $e The error.
	 * @return string
	 */
	public static function text( $e ) {
		return wp_specialchars_decode( $e->getMessage(), ENT_QUOTES );
	}
}

class VPNM_Storage {

	/**
	 * Folder for backups and jobs. Protected from web access.
	 */
	public static function dir() {
		$dir = trailingslashit( WP_CONTENT_DIR ) . 'vinaypn-migration-backups';
		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
		}
		self::protect( $dir );
		return $dir;
	}

	public static function jobs_dir() {
		$d = self::dir() . '/jobs';
		if ( ! is_dir( $d ) ) {
			wp_mkdir_p( $d );
			self::protect( $d );
		}
		return $d;
	}

	public static function protect( $dir ) {
		$files = array(
			'index.php'  => "<?php\n// Silence is golden.\n",
			'.htaccess'  => "# Apache 2.4\n<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n# Apache 2.2\n<IfModule !mod_authz_core.c>\nOrder deny,allow\nDeny from all\n</IfModule>\nOptions -Indexes\n",
			'web.config' => "<configuration><system.webServer><authorization><deny users=\"*\" /></authorization></system.webServer></configuration>\n",
			'index.html' => '',
		);
		foreach ( $files as $name => $content ) {
			if ( ! file_exists( "$dir/$name" ) ) {
				@file_put_contents( "$dir/$name", $content ); // phpcs:ignore
			}
		}
	}

	/**
	 * Backups in the folder, newest first.
	 */
	public static function backups() {
		$list = array();
		foreach ( (array) glob( self::dir() . '/*.vpnm' ) as $f ) {
			$item = array(
				'file'  => basename( $f ),
				'size'  => VPNM_Archive::filesize64( $f ),
				'time'  => (int) filemtime( $f ),
				'label' => '',
				'site'  => '',
			);
			$meta = $f . '.json';
			if ( file_exists( $meta ) ) {
				$m             = json_decode( (string) file_get_contents( $meta ), true ); // phpcs:ignore
				$item['label'] = isset( $m['label'] ) ? $m['label'] : '';
				$item['site']  = isset( $m['site'] ) ? $m['site'] : '';
				$item['kind']  = isset( $m['kind'] ) ? $m['kind'] : 'manual';
			}
			$list[] = $item;
		}
		usort(
			$list,
			function ( $a, $b ) {
				return $b['time'] - $a['time'];
			}
		);
		return $list;
	}

	/**
	 * Resolve a backup file name safely (no path tricks).
	 */
	public static function backup_path( $name ) {
		$name = sanitize_file_name( wp_basename( (string) $name ) );
		if ( '' === $name || ! preg_match( '/\.vpnm$/', $name ) ) {
			return null;
		}
		$p = self::dir() . '/' . $name;
		return file_exists( $p ) ? $p : null;
	}

	/**
	 * Unguessable backup file name: site-date-random.vpnm
	 */
	public static function new_backup_name() {
		$host = wp_parse_url( home_url(), PHP_URL_HOST );
		$path = trim( (string) wp_parse_url( home_url(), PHP_URL_PATH ), '/' );
		return self::random_name( $host . ( $path ? '-' . $path : '' ) );
	}

	/**
	 * Safe, unguessable file name: words-date-32 random characters.vpnm
	 *
	 * The readable part is reduced to letters, digits and dashes, so nothing of an original
	 * extension (such as .php) survives, and the name always ends in .vpnm.
	 *
	 * @param string $label Readable first part, for example a site address or an original file name.
	 * @return string
	 */
	public static function random_name( $label ) {
		$label = preg_replace( '/\.vpnm$/i', '', (string) $label );
		$label = preg_replace( '/-\d{8}-\d{6}-[a-z0-9]{32}$/i', '', $label ); // Already one of our names: do not stack suffixes.
		$slug  = trim( substr( preg_replace( '/[^a-z0-9]+/', '-', strtolower( remove_accents( $label ) ) ), 0, 60 ), '-' );
		return ( '' === $slug ? 'backup' : $slug ) . '-' . gmdate( 'Ymd-His' ) . '-' . strtolower( wp_generate_password( 32, false ) ) . '.vpnm';
	}

	/**
	 * A backup that was put in the folder by hand (FTP) keeps the name its owner gave it, which can
	 * be guessed. Give it an unguessable name and return the new path.
	 *
	 * @param string $path Full path of a file directly inside the backups folder.
	 * @return string
	 */
	public static function secure_name( $path ) {
		if ( preg_match( '/^[a-z0-9-]+-[a-z0-9]{32}\.vpnm$/', basename( $path ) ) ) {
			return $path;
		}
		$new = self::dir() . '/' . self::random_name( basename( $path ) );
		if ( ! @rename( $path, $new ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors
			return $path; // Not allowed to rename (owned by another user): the backup still works.
		}
		if ( file_exists( $path . '.json' ) ) {
			@rename( $path . '.json', $new . '.json' ); // phpcs:ignore WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors
		}
		return $new;
	}

	/**
	 * Move a finished file into place, or stop with a clear message.
	 *
	 * @param string $from Full path.
	 * @param string $to   Full path.
	 * @throws VPNM_Exception When the file cannot be moved.
	 */
	public static function move( $from, $to ) {
		if ( ! @rename( $from, $to ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors
			throw new VPNM_Exception( esc_html( __( 'Could not save the backup file. Check the free disk space and folder permissions.', 'vinaypn-migration' ) ) );
		}
	}

	public static function free_space() {
		$f = function_exists( 'disk_free_space' ) ? @disk_free_space( self::dir() ) : false; // phpcs:ignore
		return false === $f ? null : (float) $f;
	}
}

class VPNM_Job {

	public $id;
	public $dir;
	public $state = array();
	private $lock;
	private $started;
	private $budget;

	/**
	 * Create a job. The folder holds the database copy while a backup is made, so its name must be
	 * impossible to guess on servers that ignore .htaccess.
	 */
	public static function create( $type, array $state ) {
		$id  = $type . '-' . gmdate( 'YmdHis' ) . '-' . strtolower( wp_generate_password( 32, false ) );
		$job = new self( $id, true );
		$job->state = array_merge(
			array(
				'id'       => $id,
				'type'     => $type,
				'phase'    => 'start',
				'status'   => 'running',
				'progress' => 0,
				'message'  => '',
				'created'  => time(),
				'updated'  => time(),
				'log'      => array(),
				'token'    => wp_generate_password( 32, false ),
			),
			$state
		);
		$job->save();
		return $job;
	}

	/**
	 * Load an existing job. Returns null if not found.
	 */
	public static function load( $id ) {
		$id = preg_replace( '/[^a-z0-9\-]/i', '', (string) $id );
		if ( '' === $id || ! file_exists( VPNM_Storage::jobs_dir() . '/' . $id . '/state.json' ) ) {
			return null;
		}
		return new self( $id, false );
	}

	private function __construct( $id, $new ) {
		$this->id  = $id;
		$this->dir = VPNM_Storage::jobs_dir() . '/' . $id;
		if ( $new ) {
			wp_mkdir_p( $this->dir );
			VPNM_Storage::protect( $this->dir );
		} else {
			$this->state = (array) json_decode( (string) file_get_contents( $this->dir . '/state.json' ), true ); // phpcs:ignore
		}
	}

	/**
	 * Only one request may work on a job at a time (double clicks, retries, two tabs).
	 */
	public function lock() {
		$this->lock = fopen( $this->dir . '/lock', 'c' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( ! $this->lock || ! flock( $this->lock, LOCK_EX | LOCK_NB ) ) {
			return false;
		}
		// Re-read state now that we own the lock.
		$this->state = (array) json_decode( (string) file_get_contents( $this->dir . '/state.json' ), true ); // phpcs:ignore
		return true;
	}

	public function unlock() {
		if ( $this->lock ) {
			flock( $this->lock, LOCK_UN );
			fclose( $this->lock ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			$this->lock = null;
		}
	}

	/**
	 * Atomic save: write temp then rename, so a killed request never leaves half a state file.
	 */
	public function save() {
		$this->state['updated'] = time();
		$tmp                    = $this->dir . '/state.json.tmp';
		file_put_contents( $tmp, wp_json_encode( $this->state, JSON_UNESCAPED_SLASHES ) ); // phpcs:ignore
		rename( $tmp, $this->dir . '/state.json' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
	}

	/**
	 * Start the clock for this request.
	 *
	 * @param int|null $seconds Seconds to work. Null = derived from the host's max_execution_time.
	 */
	public function begin( $seconds = null ) {
		@set_time_limit( 0 ); // phpcs:ignore
		@ignore_user_abort( true ); // phpcs:ignore
		if ( null === $seconds ) {
			$max     = (int) ini_get( 'max_execution_time' );
			$seconds = $max > 0 ? max( 5, min( 20, (int) ( $max * 0.5 ) ) ) : 20;
		}
		$this->budget  = (int) apply_filters( 'vpnm_step_seconds', $seconds );
		$this->started = microtime( true );
	}

	/**
	 * Ask a job to stop. Kept in its own file so a request that is working on the job right now
	 * cannot overwrite it when it saves its state.
	 */
	public function request_cancel() {
		file_put_contents( $this->dir . '/cancel', '1' ); // phpcs:ignore
	}

	public function cancel_requested() {
		clearstatcache( true, $this->dir . '/cancel' );
		return file_exists( $this->dir . '/cancel' );
	}

	public function time_left() {
		if ( $this->cancel_requested() ) {
			return 0;
		}
		return $this->budget - ( microtime( true ) - $this->started );
	}

	/**
	 * Callable for code that needs "seconds left".
	 */
	public function clock() {
		return array( $this, 'time_left' );
	}

	public function log( $msg ) {
		$this->state['log'][] = gmdate( 'H:i:s' ) . ' ' . $msg;
		if ( count( $this->state['log'] ) > 200 ) {
			$this->state['log'] = array_slice( $this->state['log'], -200 );
		}
		file_put_contents( $this->dir . '/log.txt', gmdate( 'Y-m-d H:i:s' ) . ' ' . $msg . "\n", FILE_APPEND ); // phpcs:ignore
	}

	public function set( $phase, $progress, $message ) {
		$this->state['phase']    = $phase;
		$this->state['progress'] = max( 0, min( 100, round( $progress, 1 ) ) );
		$this->state['message']  = $message;
	}

	/**
	 * Public view of the job for the browser (no secrets).
	 */
	public function public_state() {
		$s = $this->state;
		return array(
			'id'       => $this->id,
			'type'     => $s['type'],
			'phase'    => $s['phase'],
			'status'   => $s['status'],
			'progress' => $s['progress'],
			'message'  => $s['message'],
			'result'   => isset( $s['result'] ) ? $s['result'] : null,
			'error'    => isset( $s['error'] ) ? $s['error'] : null,
			'log'      => array_slice( isset( $s['log'] ) ? $s['log'] : array(), -8 ),
		);
	}

	/**
	 * Remove the job folder.
	 */
	public function destroy() {
		self::rrmdir( $this->dir );
	}

	public static function rrmdir( $dir ) {
		if ( ! is_dir( $dir ) || false === strpos( wp_normalize_path( $dir ), '/vinaypn-migration-backups/' ) ) {
			return;
		}
		$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
		foreach ( $it as $f ) {
			$f->isDir() ? @rmdir( $f->getPathname() ) : @unlink( $f->getPathname() ); // phpcs:ignore
		}
		@rmdir( $dir ); // phpcs:ignore
	}

	/**
	 * Delete jobs older than two days (finished or abandoned).
	 */
	public static function cleanup() {
		// Uploads, downloads and transfers that were started but never finished.
		foreach ( (array) glob( VPNM_Storage::dir() . '/*.part' ) as $f ) {
			if ( filemtime( $f ) < time() - 2 * DAY_IN_SECONDS ) {
				@unlink( $f ); // phpcs:ignore
			}
		}
		foreach ( (array) glob( VPNM_Storage::jobs_dir() . '/*', GLOB_ONLYDIR ) as $d ) {
			$st = $d . '/state.json';
			if ( ! file_exists( $st ) || filemtime( $st ) < time() - 2 * DAY_IN_SECONDS ) {
				self::rrmdir( $d );
			}
		}
	}
}
