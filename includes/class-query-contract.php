<?php
/**
 * Prepared query contract
 *
 * An executable insight query is a versioned, parameterized object rather than
 * a SQL string:
 *
 *     { "version": 1, "template": "SELECT ... WHERE status = %s LIMIT %d",
 *       "params": [ "wc-completed", 50 ] }
 *
 * This class validates the *contract* only: the shape of the object, the
 * placeholder grammar and the parameter types. It never decides whether the
 * SQL structure is safe — that is SILC_WIA_SQL_Parser's job — and it never
 * executes anything. A contract that validates here is still untrusted input
 * for the parser and for SILC_WIA_SQL_Validator.
 *
 * @package SILC_WooInsight_AI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Query contract class.
 */
class SILC_WIA_Query_Contract {

	/**
	 * Contract version carried in every executable query object.
	 *
	 * Versioned independently of SILC_WIA_Storage::STORAGE_VERSION: the two
	 * change for different reasons (query format vs. stored history layout).
	 */
	const VERSION = 1;

	/**
	 * Hard ceiling on placeholders in one template.
	 */
	const MAX_PARAMS = 100;

	/**
	 * Hard ceiling on the template length, in bytes.
	 */
	const MAX_TEMPLATE_LENGTH = 5000;

	/**
	 * Hard ceiling on a single string parameter, in bytes.
	 */
	const MAX_STRING_LENGTH = 1000;

	/**
	 * Smallest and largest integer accepted for %d.
	 *
	 * The range is a signed 32-bit integer: wide enough for every ID, day
	 * offset or row limit the dashboard needs, narrow enough that a value can
	 * never overflow a MySQL integer column or an internal counter.
	 */
	const MIN_INT = -2147483648;
	const MAX_INT = 2147483647;

	/**
	 * Meta keys and column names that must never be referenced as a value.
	 *
	 * They are stripped from the schema the AI sees, so a query that names one
	 * can only come from a crafted request or a hallucination. This list is
	 * the parameter-value counterpart of the identifier check in
	 * SILC_WIA_SQL_Validator: moving a value into a parameter must not create
	 * a way around that restriction.
	 */
	const PROTECTED_VALUES = array(
		'user_pass',
		'user_activation_key',
		'post_password',
		'session_tokens',
		'_application_passwords',
	);

	/**
	 * Normalize and validate a raw query object.
	 *
	 * @param mixed $raw Decoded query value (from JSON, storage or the AI).
	 * @return array{valid: bool, query: array|null, error: string} Normalized
	 *         query on success; a user-facing error otherwise.
	 */
	public static function normalize( $raw ): array {
		if ( ! is_array( $raw ) ) {
			return self::invalid( __( 'The query object is missing.', 'siphon-store-analytics-for-woocommerce' ) );
		}

		$version = $raw['version'] ?? null;

		if ( ! is_int( $version ) || self::VERSION !== $version ) {
			return self::invalid(
				sprintf(
					/* translators: %d: supported query contract version */
					__( 'Unsupported query version. This plugin expects version %d.', 'siphon-store-analytics-for-woocommerce' ),
					self::VERSION
				)
			);
		}

		$template = $raw['template'] ?? null;

		if ( ! is_string( $template ) ) {
			return self::invalid( __( 'The query template must be a string.', 'siphon-store-analytics-for-woocommerce' ) );
		}

		$template = trim( $template );

		if ( '' === $template ) {
			return self::invalid( __( 'The query template is empty.', 'siphon-store-analytics-for-woocommerce' ) );
		}

		if ( strlen( $template ) > self::MAX_TEMPLATE_LENGTH ) {
			return self::invalid( __( 'The query template is too long.', 'siphon-store-analytics-for-woocommerce' ) );
		}

		$params = $raw['params'] ?? null;

		if ( ! is_array( $params ) || ! self::is_list( $params ) ) {
			return self::invalid( __( 'The query parameters must be a flat array.', 'siphon-store-analytics-for-woocommerce' ) );
		}

		$parsed = self::parse_placeholders( $template );

		if ( ! $parsed['valid'] ) {
			return self::invalid( $parsed['error'] );
		}

		$placeholders = $parsed['placeholders'];

		if ( count( $placeholders ) !== count( $params ) ) {
			return self::invalid(
				sprintf(
					/* translators: 1: number of placeholders, 2: number of parameters */
					__( 'The query has %1$d placeholders but %2$d parameters.', 'siphon-store-analytics-for-woocommerce' ),
					count( $placeholders ),
					count( $params )
				)
			);
		}

		$checked = self::validate_params( $placeholders, $params );

		if ( ! $checked['valid'] ) {
			return self::invalid( $checked['error'] );
		}

		return array(
			'valid' => true,
			'query' => array(
				'version'  => self::VERSION,
				'template' => $template,
				'params'   => $checked['params'],
			),
			'error' => '',
		);
	}

