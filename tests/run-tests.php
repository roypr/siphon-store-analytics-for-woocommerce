<?php
/**
 * Standalone test harness for the prepared-query boundary.
 *
 * No WordPress, no database and no PHPUnit: WordPress functions are stubbed
 * below, and $wpdb is a recording fake whose prepare() mirrors the escaping
 * behaviour the validator relies on. That is enough to prove the security
 * properties this change is about:
 *
 *   - the reviewer's comma-join and SELECT * exploits are rejected before any
 *     statement reaches get_results();
 *   - rejected input never reaches prepare() either;
 *   - the accepted contract (placeholder grammar, parameter types, row limit)
 *     behaves as documented;
 *   - all 30 Library items stay inside the supported subset.
 *
 * Run: php tests/run-tests.php
 *
 * @package SILC_WooInsight_AI
 */

// phpcs:disable

define( 'ABSPATH', __DIR__ . '/' );
define( 'ARRAY_A', 'ARRAY_A' );
define( 'SILC_WIA_PATH', dirname( __DIR__ ) . '/' );

/**
 * Translation stub.
 *
 * @param string $text Text.
 * @return string
 */
function __( $text ) {
	return $text;
}

/**
 * Translation stub.
 *
 * @param string $text Text.
 * @return string
 */
function esc_html__( $text ) {
	return $text;
}

/**
 * URL parser stub used by the provider-adapter tests.
 *
 * @param string $url       URL.
 * @param int    $component Requested component.
 * @return mixed
 */
function wp_parse_url( $url, $component = -1 ) {
	return parse_url( $url, $component );
}

/**
 * Filter stub used by the provider adapter.
 *
 * @param string $hook  Filter name.
 * @param mixed  $value Filter value.
 * @return mixed
 */
function apply_filters( $hook, $value ) {
	return $value;
}

/**
 * Sanitizer stub.
 *
 * @param string $value Value.
 * @return string
 */
function sanitize_text_field( $value ) {
	return is_scalar( $value ) ? trim( (string) $value ) : '';
}

/**
 * Cache stubs.
 *
 * @param string $key   Key.
 * @param string $group Group.
 * @return mixed
 */
function wp_cache_get( $key, $group = '' ) {
	return false;
}

/**
 * Cache stubs.
 *
 * @param string $key   Key.
 * @param mixed  $value Value.
 * @param string $group Group.
 * @param int    $ttl   TTL.
 * @return bool
 */
function wp_cache_set( $key, $value, $group = '', $ttl = 0 ) {
	return true;
}

/**
 * In-memory option store for the storage-migration test.
 *
 * @var array<string, mixed>
 */
$GLOBALS['silc_options'] = array();

/**
 * Option stubs.
 *
 * @param string $name    Option name.
 * @param mixed  $default Default.
 * @return mixed
 */
function get_option( $name, $default = false ) {
	return array_key_exists( $name, $GLOBALS['silc_options'] ) ? $GLOBALS['silc_options'][ $name ] : $default;
}

/**
 * Option stubs.
 *
 * @param string $name       Option name.
 * @param mixed  $value      Value.
 * @param string $deprecated Deprecated.
 * @param string $autoload   Autoload flag.
 * @return bool
 */
function add_option( $name, $value = '', $deprecated = '', $autoload = 'yes' ) {
	if ( array_key_exists( $name, $GLOBALS['silc_options'] ) ) {
		return false;
	}

	$GLOBALS['silc_options'][ $name ] = $value;

	return true;
}

/**
 * Option stubs.
 *
 * @param string $name   Option name.
 * @param mixed  $value  Value.
 * @param mixed  $autoload Autoload.
 * @return bool
 */
function update_option( $name, $value, $autoload = null ) {
	$GLOBALS['silc_options'][ $name ] = $value;

	return true;
}

/**
 * Option stubs.
 *
 * @param string $name Option name.
 * @return bool
 */
function delete_option( $name ) {
	unset( $GLOBALS['silc_options'][ $name ] );

	return true;
}

/**
 * Autoload stub (WordPress 6.4+ API).
 *
 * @param array $values Option => autoload map.
 * @return array
 */
function wp_set_option_autoload_values( $values ) {
	return $values;
}

/**
 * Admin constant stub used by the storage migration.
 */
class SILC_WIA_Admin {
	const SETTINGS_OPTION = 'silc_wia_settings';
}

/**
 * Recording $wpdb fake.
 */
class Fake_WPDB {

	/**
	 * Table prefix.
	 *
	 * @var string
	 */
	public $prefix = 'wp_';

	/**
	 * Last error, mirroring wpdb.
	 *
	 * @var string
	 */
	public $last_error = '';

	/**
	 * Statements that reached get_results().
	 *
	 * @var array<int, string>
	 */
	public $queries = array();

