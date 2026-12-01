<?php
/**
 * Prepared query execution boundary
 *
 * Every insight query — AI-generated, Library, history replay or a client
 * refresh — runs through SILC_WIA_SQL_Validator::execute(). There is no other
 * public entry point and no raw-SQL fallback: a caller cannot accidentally
 * execute an unvalidated string, because a string is no longer an accepted
 * argument.
 *
 * The order is fixed:
 *
 * 1. The query contract is normalized (shape, placeholder grammar, parameter
 *    types and ranges).
 * 2. The template structure is analyzed against the supported SQL subset and
 *    every table reference is authorized (SILC_WIA_SQL_Parser).
 * 3. Protected identifiers and protected parameter values are rejected.
 * 4. The row-limit parameter and all values are checked.
 * 5. $wpdb->prepare() binds the values. A failure here is an error, never a
 *    reason to run the template.
 * 6. Only the prepared statement reaches $wpdb->get_results().
 *
 * Because step 2 runs on the template and step 3 on the parameter list, the
 * WordPress placeholder-escape tokens inside a prepared string are never
 * analyzed or mutated — the string passed to the database is exactly what
 * prepare() returned.
 *
 * @package SILC_WooInsight_AI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once SILC_WIA_PATH . 'includes/class-query-contract.php';
require_once SILC_WIA_PATH . 'includes/class-sql-parser.php';

/**
 * SQL validator/executor class.
 */
class SILC_WIA_SQL_Validator {

	/**
	 * Maximum rows returned to the dashboard.
	 */
	const MAX_ROWS = 200;

	/**
	 * Identifiers that may never appear in a query template.
	 *
	 * Password hashes, activation keys and application-password/session
	 * material are removed from the schema the AI sees, so no legitimate
	 * analytics query names them. Parameters are checked against the same
	 * list by SILC_WIA_Query_Contract.
	 */
	const PROTECTED_IDENTIFIERS = array(
		'user_pass',
		'user_activation_key',
		'post_password',
		'session_tokens',
		'_application_passwords',
	);

	/**
	 * Validate and execute one query object.
	 *
	 * This is the only execution boundary. Rejected input never reaches
	 * $wpdb->get_results().
	 *
	 * @param array $query Query object: version, template and params.
	 * @return array{success: bool, data: array|null, rows: int, time_ms: float, error: string, error_code: string, query: array|null, sql_display: string}
	 */
	public static function execute( array $query ): array {
		global $wpdb;

		$contract = SILC_WIA_Query_Contract::normalize( $query );

		if ( ! $contract['valid'] ) {
			return self::failure( $contract['error'], 'QUERY_INVALID' );
		}

		$query = $contract['query'];

		$analysis = SILC_WIA_SQL_Parser::analyze( $query['template'], self::get_allowed_tables() );

		if ( ! $analysis['valid'] ) {
			return self::failure( $analysis['error'], 'QUERY_INVALID' );
		}

		// Defense in depth: the contract and the tokenizer must agree on how
		// many values the template binds. A divergence means one of them
		// misread the template, so the statement is refused.
		if ( $analysis['placeholder_count'] !== count( $query['params'] ) ) {
			return self::failure(
				__( 'The query placeholders and parameters do not match.', 'siphon-store-analytics-for-woocommerce' ),
				'QUERY_INVALID'
			);
		}

		$protected = self::find_protected_identifier( $analysis['identifiers'] );

		if ( '' !== $protected ) {
			return self::failure(
				sprintf(
					/* translators: %s: protected column name */
					__( 'Query references a protected column: %s', 'siphon-store-analytics-for-woocommerce' ),
					$protected
				),
				'QUERY_INVALID'
			);
		}

		$limit = self::validate_limit( $analysis['limit_param'], $query['params'] );

		if ( ! $limit['valid'] ) {
			return self::failure( $limit['error'], 'QUERY_INVALID' );
		}

		// A value can select credential material without naming a protected
		// column: wp_usermeta.meta_key holds the session and application
		// password keys as *values*. Direct values are always checked; the
		// LIKE-pattern comparison only applies when the template filters on
		// meta_key, which is the one place such a key is a value.
		$checks_meta_key = in_array( 'meta_key', $analysis['identifiers'], true );

		foreach ( $query['params'] as $param ) {
			if ( ! is_string( $param ) ) {
				continue;
			}

			$is_protected = SILC_WIA_Query_Contract::is_protected_value( $param )
				|| ( $checks_meta_key && SILC_WIA_Query_Contract::is_protected_meta_key_pattern( $param ) );

			if ( $is_protected ) {
				return self::failure(
					__( 'Query filters on protected credential material.', 'siphon-store-analytics-for-woocommerce' ),
					'QUERY_INVALID'
				);
			}
		}

		$prepared = self::prepare( $query );

		if ( null === $prepared ) {
			return self::failure(
				__( 'The query could not be prepared for execution.', 'siphon-store-analytics-for-woocommerce' ),
				'QUERY_PREPARE_FAILED'
			);
		}

		$start = microtime( true );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Prepared in prepare(): the template was validated by SILC_WIA_SQL_Parser and every value bound with $wpdb->prepare().
		$results = $wpdb->get_results( $prepared, ARRAY_A );

		$time_ms = ( microtime( true ) - $start ) * 1000;

		if ( $wpdb->last_error ) {
			return array(
				'success'     => false,
				'data'        => null,
				'rows'        => 0,
				'time_ms'     => round( $time_ms, 2 ),
				'error'       => $wpdb->last_error,
				'error_code'  => 'QUERY_DB_ERROR',
				'query'       => $query,
				'sql_display' => SILC_WIA_Query_Contract::display_sql( $query ),
			);
		}

		if ( ! is_array( $results ) ) {
			$results = array();
		}

		// Safety net: the LIMIT placeholder is already bounded to MAX_ROWS, but
		// a statement whose limit the database ignored must not grow the
		// payload or the renderer's work.
		if ( count( $results ) > self::MAX_ROWS ) {
			$results = array_slice( $results, 0, self::MAX_ROWS );
		}

		$results = self::round_data_values( $results );

		return array(
			'success'     => true,
			'data'        => $results,
			'rows'        => count( $results ),
			'time_ms'     => round( $time_ms, 2 ),
			'error'       => '',
			'error_code'  => '',
			'query'       => $query,
			'sql_display' => SILC_WIA_Query_Contract::display_sql( $query ),
		);
	}