	/**
	 * Read the placeholder types in order.
	 *
	 * Only unnumbered %s and %d are supported, plus %% for a literal percent
	 * sign. Numbered, width/precision, quoted and any other specifier are
	 * rejected rather than handed to $wpdb->prepare(), whose formatting rules
	 * are looser than this contract.
	 *
	 * @param string $template Query template.
	 * @return array{valid: bool, placeholders: array<int, string>, error: string}
	 */
	public static function parse_placeholders( string $template ): array {
		$placeholders = array();
		$length       = strlen( $template );

		for ( $i = 0; $i < $length; $i++ ) {
			if ( '%' !== $template[ $i ] ) {
				continue;
			}

			$next = ( $i + 1 ) < $length ? $template[ $i + 1 ] : '';

			if ( '%' === $next ) {
				$i++;
				continue;
			}

			if ( 's' === $next || 'd' === $next ) {
				$placeholders[] = $next;
				$i++;

				if ( count( $placeholders ) > self::MAX_PARAMS ) {
					return array(
						'valid'        => false,
						'placeholders' => array(),
						'error'        => sprintf(
							/* translators: %d: maximum number of parameters */
							__( 'The query has too many parameters (maximum %d).', 'siphon-store-analytics-for-woocommerce' ),
							self::MAX_PARAMS
						),
					);
				}

				continue;
			}

			return array(
				'valid'        => false,
				'placeholders' => array(),
				'error'        => sprintf(
					/* translators: 1: the unsupported placeholder specifier, 2: literal %s, 3: literal %d */
					__( 'Unsupported placeholder "%1$s". Only %2$s, %3$s and a literal percent sign are allowed.', 'siphon-store-analytics-for-woocommerce' ),
					'' === $next ? ' ' : $next,
					'%s',
					'%d'
				),
			);
		}

		return array(
			'valid'        => true,
			'placeholders' => $placeholders,
			'error'        => '',
		);
	}

	/**
	 * Check every parameter against its placeholder.
	 *
	 * Types are never coerced: a numeric string for %d, a float, a boolean, a
	 * null or an array is rejected so the executed statement always has the
	 * representation the validator reasoned about.
	 *
	 * @param array $placeholders Placeholder types ('s' or 'd'), in order.
	 * @param array $params       Ordered parameter values.
	 * @return array{valid: bool, params: array, error: string}
	 */
	public static function validate_params( array $placeholders, array $params ): array {
		$clean = array();

		foreach ( $placeholders as $index => $type ) {
			$value = $params[ $index ] ?? null;
			$human = $index + 1;

			if ( 's' === $type ) {
				if ( ! is_string( $value ) ) {
					return self::invalid_params(
						sprintf(
							/* translators: %d: parameter position */
							__( 'Parameter %d must be a string.', 'siphon-store-analytics-for-woocommerce' ),
							$human
						)
					);
				}

				if ( strlen( $value ) > self::MAX_STRING_LENGTH ) {
					return self::invalid_params(
						sprintf(
							/* translators: 1: parameter position, 2: maximum length */
							__( 'Parameter %1$d is longer than the %2$d byte limit.', 'siphon-store-analytics-for-woocommerce' ),
							$human,
							self::MAX_STRING_LENGTH
						)
					);
				}

				if ( false !== strpos( $value, "\0" ) ) {
					return self::invalid_params(
						sprintf(
							/* translators: %d: parameter position */
							__( 'Parameter %d contains a null byte.', 'siphon-store-analytics-for-woocommerce' ),
							$human
						)
					);
				}

				$clean[] = $value;
				continue;
			}

			if ( ! is_int( $value ) ) {
				return self::invalid_params(
					sprintf(
						/* translators: %d: parameter position */
						__( 'Parameter %d must be an integer.', 'siphon-store-analytics-for-woocommerce' ),
						$human
					)
				);
			}

			if ( $value < self::MIN_INT || $value > self::MAX_INT ) {
				return self::invalid_params(
					sprintf(
						/* translators: %d: parameter position */
						__( 'Parameter %d is out of the supported integer range.', 'siphon-store-analytics-for-woocommerce' ),
						$human
					)
				);
			}

			$clean[] = $value;
		}

		return array(
			'valid'  => true,
			'params' => $clean,
			'error'  => '',
		);
	}

	/**
	 * Whether a string parameter names protected credential material.
	 *
	 * This is the exact comparison: a parameter equal to a protected column or
	 * meta key. It never coerces, so no case or whitespace variation slips
	 * through.
	 *
	 * @param string $value Parameter value.
	 * @return bool
	 */
	public static function is_protected_value( string $value ): bool {
		return in_array( strtolower( trim( $value ) ), self::PROTECTED_VALUES, true );
	}

