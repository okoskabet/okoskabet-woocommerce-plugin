<?php
/**
 * ClientHeadersTest: every call to Økoskabet says which versions the shop runs.
 *
 * Two halves. `oko_client_headers()` in a shop with no WooCommerce loaded at
 * all, which the wpunit suite cannot stage: there WooCommerce is always
 * there. And a scan of the plugin's own source for any place that makes an
 * HTTP call itself instead of going through `oko_api_request()` — the one
 * place the headers are added. A call written past it would quietly send no
 * versions, and nothing in the shop would say so.
 *
 * What goes on the wire, call site by call site, is wpunit's
 * ClientHeadersTest.
 *
 * @package okoskabet_woocommerce_plugin
 */

// phpcs:disable

if ( ! defined( 'O_VERSION' ) ) {
	define( 'O_VERSION', '9.8.7' );
}

/** @var string What get_bloginfo('version') answers here. */
$GLOBALS['oko_test_wp_version'] = '6.9';

if ( ! function_exists( 'get_bloginfo' ) ) {
	function get_bloginfo( $show = '', $filter = 'raw' ) {
		return $show === 'version' ? $GLOBALS['oko_test_wp_version'] : '';
	}
}

require_once dirname( __DIR__, 2 ) . '/functions/client-headers.php';

/**
 * Every place in the plugin's own PHP that makes an HTTP call itself.
 *
 * Read as tokens rather than with a pattern, so a call is told from a comment
 * or a string that names the function, and each is paired with the function
 * it is written in.
 *
 * @return array<int,array{file:string,line:int,call:string,in:string}>
 */
function oko_client_headers_raw_http_calls(): array {
	$direct = array(
		'wp_remote_get', 'wp_remote_post', 'wp_remote_head', 'wp_remote_request',
		'wp_safe_remote_get', 'wp_safe_remote_post', 'wp_safe_remote_head', 'wp_safe_remote_request',
		'_wp_http_get_object', 'download_url', 'curl_init', 'fsockopen',
	);

	$root  = dirname( __DIR__, 2 );
	$files = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ) );
	$found = array();

	foreach ( $files as $file ) {
		$relative = substr( $file->getPathname(), strlen( $root ) + 1 );
		if ( $file->getExtension() !== 'php' || preg_match( '#^(vendor|node_modules|tests)/#', $relative ) ) {
			continue;
		}

		$tokens = array_values( array_filter(
			token_get_all( (string) file_get_contents( $file->getPathname() ) ),
			static function ( $token ): bool {
				return ! is_array( $token ) || ! in_array( $token[0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true );
			}
		) );

		$depth   = 0;
		$open    = array(); // [name, depth] of each named function we are inside.
		$pending = null;    // A named function whose body has not opened yet.

		foreach ( $tokens as $i => $token ) {
			if ( ! is_array( $token ) ) {
				if ( $token === '{' ) {
					$depth++;
					if ( $pending !== null ) {
						$open[]  = array( $pending, $depth );
						$pending = null;
					}
				} elseif ( $token === '}' ) {
					if ( $open !== array() && end( $open )[1] === $depth ) {
						array_pop( $open );
					}
					$depth--;
				} elseif ( $token === ';' ) {
					$pending = null; // An abstract or interface method: no body.
				}
				continue;
			}

			if ( in_array( $token[0], array( T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES ), true ) ) {
				$depth++; // `{$…}` in a string, closed by a plain `}`.
				continue;
			}

			$previous = $tokens[ $i - 1 ] ?? null;
			if ( $token[0] === T_STRING && is_array( $previous ) && $previous[0] === T_FUNCTION ) {
				$pending = $token[1];
				continue;
			}

			$name = strtolower( ltrim( $token[1], '\\' ) );
			if ( ! in_array( $token[0], array( T_STRING, T_NAME_FULLY_QUALIFIED ), true ) ) {
				continue;
			}
			$next        = $tokens[ $i + 1 ] ?? null;
			$is_a_call   = $next === '(' && in_array( $name, $direct, true )
				&& ! ( is_array( $previous ) && in_array( $previous[0], array( T_OBJECT_OPERATOR, T_DOUBLE_COLON, T_NULLSAFE_OBJECT_OPERATOR ), true ) );
			$is_new_http = $name === 'wp_http' && is_array( $previous ) && $previous[0] === T_NEW;

			if ( $is_a_call || $is_new_http ) {
				$found[] = array(
					'file' => $relative,
					'line' => $token[2],
					'call' => $name,
					'in'   => $open === array() ? '' : end( $open )[0],
				);
			}
		}
	}

	return $found;
}

describe( 'the versions a shop runs, told to Økoskabet' );

it( 'leaves WooCommerce out of a shop where it is not loaded', function () {
	$GLOBALS['oko_test_wp_version'] = '6.9';

	assert_same(
		array(
			'X-Okoskabet-Plugin-Version'    => O_VERSION,
			'X-Okoskabet-WordPress-Version' => '6.9',
		),
		oko_client_headers()
	);
} );

it( 'leaves out a version that cannot be told rather than send it empty', function () {
	$GLOBALS['oko_test_wp_version'] = '';

	assert_same( array( 'X-Okoskabet-Plugin-Version' => O_VERSION ), oko_client_headers() );
} );

it( 'makes every HTTP call in the plugin through oko_api_request()', function () {
	$calls = oko_client_headers_raw_http_calls();

	$elsewhere = array_filter( $calls, static function ( array $call ): bool {
		return $call['in'] !== 'oko_api_request';
	} );
	if ( $elsewhere !== array() ) {
		fail( "call Økoskabet through oko_api_request(), which adds the key and oko_client_headers():\n         " . implode( "\n         ", array_map( static function ( array $call ): string {
			return sprintf( '%s:%d %s() in %s', $call['file'], $call['line'], $call['call'], $call['in'] === '' ? 'the file itself' : $call['in'] . '()' );
		}, $elsewhere ) ) );
	}

	// And the scan finds the one it should: a scan that finds nothing at all
	// would pass this test without having looked.
	assert_same( 1, count( $calls ), 'calls found, all in oko_api_request()' );
} );