	/**
	 * Prepare calls, including failures.
	 *
	 * @var int
	 */
	public $prepare_calls = 0;

	/**
	 * Rows to return.
	 *
	 * @var array
	 */
	public $rows = array();

	/**
	 * Minimal prepare(): escape strings, cast integers, collapse %%.
	 *
	 * @param string $query Template.
	 * @param mixed  $args  Parameter list or single value.
	 * @return string
	 */
	public function prepare( $query, $args = null ) {
		$args = func_get_args();
		array_shift( $args );

		if ( 1 === count( $args ) && is_array( $args[0] ) ) {
			$args = $args[0];
		}

		$this->prepare_calls++;

		$query = str_replace( '%%', "\x01PERCENT\x01", $query );

		foreach ( $args as $arg ) {
			if ( is_int( $arg ) ) {
				$query = preg_replace( '/%d/', (string) $arg, $query, 1 );
				continue;
			}

			if ( is_string( $arg ) ) {
				$escaped = str_replace( array( '\\', "'" ), array( '\\\\', "\\'" ), $arg );
				$query   = preg_replace( '/%s/', "'" . addcslashes( $escaped, '$' ) . "'", $query, 1 );
			}
		}

		return str_replace( "\x01PERCENT\x01", '%', $query );
	}

	/**
	 * Record and return canned rows.
	 *
	 * @param string $sql    Prepared statement.
	 * @param mixed  $output Output type.
	 * @return array
	 */
	public function get_results( $sql, $output = null ) {
		$this->queries[] = $sql;

		return $this->rows;
	}
}