	/**
	 * Bind the template's placeholders to its values.
	 *
	 * Any failure — a thrown error, a non-string result or an empty result —
	 * is reported to the caller. The template is never executed instead.
	 *
	 * @param array $query Normalized query object.
	 * @return string|null Prepared statement, or null on failure.
	 */
	private static function prepare( array $query ): ?string {
		global $wpdb;

		$params = $query['params'];

		if ( empty( $params ) ) {
			return null;
		}

		try {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Template validated and parameters bound through $wpdb->prepare().
			$prepared = $wpdb->prepare( $query['template'], $params );
		} catch ( Throwable $exception ) {
			return null;
		}

		if ( ! is_string( $prepared ) || '' === trim( $prepared ) ) {
			return null;
		}

		return $prepared;
	}

	/**
	 * Check the row-limit parameter.
	 *
	 * @param int|null $index  Placeholder ordinal used by the LIMIT.
	 * @param array    $params Ordered parameters.
	 * @return array{valid: bool, error: string}
	 */
	private static function validate_limit( $index, array $params ): array {
		if ( ! is_int( $index ) || ! array_key_exists( $index, $params ) ) {
			return array(
				'valid' => false,
				'error' => sprintf(
					/* translators: %s: SQL example of the required clause */
					__( 'The query must end with a top-level "%s" clause.', 'siphon-store-analytics-for-woocommerce' ),
					'LIMIT %d'
				),
			);
		}

		$limit = $params[ $index ];

		if ( ! is_int( $limit ) || $limit < 1 || $limit > self::MAX_ROWS ) {
			return array(
				'valid' => false,
				'error' => sprintf(
					/* translators: %d: maximum number of rows */
					__( 'The row limit must be an integer between 1 and %d.', 'siphon-store-analytics-for-woocommerce' ),
					self::MAX_ROWS
				),
			);
		}

		return array(
			'valid' => true,
			'error' => '',
		);
	}

	/**
	 * Find a protected identifier among the template's tokens.
	 *
	 * The parser reports words and quoted identifiers only (never literals or
	 * comments, which it rejects), so this is an exact token comparison rather
	 * than a substring scan.
	 *
	 * @param array $identifiers Lower-case identifiers from the parser.
	 * @return string The protected identifier found, or ''.
	 */
	private static function find_protected_identifier( array $identifiers ): string {
		foreach ( self::PROTECTED_IDENTIFIERS as $protected ) {
			if ( in_array( $protected, $identifiers, true ) ) {
				return $protected;
			}
		}

		return '';
	}

	/**
	 * Fully prefixed tables the active store may be read from.
	 *
	 * The list comes from the schema class, so it follows the active order
	 * storage backend (HPOS vs. legacy posts) and never contains WordPress
	 * tables such as options.
	 *
	 * @return array<int, string>
	 */
	private static function get_allowed_tables(): array {
		global $wpdb;

		if ( ! class_exists( 'SILC_WIA_Woo_Schema' ) ) {
			$schema_file = defined( 'SILC_WIA_PATH' )
				? SILC_WIA_PATH . 'includes/class-woo-schema.php'
				: __DIR__ . '/class-woo-schema.php';

			if ( file_exists( $schema_file ) ) {
				require_once $schema_file;
			}
		}

		if ( ! class_exists( 'SILC_WIA_Woo_Schema' ) ) {
			// Fail closed: without the allowlist no table can be authorized.
			return array();
		}

		$allowed = array();

		foreach ( SILC_WIA_Woo_Schema::get_active_table_names() as $table ) {
			$allowed[] = $wpdb->prefix . $table;
		}

		return $allowed;
	}

	/**
	 * Build a rejection result.
	 *
	 * @param string $error      User-facing error.
	 * @param string $error_code Machine-readable category.
	 * @return array
	 */
	private static function failure( string $error, string $error_code ): array {
		return array(
			'success'     => false,
			'data'        => null,
			'rows'        => 0,
			'time_ms'     => 0.0,
			'error'       => $error,
			'error_code'  => $error_code,
			'query'       => null,
			'sql_display' => '',
		);
	}

	/**
	 * Round all float/decimal values in a result set to 2 decimal places.
	 *
	 * Detects values that have a decimal component and rounds them,
	 * while leaving integer values (IDs, counts) untouched.
	 *
	 * @param array $data The result rows to process.
	 * @return array Processed rows with rounded floats.
	 */
	private static function round_data_values( array $data ): array {
		foreach ( $data as &$row ) {
			foreach ( $row as &$value ) {
				if ( is_numeric( $value ) && false !== strpos( (string) $value, '.' ) ) {
					$value = round( (float) $value, 2 );
				}
			}
			unset( $value );
		}
		unset( $row );
		return $data;
	}
}
