<?php
/**
 * Search & replace that is safe for serialized PHP data, JSON and URL-encoded text.
 *
 * Serialized strings are rewritten with a byte-level parser instead of unserialize(),
 * so objects of classes that are not loaded (or are hostile) are never instantiated,
 * string lengths are always recomputed, and data inside nested serialized strings is
 * handled too.
 *
 * @package VinayPN_Migration
 */

defined( 'ABSPATH' ) || exit;

class VPNM_Replace {

	/** @var array[] list of [search, replace] */
	private $pairs = array();

	/** @var string[] cheap needles: if none occurs, the value is returned untouched */
	private $needles = array();

	/** @var int */
	public $changed = 0;

	/** @var string|null */
	private $regex = null;

	/** @var array */
	private $map = array();

	/**
	 * @param array $pairs List of [search, replace]. Longest searches should come first.
	 */
	public function __construct( array $pairs ) {
		foreach ( $pairs as $p ) {
			if ( '' === (string) $p[0] || $p[0] === $p[1] ) {
				continue;
			}
			$this->pairs[]   = array( (string) $p[0], (string) $p[1] );
			$this->needles[] = (string) $p[0];
		}
		usort(
			$this->pairs,
			function ( $a, $b ) {
				return strlen( $b[0] ) - strlen( $a[0] );
			}
		);
	}

	public function has_pairs() {
		return ! empty( $this->pairs );
	}

	/**
	 * Replace in any value. Strings that are serialized are parsed and rebuilt.
	 */
	public function run( $value ) {
		if ( ! is_string( $value ) || '' === $value || ! $this->contains_needle( $value ) ) {
			return $value;
		}
		$out = $this->replace_string( $value );
		if ( $out !== $value ) {
			++$this->changed;
		}
		return $out;
	}