$wpdb = new Fake_WPDB(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

/**
 * Schema stub: the allowlist the validator would build from WooCommerce.
 */
class SILC_WIA_Woo_Schema {

	/**
	 * Active table names (unprefixed).
	 *
	 * @return array
	 */
	public static function get_active_table_names() {
		return array(
			'wc_orders',
			'wc_order_addresses',
			'wc_order_operational_data',
			'wc_orders_meta',
			'posts',
			'postmeta',
			'wc_product_meta_lookup',
			'term_relationships',
			'term_taxonomy',
			'terms',
			'termmeta',
			'wc_order_stats',
			'wc_order_product_lookup',
			'wc_order_tax_lookup',
			'wc_order_coupon_lookup',
			'wc_customer_lookup',
			'wc_category_lookup',
			'woocommerce_order_items',
			'woocommerce_order_itemmeta',
			'users',
			'usermeta',
		);
	}

	/**
	 * Analytics tables.
	 *
	 * @return array
	 */
	public static function get_analytics_table_names() {
		return array( 'wc_order_stats', 'wc_order_product_lookup', 'wc_customer_lookup' );
	}

	/**
	 * HPOS flag.
	 *
	 * @return bool
	 */
	public static function is_hpos_enabled() {
		return true;
	}

	/**
	 * Analytics availability.
	 *
	 * @return bool
	 */
	public static function is_analytics_available() {
		return true;
	}

	/**
	 * Prefix.
	 *
	 * @return string
	 */
	public static function prefix() {
		global $wpdb;

		return $wpdb->prefix;
	}
}

require_once SILC_WIA_PATH . 'includes/class-query-contract.php';
require_once SILC_WIA_PATH . 'includes/class-sql-parser.php';
require_once SILC_WIA_PATH . 'includes/class-sql-validator.php';
require_once SILC_WIA_PATH . 'includes/class-library.php';
require_once SILC_WIA_PATH . 'includes/class-storage.php';
require_once SILC_WIA_PATH . 'includes/class-provider-adapter.php';

$GLOBALS['silc_tests_passed'] = 0;
$GLOBALS['silc_tests_failed'] = 0;

/**
 * Record one assertion.
 *
 * @param string $label     What is being asserted.
 * @param bool   $condition Result.
 * @param string $detail    Extra context on failure.
 * @return void
 */
function silc_assert( $label, $condition, $detail = '' ) {
	if ( $condition ) {
		$GLOBALS['silc_tests_passed']++;
		return;
	}

	$GLOBALS['silc_tests_failed']++;
	echo "FAIL: {$label}\n";

	if ( '' !== $detail ) {
		echo "      {$detail}\n";
	}
}

/**
 * Build a query object.
 *
 * @param string $template Template.
 * @param array  $params   Params.
 * @return array
 */
function silc_query( $template, $params ) {
	return array(
		'version'  => 1,
		'template' => $template,
		'params'   => $params,
	);
}

/**
 * Analyze a template directly.
 *
 * @param string $template Template.
 * @return array
 */
function silc_analyze( $template ) {
	global $wpdb;

	$allowed = array();

	foreach ( SILC_WIA_Woo_Schema::get_active_table_names() as $table ) {
		$allowed[] = $wpdb->prefix . $table;
	}

	return SILC_WIA_SQL_Parser::analyze( $template, $allowed );
}

// ----------------------------------------------------------------------- //
//  PROVIDER ADAPTER
// ----------------------------------------------------------------------- //

echo "Provider adapter\n";

silc_assert(
	'custom OpenAI-compatible base URL receives chat completions path',
	'https://llm.example/v1/chat/completions' === SILC_WIA_Provider_Adapter::get_request_url( 'https://llm.example/v1', false )
);
silc_assert(
	'complete chat completions URL is not duplicated',
	'https://llm.example/v1/chat/completions' === SILC_WIA_Provider_Adapter::get_request_url( 'https://llm.example/v1/chat/completions', false )
);
silc_assert(
	'complete messages URL is not duplicated',
	'https://llm.example/v1/messages' === SILC_WIA_Provider_Adapter::get_request_url( 'https://llm.example/v1/messages', true )
);
silc_assert(
	'complete endpoint preserves query parameters',
	'https://llm.example/v1/chat/completions?version=1' === SILC_WIA_Provider_Adapter::get_request_url( 'https://llm.example/v1/chat/completions?version=1', false )
);
silc_assert(
	'Anthropic host detection remains enabled',
	SILC_WIA_Provider_Adapter::is_anthropic( 'https://api.anthropic.com/v1' )
);
silc_assert(
	'custom messages path selects Anthropic wire format',
	SILC_WIA_Provider_Adapter::is_anthropic( 'https://gateway.example/v1/messages' )
);
silc_assert(
	'chat completions path selects OpenAI-compatible wire format',
	! SILC_WIA_Provider_Adapter::is_anthropic( 'https://gateway.example/v1/chat/completions' )
);
silc_assert(
	'provider metadata exposes only Custom',
	array( SILC_WIA_Provider_Adapter::PROVIDER_CUSTOM ) === array_keys( SILC_WIA_Provider_Adapter::all() )
);
silc_assert(
	'API key no longer selects a provider endpoint',
	'https://custom.example/v1' === SILC_WIA_Provider_Adapter::suggest_url_for_key( 'sk-ant-example', 'https://custom.example/v1' )
);

// ----------------------------------------------------------------------- //
//  CONTRACT
// ----------------------------------------------------------------------- //

echo "Contract\n";

$contract = SILC_WIA_Query_Contract::normalize( silc_query( 'SELECT a FROM t WHERE b = %s AND c = %d LIMIT %d', array( 'x', 5, 10 ) ) );
silc_assert( 'valid %s/%d query normalizes', $contract['valid'], $contract['error'] );

$contract = SILC_WIA_Query_Contract::normalize( silc_query( 'SELECT a FROM t WHERE b LIKE %s LIMIT %d', array( '%sneaker%', 5 ) ) );
silc_assert( 'LIKE pattern parameter is accepted', $contract['valid'], $contract['error'] );

$contract = SILC_WIA_Query_Contract::normalize( silc_query( 'SELECT a %% %d FROM t LIMIT %d', array( 2, 5 ) ) );
silc_assert( 'literal percent (%%) is accepted', $contract['valid'], $contract['error'] );

$rejections = array(
	'missing parameter'          => silc_query( 'SELECT a FROM t WHERE b = %s LIMIT %d', array( 5 ) ),
	'extra parameter'            => silc_query( 'SELECT a FROM t LIMIT %d', array( 5, 6 ) ),
	'numeric string for %d'      => silc_query( 'SELECT a FROM t LIMIT %d', array( '5' ) ),
	'float for %d'               => silc_query( 'SELECT a FROM t LIMIT %d', array( 5.0 ) ),
	'boolean for %d'             => silc_query( 'SELECT a FROM t LIMIT %d', array( true ) ),
	'null for %d'                => silc_query( 'SELECT a FROM t LIMIT %d', array( null ) ),
	'integer for %s'             => silc_query( 'SELECT a FROM t WHERE b = %s LIMIT %d', array( 5, 5 ) ),
	'array for %s'               => silc_query( 'SELECT a FROM t WHERE b = %s LIMIT %d', array( array( 'x' ), 5 ) ),
	'overflowing %d'             => silc_query( 'SELECT a FROM t LIMIT %d', array( 99999999999 ) ),
	'numbered placeholder'       => silc_query( 'SELECT a FROM t WHERE b = %1$s LIMIT %d', array( 'x', 5 ) ),
	'%i placeholder'             => silc_query( 'SELECT a FROM %i LIMIT %d', array( 'wp_posts', 5 ) ),
	'%f placeholder'             => silc_query( 'SELECT a FROM t WHERE b = %f LIMIT %d', array( 'x', 5 ) ),
	'stray percent'              => silc_query( 'SELECT a FROM t WHERE b LIKE % LIMIT %d', array( 5 ) ),
	'non-string template'        => array( 'version' => 1, 'template' => array(), 'params' => array( 5 ) ),
	'empty template'             => silc_query( '   ', array( 5 ) ),
	'unsupported version'        => array( 'version' => 2, 'template' => 'SELECT 1 LIMIT %d', 'params' => array( 5 ) ),
	'associative params'         => array( 'version' => 1, 'template' => 'SELECT 1 LIMIT %d', 'params' => array( 'limit' => 5 ) ),
	'missing query'              => array(),
);

foreach ( $rejections as $label => $query ) {
	$result = SILC_WIA_Query_Contract::normalize( $query );
	silc_assert( 'contract rejects ' . $label, ! $result['valid'] );
}

silc_assert(
	'display SQL interpolates values for reading',
	"SELECT a FROM t WHERE b = 'x' LIMIT 10" === SILC_WIA_Query_Contract::display_sql(
		silc_query( 'SELECT a FROM t WHERE b = %s LIMIT %d', array( 'x', 10 ) )
	)
);

// Credential values, literal and as LIKE patterns.
silc_assert( 'protected value is detected', SILC_WIA_Query_Contract::is_protected_value( ' SESSION_TOKENS ' ) );
silc_assert( 'ordinary value is not protected', ! SILC_WIA_Query_Contract::is_protected_value( 'wc-completed' ) );
silc_assert( 'exact value is not a pattern', ! SILC_WIA_Query_Contract::is_protected_meta_key_pattern( 'billing_phone' ) );
silc_assert( 'leading wildcard pattern is detected', SILC_WIA_Query_Contract::is_protected_meta_key_pattern( '%session_tokens' ) );
silc_assert( 'surrounding wildcard pattern is detected', SILC_WIA_Query_Contract::is_protected_meta_key_pattern( '%session%' ) );
silc_assert( 'single-character wildcard is detected', SILC_WIA_Query_Contract::is_protected_meta_key_pattern( 'user_pas_' ) );
silc_assert( 'date format pattern is not a credential pattern', ! SILC_WIA_Query_Contract::is_protected_meta_key_pattern( '%Y-%m' ) );
silc_assert( 'wildcard-only pattern is not a credential pattern', ! SILC_WIA_Query_Contract::is_protected_meta_key_pattern( '%%' ) );

// ----------------------------------------------------------------------- //
//  STRUCTURAL ANALYSIS
// ----------------------------------------------------------------------- //

echo "SQL structure\n";

$accepted = array(
	'comma join of allowlisted tables' => 'SELECT p.ID, um.user_id FROM wp_posts AS p, wp_usermeta AS um WHERE p.ID = um.user_id LIMIT %d',
	'join chain'                     => 'SELECT p.ID FROM wp_posts p LEFT JOIN wp_usermeta um ON um.user_id = p.post_author WHERE p.post_type = %s LIMIT %d',
	'subquery in WHERE'              => 'SELECT ID FROM wp_users WHERE ID IN (SELECT customer_id FROM wp_wc_customer_lookup) LIMIT %d',
	'derived table'                  => 'SELECT t.order_id FROM (SELECT order_id FROM wp_wc_order_stats WHERE status = %s) AS t LIMIT %d',
	'CTE'                            => 'WITH recent AS (SELECT order_id, total_sales FROM wp_wc_order_stats WHERE status = %s) SELECT order_id FROM recent LIMIT %d',
	'union of select cores'          => 'SELECT ID FROM wp_users UNION SELECT ID FROM wp_usermeta LIMIT %d',
	'count(*) aggregate'             => 'SELECT COUNT(*) AS total FROM wp_wc_order_stats LIMIT %d',
	'arithmetic with *'              => 'SELECT SUM(total_sales) * 2 AS revenue FROM wp_wc_order_stats LIMIT %d',
	'window function'                => 'SELECT order_id, ROW_NUMBER() OVER (PARTITION BY customer_id ORDER BY date_created DESC) AS rn FROM wp_wc_order_stats LIMIT %d',
	'order by and limit'             => 'SELECT status, COUNT(*) AS total FROM wp_wc_order_stats GROUP BY status ORDER BY total DESC LIMIT %d',
	'trailing semicolon'             => 'SELECT COUNT(*) AS total FROM wp_wc_order_stats LIMIT %d;',
	'interval placeholder'           => 'SELECT COUNT(*) AS total FROM wp_wc_order_stats WHERE date_created >= DATE_SUB(NOW(), INTERVAL %d DAY) LIMIT %d',
	'case expression with parameters' => 'SELECT CASE WHEN date_created >= %s THEN %s ELSE %s END AS period, SUM(total_sales) AS revenue FROM wp_wc_order_stats GROUP BY period LIMIT %d',
	'having aggregate'               => 'SELECT customer_id, COUNT(*) AS orders FROM wp_wc_order_stats GROUP BY customer_id HAVING COUNT(*) > %d LIMIT %d',
	'not exists subquery'            => 'SELECT ID FROM wp_users u WHERE NOT EXISTS (SELECT 1 FROM wp_wc_customer_lookup c WHERE c.customer_id = u.ID) LIMIT %d',
	'string functions'               => 'SELECT CONCAT(first_name, %s, last_name) AS name FROM wp_wc_customer_lookup LIMIT %d',
	'in list of three'               => 'SELECT COUNT(*) AS total FROM wp_wc_order_stats WHERE status IN (%s, %s, %s) LIMIT %d',
	'qualification on columns'       => 'SELECT os.order_id, opl.product_id FROM wp_wc_order_stats os JOIN wp_wc_order_product_lookup opl ON opl.order_id = os.order_id LIMIT %d',
	'decimal comparison'             => 'SELECT order_id FROM wp_wc_order_stats WHERE net_total > %s LIMIT %d',
	'left outer join'                => 'SELECT os.order_id FROM wp_wc_order_stats os LEFT OUTER JOIN wp_wc_customer_lookup c ON c.customer_id = os.customer_id LIMIT %d',
	'between date range'             => 'SELECT order_id FROM wp_wc_order_stats WHERE date_created BETWEEN %s AND %s LIMIT %d',
	'parenthesised boolean group'    => 'SELECT ID FROM wp_users WHERE (user_login = %s OR user_email = %s) LIMIT %d',
	'field() ordering'               => 'SELECT status FROM wp_wc_order_stats ORDER BY FIELD(status, %s, %s, %s) LIMIT %d',
	'group by ordinal'               => 'SELECT status, COUNT(*) AS total FROM wp_wc_order_stats GROUP BY 1 ORDER BY 1 LIMIT %d',
	'derived table joined to a table' => 'SELECT t.x, u.ID FROM (SELECT customer_id AS x FROM wp_wc_customer_lookup) t JOIN wp_users u ON u.ID = t.x LIMIT %d',
	'coalesce aggregate'             => 'SELECT COALESCE(SUM(total_sales), %d) AS revenue FROM wp_wc_order_stats LIMIT %d',
	'select modifier with columns'   => 'SELECT SQL_CALC_FOUND_ROWS p.ID FROM wp_posts p LIMIT %d',
	'count(*) with distinct'         => 'SELECT COUNT(DISTINCT order_id) AS orders FROM wp_wc_order_stats LIMIT %d',
);

foreach ( $accepted as $label => $template ) {
	$analysis = silc_analyze( $template );
	silc_assert( 'accepts ' . $label, $analysis['valid'], $analysis['error'] );
}

$rejected_structures = array(
	'reviewer comma-join exploit'   => 'SELECT o.option_value FROM wp_posts AS p, wp_options AS o LIMIT 10',
	'comma join after aliases'      => 'SELECT p.ID, o.option_value FROM wp_posts p, wp_options o WHERE p.ID = o.option_id LIMIT %d',
	'third comma-joined table'      => 'SELECT p.ID FROM wp_posts p, wp_wc_order_stats os, wp_options o LIMIT %d',
	'select *'                      => 'SELECT * FROM wp_users LIMIT %d',
	'alias wildcard'                => 'SELECT u.* FROM wp_users u LIMIT %d',
	'wildcard mixed with columns'   => 'SELECT ID, * FROM wp_users LIMIT %d',
	'unauthorized table'            => 'SELECT option_value FROM wp_options LIMIT %d',
	'unprefixed table'              => 'SELECT ID FROM users LIMIT %d',
	'schema-qualified table'        => 'SELECT ID FROM wp.wp_users LIMIT %d',
	'comment'                       => 'SELECT ID FROM wp_users /* hidden */ LIMIT %d',
	'dash comment'                  => "SELECT ID FROM wp_users -- x\nLIMIT %d",
	'hash comment'                  => "SELECT ID FROM wp_users # x\nLIMIT %d",
	'string literal'                => "SELECT ID FROM wp_users WHERE user_login = 'admin' LIMIT %d",
	'double-quoted literal'         => 'SELECT ID FROM wp_users WHERE user_login = "admin" LIMIT %d',
	'multi statement'               => 'SELECT ID FROM wp_users LIMIT %d; DROP TABLE wp_users',
	'missing limit'                 => 'SELECT ID FROM wp_users',
	'literal limit'                 => 'SELECT ID FROM wp_users LIMIT 10',
	'limit offset'                  => 'SELECT ID FROM wp_users LIMIT %d OFFSET %d',
	'limit comma form'              => 'SELECT ID FROM wp_users LIMIT %d, %d',
	'limit only in subquery'        => 'SELECT ID FROM wp_users WHERE ID IN (SELECT ID FROM wp_usermeta LIMIT %d)',
	'for update'                    => 'SELECT ID FROM wp_users LIMIT %d FOR UPDATE',
	'outfile'                       => 'SELECT ID FROM wp_users INTO OUTFILE %s LIMIT %d',
	'recursive CTE'                 => 'WITH RECURSIVE r AS (SELECT ID FROM wp_users) SELECT ID FROM r LIMIT %d',
	'parenthesised FROM list'       => 'SELECT p.ID FROM (wp_posts p) LIMIT %d',
	'hex literal'                   => 'SELECT ID FROM wp_users WHERE ID = 0x1f LIMIT %d',
	'exponent literal'              => 'SELECT ID FROM wp_users WHERE ID = 1e10 LIMIT %d',
	'variable'                      => 'SELECT ID FROM wp_users WHERE ID = @x LIMIT %d',
	'unsupported character'         => 'SELECT ID FROM wp_users WHERE ID = ? LIMIT %d',
	'empty select item'             => 'SELECT ID, FROM wp_users LIMIT %d',
	'modifier wildcard'             => 'SELECT SQL_CALC_FOUND_ROWS * FROM wp_users LIMIT %d',
	'second modifier wildcard'      => 'SELECT HIGH_PRIORITY DISTINCTROW * FROM wp_users LIMIT %d',
	'parenthesised alias wildcard'  => 'SELECT (u.*) FROM wp_users u LIMIT %d',
	'wildcard as function argument' => 'SELECT CONCAT(u.*) AS c FROM wp_users u LIMIT %d',
	'alias wildcard in subquery'    => 'SELECT ID FROM wp_users WHERE ID IN (SELECT u.* FROM wp_users u) LIMIT %d',
);

foreach ( $rejected_structures as $label => $template ) {
	$analysis = silc_analyze( $template );
	silc_assert( 'rejects ' . $label, ! $analysis['valid'], 'accepted: ' . $template );
}

$analysis = silc_analyze( 'SELECT DATE_FORMAT(date_created, %s) AS month FROM wp_wc_order_stats LIMIT %d' );
silc_assert( 'format pattern is a parameter, not a placeholder collision', $analysis['valid'], $analysis['error'] );

// ----------------------------------------------------------------------- //
//  EXECUTION BOUNDARY
// ----------------------------------------------------------------------- //

echo "Execution\n";

global $wpdb;

$wpdb->queries       = array();
$wpdb->prepare_calls = 0;
$wpdb->rows          = array( array( 'total' => '3' ) );
$wpdb->last_error    = '';

$result = SILC_WIA_SQL_Validator::execute(
	silc_query(
		'SELECT COUNT(*) AS total FROM wp_wc_order_stats WHERE status = %s AND parent_id = %d LIMIT %d',
		array( 'wc-completed', 0, 10 )
	)
);

silc_assert( 'valid query executes', ! empty( $result['success'] ), isset( $result['error'] ) ? $result['error'] : '' );
silc_assert( 'prepared statement reaches the database', 1 === count( $wpdb->queries ) );
silc_assert(
	'values are bound, not embedded',
	"SELECT COUNT(*) AS total FROM wp_wc_order_stats WHERE status = 'wc-completed' AND parent_id = 0 LIMIT 10" === $wpdb->queries[0],
	isset( $wpdb->queries[0] ) ? $wpdb->queries[0] : 'no query'
);
silc_assert( 'LIMIT parameter is part of the prepared statement', false !== strpos( $wpdb->queries[0], 'LIMIT 10' ) );
silc_assert( 'response carries the query object', is_array( $result['query'] ) && 1 === $result['query']['version'] );
silc_assert( 'response carries display-only SQL', false !== strpos( $result['sql_display'], "status = 'wc-completed'" ) );

// Rejections must not touch prepare() or get_results().
$exploits = array(
	'reviewer comma join'   => silc_query( 'SELECT o.option_value FROM wp_posts AS p, wp_options AS o LIMIT %d', array( 10 ) ),
	'users wildcard'        => silc_query( 'SELECT * FROM wp_users LIMIT %d', array( 10 ) ),
	'options table'         => silc_query( 'SELECT option_value FROM wp_options LIMIT %d', array( 10 ) ),
	'protected column'      => silc_query( 'SELECT user_pass FROM wp_users LIMIT %d', array( 10 ) ),
	'protected column in subquery' => silc_query( 'SELECT ID FROM wp_users WHERE ID IN (SELECT ID FROM wp_usermeta WHERE meta_key = user_pass) LIMIT %d', array( 10 ) ),
	'quoted protected column'      => silc_query( 'SELECT `user_pass` FROM wp_users LIMIT %d', array( 10 ) ),
	'protected meta value'  => silc_query( 'SELECT ID FROM wp_usermeta WHERE meta_key = %s LIMIT %d', array( 'session_tokens', 10 ) ),
	'oversized limit'       => silc_query( 'SELECT ID FROM wp_users LIMIT %d', array( 500 ) ),
	'zero limit'            => silc_query( 'SELECT ID FROM wp_users LIMIT %d', array( 0 ) ),
	'missing limit'         => silc_query( 'SELECT ID FROM wp_users', array() ),
	'raw legacy string'     => array( 'sql' => 'SELECT ID FROM wp_users LIMIT 10' ),
	'wildcard behind modifier'     => silc_query( 'SELECT SQL_CALC_FOUND_ROWS * FROM wp_users LIMIT %d', array( 10 ) ),
	'wildcard inside a group'      => silc_query( 'SELECT (u.*) FROM wp_users u LIMIT %d', array( 10 ) ),
	'protected meta key pattern'   => silc_query( 'SELECT meta_value FROM wp_usermeta WHERE meta_key LIKE %s LIMIT %d', array( '%session%', 10 ) ),
	'protected app password pattern' => silc_query( 'SELECT meta_value FROM wp_usermeta WHERE meta_key LIKE %s LIMIT %d', array( '%application_passwords', 10 ) ),
);

foreach ( $exploits as $label => $query ) {
	$queries_before = count( $wpdb->queries );
	$prepare_before = $wpdb->prepare_calls;
	$result         = SILC_WIA_SQL_Validator::execute( $query );

	silc_assert( $label . ' rejected', empty( $result['success'] ), isset( $result['error'] ) ? $result['error'] : '' );
	silc_assert( $label . ' never reached get_results()', count( $wpdb->queries ) === $queries_before );
	silc_assert( $label . ' never reached prepare()', $wpdb->prepare_calls === $prepare_before );
}

// The credential policy must not turn into a blanket ban on LIKE patterns or
// on wp_usermeta: a benign meta key and an ordinary title search both run.
foreach (
	array(
		'benign meta key'     => silc_query( 'SELECT meta_value FROM wp_usermeta WHERE meta_key = %s LIMIT %d', array( 'billing_phone', 10 ) ),
		'benign meta pattern' => silc_query( 'SELECT user_id FROM wp_usermeta WHERE meta_key LIKE %s LIMIT %d', array( '%billing%', 10 ) ),
		'benign title pattern' => silc_query( 'SELECT ID FROM wp_posts WHERE post_title LIKE %s LIMIT %d', array( '%pass%', 10 ) ),
	) as $label => $query
) {
	$result = SILC_WIA_SQL_Validator::execute( $query );
	silc_assert( $label . ' is allowed', ! empty( $result['success'] ), isset( $result['error'] ) ? $result['error'] : '' );
}

// A database error is reported, not retried and not hidden.
$wpdb->rows       = array();
$wpdb->last_error = 'Table wp_wc_order_stats does not exist';

$result = SILC_WIA_SQL_Validator::execute( silc_query( 'SELECT COUNT(*) AS total FROM wp_wc_order_stats LIMIT %d', array( 1 ) ) );

silc_assert( 'database error is reported', empty( $result['success'] ) );
silc_assert( 'database error keeps its category', 'QUERY_DB_ERROR' === $result['error_code'] );

$wpdb->last_error = '';
$wpdb->rows       = array();

$result = SILC_WIA_SQL_Validator::execute( silc_query( 'SELECT ID FROM wp_users LIMIT %d', array( 10 ) ) );

silc_assert( 'empty result is a success', ! empty( $result['success'] ) );
silc_assert( 'empty result keeps the query object', is_array( $result['query'] ) );

// ----------------------------------------------------------------------- //
//  LIBRARY
// ----------------------------------------------------------------------- //

echo "Library\n";

$library = SILC_WIA_Library::get_library();

silc_assert( 'all 30 library items are exposed', 30 === count( $library ), 'got ' . count( $library ) );

$built_in_queries = 0;

foreach ( $library as $item ) {
	$id = isset( $item['id'] ) ? $item['id'] : '?';

	silc_assert( $id . ' declares a query object', isset( $item['query'] ) && is_array( $item['query'] ) );
	silc_assert( $id . ' has no raw sql field', ! isset( $item['sql'] ) );

	if ( empty( $item['query'] ) ) {
		continue;
	}

	$built_in_queries++;

	silc_assert( $id . ' template has no {prefix}', false === strpos( $item['query']['template'], '{prefix}' ) );

	$contract = SILC_WIA_Query_Contract::normalize( $item['query'] );
	silc_assert( $id . ' passes the query contract', $contract['valid'], $contract['error'] );

	$analysis = silc_analyze( $item['query']['template'] );
	silc_assert( $id . ' passes the SQL policy', $analysis['valid'], $analysis['error'] );

	if ( $analysis['valid'] ) {
		$limit = $item['query']['params'][ $analysis['limit_param'] ];
		silc_assert( $id . ' limit is within 1..200', is_int( $limit ) && $limit >= 1 && $limit <= 200, 'limit: ' . var_export( $limit, true ) );
	}
}

silc_assert( 'every library item was analyzed', 30 === $built_in_queries );

// ----------------------------------------------------------------------- //
//  STORAGE MIGRATION
// ----------------------------------------------------------------------- //

echo "Storage migration\n";

$GLOBALS['silc_options'] = array(
	'silc_wia_storage_version' => '2',
	SILC_WIA_Storage::HISTORY_OPTION => array(
		array(
			'id'            => 'old_rows',
			'question'      => 'Old row-bearing entry',
			'title'         => 'Old rows',
			'type'          => 'chart',
			'sql'           => 'SELECT 1',
			'rows'          => array( array( 'x' => 1 ) ),
			'chart_config'  => array( 'chart_type' => 'bar' ),
			'sql_time_ms'   => 5,
			'rows_returned' => 1,
			'time'          => '2026-01-01 00:00:00',
		),
		array(
			'id'           => 'old_sql',
			'question'     => 'Version 2 entry',
			'title'        => 'Version 2',
			'type'         => 'answer',
			'sql'          => 'SELECT 1',
			'answer_text'  => 'Answer',
			'sql_time_ms'  => 3,
			'time'         => '2026-02-01 00:00:00',
		),
		array(
			'id'       => 'current',
			'question' => 'Current entry',
			'title'    => 'Current',
			'type'     => 'list',
			'query'    => silc_query( 'SELECT ID FROM wp_users LIMIT %d', array( 10 ) ),
			'list_config' => array( 'title_column' => 'ID' ),
			'time'     => '2026-03-01 00:00:00',
		),
	),
);

SILC_WIA_Storage::maybe_migrate();

$history = SILC_WIA_Storage::get_history();

silc_assert( 'storage version updated', '3' === (string) get_option( SILC_WIA_Storage::VERSION_OPTION ) );
silc_assert( 'history length preserved', 3 === count( $history ) );
silc_assert( 'legacy entry keeps its question', 'Old row-bearing entry' === $history[0]['question'] );
silc_assert( 'legacy entry loses its raw sql', ! isset( $history[0]['sql'] ) );
silc_assert( 'legacy entry loses stored rows', ! isset( $history[0]['rows'] ) );
silc_assert( 'legacy entry is flagged for regeneration', ! empty( $history[0]['requires_regeneration'] ) );
silc_assert( 'version 2 entry is flagged too', ! empty( $history[1]['requires_regeneration'] ) );
silc_assert( 'version 2 entry loses its raw sql', ! isset( $history[1]['sql'] ) );
silc_assert( 'current entry keeps its query', isset( $history[2]['query']['template'] ) );
silc_assert( 'current entry keeps its presentation config', isset( $history[2]['list_config'] ) );
silc_assert( 'current entry is not flagged', empty( $history[2]['requires_regeneration'] ) );

// ----------------------------------------------------------------------- //
//  LEGACY CORPUS (sql/prepare-lab/prepared.json)
// ----------------------------------------------------------------------- //

echo "Legacy corpus\n";

$corpus_file = SILC_WIA_PATH . 'sql/prepare-lab/prepared.json';

if ( ! file_exists( $corpus_file ) ) {
	echo "skipped: corpus not present\n";
} else {
	$corpus = json_decode( (string) file_get_contents( $corpus_file ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

	silc_assert( 'corpus is readable', is_array( $corpus ) && ! empty( $corpus ) );

	$corpus_accepted = 0;
	$corpus_rejected = 0;

	foreach ( (array) $corpus as $entry ) {
		$template = isset( $entry['template'] ) ? (string) $entry['template'] : '';
		$analysis = silc_analyze( $template );

		if ( $analysis['valid'] ) {
			$corpus_accepted++;

			// A corpus entry that is accepted must be inside the new policy, so
			// it can only be one that already carried a top-level %d limit.
			silc_assert( 'accepted corpus entry has a top-level limit', is_int( $analysis['limit_param'] ) );
			continue;
		}

		$corpus_rejected++;
		silc_assert( 'rejected corpus entry has a reason', '' !== $analysis['error'] );
	}

	// The saved corpus predates the prepared-query contract: it has no
	// mandatory top-level LIMIT and several CTEs project SELECT *. Those are
	// policy rejections by design, so the expectation is rejection, not
	// reproduction of the old result set.
	silc_assert( 'corpus entries are evaluated', count( (array) $corpus ) === $corpus_accepted + $corpus_rejected );
	silc_assert( 'legacy corpus does not bypass the policy', $corpus_rejected > 0 );
}

// ----------------------------------------------------------------------- //
//  RESULT
// ----------------------------------------------------------------------- //

echo "\n" . $GLOBALS['silc_tests_passed'] . ' passed, ' . $GLOBALS['silc_tests_failed'] . " failed\n";

if ( $GLOBALS['silc_tests_failed'] > 0 ) {
	exit( 1 );
}

exit( 0 );
