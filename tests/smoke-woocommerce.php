<?php
/**
 * Read-only smoke test against a real WordPress + WooCommerce install.
 *
 * Run from the plugin root:
 *
 *   php ../../../wp-cli.phar --path=../../.. eval-file tests/smoke-woocommerce.php
 *
 * It executes every Library item through the prepared-query boundary (SELECT
 * only, bounded by each item's LIMIT), replays one stored insight, and checks
 * that the reported bypasses are rejected. It writes nothing.
 *
 * @package SILC_WooInsight_AI
 */

// phpcs:disable

if ( ! class_exists( 'SILC_WIA_Library' ) ) {
	require_once SILC_WIA_PATH . 'includes/class-library.php';
}

require_once SILC_WIA_PATH . 'includes/class-insights.php';

$failures = 0;

/**
 * Report one check.
 *
 * @param string $label     Label.
 * @param bool   $condition Result.
 * @param string $detail    Detail.
 * @return void
 */
function silc_smoke_assert( $label, $condition, $detail = '' ) {
	global $failures;

	if ( ! $condition ) {
		$failures++;
	}

	printf( "%s %s%s\n", $condition ? 'PASS' : 'FAIL', $label, '' !== $detail ? ' — ' . $detail : '' );
}

echo "Environment: WordPress " . get_bloginfo( 'version' ) . ', PHP ' . PHP_VERSION . "\n";
echo 'HPOS: ' . ( SILC_WIA_Woo_Schema::is_hpos_enabled() ? 'yes' : 'no' ) . ', Analytics available: ' . ( SILC_WIA_Woo_Schema::is_analytics_available() ? 'yes' : 'no' ) . "\n\n";

$library = SILC_WIA_Library::get_library();
silc_smoke_assert( 'library items exposed', count( $library ) > 0, count( $library ) . ' items' );

echo "\nLibrary execution\n";

foreach ( $library as $item ) {
	$result = SILC_WIA_SQL_Validator::execute( $item['query'] );

	if ( empty( $result['success'] ) ) {
		silc_smoke_assert( $item['id'] . ' ' . $item['title'], false, $result['error'] );
		continue;
	}

	silc_smoke_assert(
		$item['id'] . ' ' . $item['title'],
		true,
		$result['rows'] . ' rows in ' . $result['time_ms'] . ' ms'
	);
}

echo "\nRejections\n";

$rejections = array(
	'comma-join bypass' => array(
		'version'  => 1,
		'template' => 'SELECT o.option_value FROM ' . $GLOBALS['wpdb']->prefix . 'posts AS p, ' . $GLOBALS['wpdb']->prefix . 'options AS o LIMIT %d',
		'params'   => array( 10 ),
	),
	'SELECT * on users' => array(
		'version'  => 1,
		'template' => 'SELECT * FROM ' . $GLOBALS['wpdb']->prefix . 'users LIMIT %d',
		'params'   => array( 10 ),
	),
	'protected column'  => array(
		'version'  => 1,
		'template' => 'SELECT user_pass FROM ' . $GLOBALS['wpdb']->prefix . 'users LIMIT %d',
		'params'   => array( 10 ),
	),
);

foreach ( $rejections as $label => $query ) {
	$before = (int) $GLOBALS['wpdb']->num_queries;
	$result = SILC_WIA_SQL_Validator::execute( $query );

	silc_smoke_assert(
		$label . ' rejected without querying',
		empty( $result['success'] ) && (int) $GLOBALS['wpdb']->num_queries === $before,
		$result['error']
	);
}

echo "\nReplay\n";

$entry = array(
	'type'   => 'answer',
	'title'  => 'Smoke test',
	'query'  => array(
		'version'  => 1,
		'template' => 'SELECT COUNT(*) AS total FROM ' . $GLOBALS['wpdb']->prefix . 'posts WHERE post_type = %s AND post_status = %s LIMIT %d',
		'params'   => array( 'product', 'publish', 1 ),
	),
	'answer_text' => 'Published products: {{total}}',
);

$replay = SILC_WIA_Insights::execute_query( $entry );

silc_smoke_assert( 'stored query replays', ! empty( $replay['success'] ), isset( $replay['error'] ) ? $replay['error'] : '' );
silc_smoke_assert( 'replay returns a query object', isset( $replay['query']['version'] ) && 1 === $replay['query']['version'] );
silc_smoke_assert( 'replay returns display SQL', ! empty( $replay['sql_display'] ) );
silc_smoke_assert( 'replay keeps render config', isset( $replay['render_config']['type'] ) );

$legacy = SILC_WIA_Insights::execute_query( array( 'type' => 'answer', 'sql' => 'SELECT 1' ) );
silc_smoke_assert( 'legacy entry refused', empty( $legacy['success'] ) && 'HISTORY_LEGACY' === $legacy['error_code'], isset( $legacy['error'] ) ? $legacy['error'] : '' );

echo "
AI contract
";

$prompt = SILC_WIA_API::build_insight_system_prompt( '' );
silc_smoke_assert( 'prompt documents the query object', false !== strpos( $prompt, '"query"' ) );
silc_smoke_assert( 'prompt documents the required LIMIT', false !== strpos( $prompt, 'LIMIT %d' ) );
silc_smoke_assert( 'prompt forbids string literals', false !== strpos( $prompt, 'NO STRING LITERALS' ) );

$valid_response = wp_json_encode(
	array(
		'query' => array(
			'version'  => 1,
			'template' => 'SELECT COUNT(*) AS total FROM ' . $GLOBALS['wpdb']->prefix . 'wc_order_stats WHERE status = %s LIMIT %d',
			'params'   => array( 'wc-completed', 1 ),
		),
		'type'  => 'answer',
		'title' => 'Completed orders',
	)
);

silc_smoke_assert( 'valid model output parses', null !== SILC_WIA_API::parse_insight_json( $valid_response ) );
silc_smoke_assert( 'legacy sql output is rejected', null === SILC_WIA_API::parse_insight_json( wp_json_encode( array( 'sql' => 'SELECT 1', 'type' => 'answer' ) ) ) );
silc_smoke_assert(
	'unsupported placeholder output is rejected',
	null === SILC_WIA_API::parse_insight_json(
		wp_json_encode(
			array(
				'query' => array( 'version' => 1, 'template' => 'SELECT * FROM %i LIMIT %d', 'params' => array( 'x', 1 ) ),
				'type'  => 'answer',
			)
		)
	)
);
silc_smoke_assert(
	'literal row limit counts as invalid shape',
	null === SILC_WIA_API::parse_insight_json(
		wp_json_encode(
			array(
				'query' => array( 'version' => 1, 'template' => 'SELECT ID FROM ' . $GLOBALS['wpdb']->prefix . 'users LIMIT 10', 'params' => array() ),
				'type'  => 'answer',
			)
		)
	)
);
silc_smoke_assert(
	'parameter mismatch is rejected',
	null === SILC_WIA_API::parse_insight_json(
		wp_json_encode(
			array(
				'query' => array( 'version' => 1, 'template' => 'SELECT ID FROM ' . $GLOBALS['wpdb']->prefix . 'users LIMIT %d', 'params' => array() ),
				'type'  => 'answer',
			)
		)
	)
);

echo "\n" . ( 0 === $failures ? 'All smoke checks passed.' : $failures . ' check(s) failed.' ) . "\n";