	private function contains_needle( $s ) {
		foreach ( $this->needles as $n ) {
			if ( false !== strpos( $s, $n ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Replace inside a string, recursing into serialized data.
	 */
	private function replace_string( $s ) {
		if ( self::looks_serialized( $s ) ) {
			$pos = 0;
			$out = $this->parse_value( $s, $pos );
			if ( null !== $out && strlen( $s ) === $pos ) {
				return $out;
			}
			// Not valid serialized data after all: fall through to plain replacement.
		}
		return $this->plain( $s );
	}

	/**
	 * Plain replacement in ONE pass (so a replacement that contains its own search text,
	 * e.g. "//site.com" -> "//site.com/blog", is never replaced twice), with a boundary rule:
	 * a match ending in a letter/digit must not be followed by another host or path character
	 * ("//old.com" must not match inside "//old.company.com").
	 */
	private function plain( $s ) {
		if ( null === $this->regex ) {
			$alts = array();
			foreach ( $this->pairs as $p ) {
				$q      = preg_quote( $p[0], '~' );
				$alts[] = ctype_alnum( substr( $p[0], -1 ) ) ? $q . '(?![A-Za-z0-9\-_]|\.[A-Za-z0-9])' : $q;
				$this->map[ $p[0] ] = $p[1];
			}
			$this->regex = '~' . implode( '|', $alts ) . '~';
		}
		$map = $this->map;
		$out = preg_replace_callback(
			$this->regex,
			function ( $m ) use ( $map ) {
				return $map[ $m[0] ];
			},
			$s
		);
		return null === $out ? $s : $out;
	}

	public static function looks_serialized( $s ) {
		$s = trim( $s );
		if ( strlen( $s ) < 4 || ':' !== $s[1] ) {
			return 'N;' === $s;
		}
		$end = substr( $s, -1 );
		return ( ';' === $end || '}' === $end ) && false !== strpos( 'aOsbidCNE', $s[0] );
	}

	/**
	 * Parse one serialized value starting at $pos and return its rewritten form.
	 * Returns null if the data is not valid serialized PHP.
	 */
	private function parse_value( $s, &$pos ) {
		$len = strlen( $s );
		if ( $pos >= $len ) {
			return null;
		}
		$t = $s[ $pos ];
		switch ( $t ) {
			case 'N':
				if ( substr( $s, $pos, 2 ) !== 'N;' ) {
					return null;
				}
				$pos += 2;
				return 'N;';
			case 'b':
			case 'i':
			case 'd':
			case 'r':
			case 'R':
				$end = strpos( $s, ';', $pos );
				if ( false === $end || ':' !== $s[ $pos + 1 ] ) {
					return null;
				}
				$tok = substr( $s, $pos, $end - $pos + 1 );
				$pos = $end + 1;
				return $tok;
			case 's':
			case 'E':
				// s:<len>:"<bytes>";
				$c1 = strpos( $s, ':', $pos + 2 );
				if ( false === $c1 || ':' !== $s[ $pos + 1 ] ) {
					return null;
				}
				$n = substr( $s, $pos + 2, $c1 - $pos - 2 );
				if ( ! ctype_digit( $n ) ) {
					return null;
				}
				$n     = (int) $n;
				$start = $c1 + 2;
				if ( '"' !== ( $s[ $c1 + 1 ] ?? '' ) || $start + $n + 2 > $len || substr( $s, $start + $n, 2 ) !== '";' ) {
					return null;
				}
				$str = substr( $s, $start, $n );
				$pos = $start + $n + 2;
				if ( 'E' === $t ) {
					return 'E:' . $n . ':"' . $str . '";';
				}
				$new = $this->contains_needle( $str ) ? $this->replace_string( $str ) : $str;
				return 's:' . strlen( $new ) . ':"' . $new . '";';
			case 'a':
				// a:<count>:{ key value ... }
				$c1 = strpos( $s, ':', $pos + 2 );
				if ( false === $c1 ) {
					return null;
				}
				$n = substr( $s, $pos + 2, $c1 - $pos - 2 );
				if ( ! ctype_digit( $n ) || '{' !== ( $s[ $c1 + 1 ] ?? '' ) ) {
					return null;
				}
				$pos = $c1 + 2;
				$out = 'a:' . $n . ':{';
				for ( $i = 0; $i < 2 * (int) $n; $i++ ) {
					$v = $this->parse_value( $s, $pos );
					if ( null === $v ) {
						return null;
					}
					$out .= $v;
				}
				if ( '}' !== ( $s[ $pos ] ?? '' ) ) {
					return null;
				}
				++$pos;
				return $out . '}';
			case 'O':
				// O:<len>:"<class>":<count>:{ ... }
				$c1 = strpos( $s, ':', $pos + 2 );
				if ( false === $c1 ) {
					return null;
				}
				$cl = (int) substr( $s, $pos + 2, $c1 - $pos - 2 );
				$cn = substr( $s, $c1 + 2, $cl );
				$p2 = $c1 + 2 + $cl;
				if ( substr( $s, $p2, 2 ) !== '":' ) {
					return null;
				}
				$c2 = strpos( $s, ':', $p2 + 2 );
				if ( false === $c2 ) {
					return null;
				}
				$n = substr( $s, $p2 + 2, $c2 - $p2 - 2 );
				if ( ! ctype_digit( $n ) || '{' !== ( $s[ $c2 + 1 ] ?? '' ) ) {
					return null;
				}
				$pos = $c2 + 2;
				$out = 'O:' . $cl . ':"' . $cn . '":' . $n . ':{';
				for ( $i = 0; $i < 2 * (int) $n; $i++ ) {
					$v = $this->parse_value( $s, $pos );
					if ( null === $v ) {
						return null;
					}
					$out .= $v;
				}
				if ( '}' !== ( $s[ $pos ] ?? '' ) ) {
					return null;
				}
				++$pos;
				return $out . '}';
			case 'C':
				// C:<len>:"<class>":<datalen>:{<data>} -- custom serialization, data kept byte-exact.
				$c1 = strpos( $s, ':', $pos + 2 );
				if ( false === $c1 ) {
					return null;
				}
				$cl = (int) substr( $s, $pos + 2, $c1 - $pos - 2 );
				$p2 = $c1 + 2 + $cl;
				$c2 = strpos( $s, ':', $p2 + 2 );
				if ( false === $c2 ) {
					return null;
				}
				$dl  = (int) substr( $s, $p2 + 2, $c2 - $p2 - 2 );
				$end = $c2 + 2 + $dl;
				if ( '}' !== ( $s[ $end ] ?? '' ) ) {
					return null;
				}
				$tok = substr( $s, $pos, $end - $pos + 1 );
				$pos = $end + 1;
				return $tok;
		}
		return null;
	}

	/**
	 * Build the replacement pairs for moving a site from one address/path to another.
	 *
	 * Covers: http/https, www/non-www, protocol-relative, JSON-escaped (\/), URL-encoded,
	 * subfolder <-> subdomain <-> main domain, and the server path.
	 *
	 * @param array $from ['home'=>, 'siteurl'=>, 'path'=>, 'uploads_url'=>]
	 * @param array $to   same keys for the destination.
	 * @return array[]
	 */
	public static function build_pairs( array $from, array $to ) {
		$pairs = array();
		$urls  = array( array( $from['home'], $to['home'] ) );
		if ( ! empty( $from['siteurl'] ) && $from['siteurl'] !== $from['home'] ) {
			$urls[] = array( $from['siteurl'], ! empty( $to['siteurl'] ) ? $to['siteurl'] : $to['home'] );
		}
		if ( ! empty( $from['uploads_url'] ) && ! empty( $to['uploads_url'] ) ) {
			$urls[] = array( $from['uploads_url'], $to['uploads_url'] );
		}
		$to_https = 0 === strpos( $to['home'], 'https://' );

		foreach ( $urls as $u ) {
			$old = untrailingslashit( preg_replace( '~^https?:~i', '', $u[0] ) ); // //old.com/blog
			$new = untrailingslashit( preg_replace( '~^https?:~i', '', $u[1] ) ); // //new.com
			$scheme_new = $to_https ? 'https:' : 'http:';

			$hosts = array( $old );
			$host  = wp_parse_url( 'http:' . $old, PHP_URL_HOST );
			if ( $host ) {
				$alt     = ( 0 === strpos( $host, 'www.' ) ) ? substr( $host, 4 ) : 'www.' . $host;
				$hosts[] = str_replace( '//' . $host, '//' . $alt, $old );
			}
			foreach ( $hosts as $h ) {
				foreach ( array( 'http:', 'https:' ) as $sch ) {
					$pairs[] = array( $sch . $h, $scheme_new . $new );
					$pairs[] = array( str_replace( '/', '\\/', $sch . $h ), str_replace( '/', '\\/', $scheme_new . $new ) );
					$pairs[] = array( rawurlencode( $sch . $h ), rawurlencode( $scheme_new . $new ) );
				}
				$pairs[] = array( $h, $new ); // Protocol-relative "//old.com".
				$pairs[] = array( str_replace( '/', '\\/', $h ), str_replace( '/', '\\/', $new ) );
				$pairs[] = array( rawurlencode( $h ), rawurlencode( $new ) );
			}
		}

		if ( ! empty( $from['path'] ) && ! empty( $to['path'] ) && untrailingslashit( $from['path'] ) !== untrailingslashit( $to['path'] ) ) {
			$op      = untrailingslashit( wp_normalize_path( $from['path'] ) );
			$np      = untrailingslashit( wp_normalize_path( $to['path'] ) );
			$pairs[] = array( $op, $np );
			$pairs[] = array( str_replace( '/', '\\/', $op ), str_replace( '/', '\\/', $np ) );
		}

		// Remove no-ops and duplicates.
		$seen = array();
		$out  = array();
		foreach ( $pairs as $p ) {
			if ( $p[0] === $p[1] || isset( $seen[ $p[0] ] ) ) {
				continue;
			}
			$seen[ $p[0] ] = true;
			$out[]         = $p;
		}
		return $out;
	}
}