	/**
	 * Whether a parameter selects a protected meta key through a LIKE pattern.
	 *
	 * A pattern reaches the same rows as a literal key without spelling it
	 * out: `meta_key LIKE '%session%'` selects the session-token row whose key
	 * is `session_tokens`. The value is compared as a LIKE pattern against
	 * each protected key, so a pattern that matches one exactly is refused.
	 *
	 * Only the caller can decide whether the template filters on `meta_key`;
	 * that is where a credential key name is a value. Applied to every string
	 * parameter, this comparison would also reject an innocent title search
	 * such as `LIKE '%pass%'`.
	 *
	 * Matching is an iterative LIKE comparison rather than a regular
	 * expression, so a value full of wildcards cannot become a backtracking
	 * load.
	 *
	 * @param string $value Parameter value.
	 * @return bool
	 */
	public static function is_protected_meta_key_pattern( string $value ): bool {
		$normalized = strtolower( trim( $value ) );

		// A value made only of wildcards selects every key, which is not an
		// attempt to name credential material.
		if ( '' === $normalized || ! preg_match( '/[^%_]/', $normalized ) ) {
			return false;
		}

		foreach ( self::PROTECTED_VALUES as $protected ) {
			if ( self::like_matches( $normalized, $protected ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Compare a LIKE pattern against a literal string.
	 *
	 * Implements the two-character LIKE grammar used by the query contract:
	 * '%' matches any run of characters, '_' matches exactly one. The scan is
	 * iterative with a single backtrack point, so its cost stays linear in the
	 * pattern and subject length.
	 *
	 * @param string $pattern LIKE pattern (already lower-cased).
	 * @param string $subject Literal to compare against.
	 * @return bool
	 */
	private static function like_matches( string $pattern, string $subject ): bool {
		$p_len = strlen( $pattern );
		$s_len = strlen( $subject );
		$p     = 0;
		$s     = 0;
		$star  = -1;
		$mark  = 0;

		while ( $s < $s_len ) {
			if ( $p < $p_len && '%' !== $pattern[ $p ] && ( '_' === $pattern[ $p ] || $pattern[ $p ] === $subject[ $s ] ) ) {
				$p++;
				$s++;
				continue;
			}

			if ( $p < $p_len && '%' === $pattern[ $p ] ) {
				$star = $p;
				$p++;
				$mark = $s;
				continue;
			}

			if ( $star < 0 ) {
				return false;
			}

			$p = $star + 1;
			$s = ++$mark;
		}

		while ( $p < $p_len && '%' === $pattern[ $p ] ) {
			$p++;
		}

		return $p === $p_len;
	}

	/**
	 * Build the SQL shown to the user.
	 *
	 * The result is presentation only: it is never executed, never stored as
	 * the executable query and never parsed back into parameters. Values are
	 * quoted as they would appear in a statement so the panel stays readable.
	 *
	 * @param array $query Normalized query object.
	 * @return string
	 */
	public static function display_sql( array $query ): string {
		$template = isset( $query['template'] ) && is_string( $query['template'] ) ? $query['template'] : '';
		$params   = isset( $query['params'] ) && is_array( $query['params'] ) ? array_values( $query['params'] ) : array();
		$output   = '';
		$index    = 0;
		$length   = strlen( $template );

		for ( $i = 0; $i < $length; $i++ ) {
			if ( '%' !== $template[ $i ] ) {
				$output .= $template[ $i ];
				continue;
			}

			$next = ( $i + 1 ) < $length ? $template[ $i + 1 ] : '';

			if ( '%' === $next ) {
				$output .= '%';
				$i++;
				continue;
			}

			if ( ( 's' === $next || 'd' === $next ) && array_key_exists( $index, $params ) ) {
				$value = $params[ $index ];

				if ( 's' === $next ) {
					$output .= "'" . str_replace( array( '\\', "'" ), array( '\\\\', "''" ), (string) $value ) . "'";
				} else {
					$output .= (string) (int) $value;
				}

				$index++;
				$i++;
				continue;
			}

			$output .= '%';
		}

		return $output;
	}

	/**
	 * Whether an array is a JSON-style list (keys 0..n-1).
	 *
	 * @param array $value Array to test.
	 * @return bool
	 */
	private static function is_list( array $value ): bool {
		$expected = 0;

		foreach ( $value as $key => $unused ) {
			if ( $key !== $expected ) {
				return false;
			}

			$expected++;
		}

		return true;
	}

	/**
	 * Invalid-contract result.
	 *
	 * @param string $error User-facing error.
	 * @return array{valid: bool, query: null, error: string}
	 */
	private static function invalid( string $error ): array {
		return array(
			'valid' => false,
			'query' => null,
			'error' => $error,
		);
	}

	/**
	 * Invalid-parameter result.
	 *
	 * @param string $error User-facing error.
	 * @return array{valid: bool, params: array, error: string}
	 */
	private static function invalid_params( string $error ): array {
		return array(
			'valid'  => false,
			'params' => array(),
			'error'  => $error,
		);
	}
}
