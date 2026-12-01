<?php
/**
 * AJAX Handler
 *
 * Handles AJAX requests from the React dashboard for insight generation
 * and schema retrieval.
 *
 * @package SILC_WooInsight_AI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once SILC_WIA_PATH . 'includes/class-woo-schema.php';

/**
 * AJAX handler class.
 */
class SILC_WIA_Ajax {

	/**
	 * Nonce action.
	 *
	 * @var string
	 */
	const NONCE_ACTION = 'silc-wia-nonce';

	/**
	 * Register all AJAX handlers.
	 */
	public static function init(): void {
		// Schema endpoint (used by insight pipeline).
		add_action( 'wp_ajax_silc_wia_get_schema', array( __CLASS__, 'handle_get_schema' ) );
		// Insight endpoints.
		add_action( 'wp_ajax_silc_wia_generate_insight', array( __CLASS__, 'handle_generate_insight' ) );
		add_action( 'wp_ajax_silc_wia_get_insight_history', array( __CLASS__, 'handle_get_insight_history' ) );
		add_action( 'wp_ajax_silc_wia_clear_insight_history', array( __CLASS__, 'handle_clear_insight_history' ) );
		// Execute a prepared query object without re-invoking AI.
		add_action( 'wp_ajax_silc_wia_execute_query', array( __CLASS__, 'handle_execute_query' ) );
		// Retired raw-SQL endpoint: only answers with an "update and reload"
		// error, so a dashboard tab loaded before the upgrade cannot post a
		// statement anywhere.
		add_action( 'wp_ajax_silc_wia_execute_sql', array( __CLASS__, 'handle_retired_execute_sql' ) );
	}

	/**
	 * Answer the retired raw-SQL endpoint without doing anything.
	 *
	 * A browser tab opened before the upgrade still posts `action=execute_sql`
	 * with a raw statement. Nothing is read from that payload and nothing is
	 * executed: the response tells the dashboard to reload and run the question
	 * again, which regenerates the insight with a query object.
	 *
	 * @return void
	 */
	public static function handle_retired_execute_sql(): void {
		if ( ! check_ajax_referer( self::NONCE_ACTION, 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed.', 'siphon-store-analytics-for-woocommerce' ) ) );
			return;
		}

		if ( ! self::verify_capability() ) {
			return;
		}

		wp_send_json_error(
			array(
				'message'    => __( 'This dashboard is out of date. Reload the page and run the question again.', 'siphon-store-analytics-for-woocommerce' ),
				'error_code' => 'QUERY_INVALID',
			)
		);
	}

	/**
	 * Verify the current user may use the dashboard endpoints.
	 *
	 * Same capability as the menu page and the admin settings handlers. The
	 * nonce is verified inline at the top of each handler instead of here,
	 * because the security sniffs only pair a nonce check with the superglobal
	 * reads when both live in the same function body.
	 *
	 * @return bool True when allowed; the JSON error is sent otherwise.
	 */
	private static function verify_capability(): bool {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'Insufficient permissions.', 'siphon-store-analytics-for-woocommerce' ) ) );
			return false;
		}

		return true;
	}

	/**
	 * Handle: Get the full database schema context for AI prompt.
	 */
	public static function handle_get_schema(): void {
		if ( ! check_ajax_referer( self::NONCE_ACTION, 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed.', 'siphon-store-analytics-for-woocommerce' ) ) );
			return;
		}

		if ( ! self::verify_capability() ) {
			return;
		}

		$context = SILC_WIA_Woo_Schema::get_schema_context();

		wp_send_json_success( array(
			'schema'  => SILC_WIA_Woo_Schema::get_table_schemas(),
			'context' => $context,
			'prefix'  => SILC_WIA_Woo_Schema::prefix(),
			'tables'  => SILC_WIA_Woo_Schema::get_table_names(),
			'meta_keys' => SILC_WIA_Woo_Schema::get_meta_keys(),
		) );
	}

	// ----------------------------------------------------------------------- //
	//  INSIGHT ENDPOINTS
	// ----------------------------------------------------------------------- //

	/**
	 * Handle: Generate a full insight (AI → SQL → execute → render).
	 *
	 * POST params: question (string)
	 * Response: { success, data: { type, chart_config, list_data, answer_text, ... } }
	 */
	public static function handle_generate_insight(): void {
		if ( ! check_ajax_referer( self::NONCE_ACTION, 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed.', 'siphon-store-analytics-for-woocommerce' ) ) );
			return;
		}

		if ( ! self::verify_capability() ) {
			return;
		}

		$question = isset( $_POST['question'] ) ? sanitize_text_field( wp_unslash( $_POST['question'] ) ) : '';
		$question = trim( $question );

		if ( empty( $question ) ) {
			wp_send_json_error( array( 'message' => __( 'No question provided.', 'siphon-store-analytics-for-woocommerce' ) ) );
			return;
		}

		require_once SILC_WIA_PATH . 'includes/class-insights.php';

		$insight = SILC_WIA_Insights::generate_insight($question);
		
		if ( ! $insight['success'] ) {
			wp_send_json_error( array(
				'message'    => $insight['error'] ?? __( 'Failed to generate insight.', 'siphon-store-analytics-for-woocommerce' ),
				'error_code' => $insight['error_code'] ?? '',
				'question'   => $question,
			) );
			return;
		}

		// Save to insight history. Only the question, the query object and the
		// presentation config are kept: the result rows may contain customer
		// names, emails and addresses, and replaying the entry re-executes the
		// query (see SILC_WIA_Storage).
		$title  = ! empty( $insight['title'] ) ? $insight['title'] : self::derive_title( $question, $insight );
		$render = is_array( $insight['render_config'] ?? null ) ? $insight['render_config'] : array();

		SILC_WIA_Storage::append_history(
			array(
				'id'            => uniqid( 'i_' ),
				'question'      => $question,
				'title'         => $title,
				'type'          => $render['type'] ?? $insight['type'],
				'query'         => is_array( $insight['query'] ?? null ) ? $insight['query'] : array(),
				'sql_time_ms'   => $insight['sql_time_ms'] ?? 0,
				'rows_returned' => $insight['rows_returned'] ?? 0,
				'time'          => current_time( 'mysql' ),
				'chart_config'  => $render['chart_config'] ?? null,
				'list_config'   => $render['list_config'] ?? null,
				'answer_text'   => $render['answer_text'] ?? null,
			)
		);

		// Include title in response.
		$insight['title'] = $title;

		wp_send_json_success( $insight );
	}

	/**
	 * Derive a display title from the question or insight data.
	 *
	 * @param string $question The original question.
	 * @param array  $insight  The generated insight data.
	 * @return string
	 */
	private static function derive_title( string $question, array $insight ): string {
		// Use chart title if available. The chart config comes from the AI
		// response, so only a scalar can be used as the stored title.
		if ( isset( $insight['chart_config']['title'] ) && is_scalar( $insight['chart_config']['title'] ) ) {
			$chart_title = trim( (string) $insight['chart_config']['title'] );

			if ( '' !== $chart_title ) {
				return $chart_title;
			}
		}
		// Use answer_text prefix (first ~50 chars) for answer type.
		if ( isset( $insight['answer_text'] ) && is_scalar( $insight['answer_text'] ) && '' !== (string) $insight['answer_text'] ) {
			$answer_text = (string) $insight['answer_text'];
			$short       = substr( $answer_text, 0, 50 );

			return rtrim( $short, ' .' ) . ( strlen( $answer_text ) > 50 ? '...' : '' );
		}
		// Fallback: use first 60 chars of the question.
		return mb_substr( $question, 0, 60 ) . ( mb_strlen( $question ) > 60 ? '...' : '' );
	}

	/**
	 * Handle: Get insight history.
	 */
	public static function handle_get_insight_history(): void {
		if ( ! check_ajax_referer( self::NONCE_ACTION, 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed.', 'siphon-store-analytics-for-woocommerce' ) ) );
			return;
		}

		if ( ! self::verify_capability() ) {
			return;
		}

		wp_send_json_success( array(
			'history' => array_reverse( SILC_WIA_Storage::get_history() ),
		) );
	}

	/**
	 * Handle: Clear insight history.
	 */
	public static function handle_clear_insight_history(): void {
		if ( ! check_ajax_referer( self::NONCE_ACTION, 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed.', 'siphon-store-analytics-for-woocommerce' ) ) );
			return;
		}

		if ( ! self::verify_capability() ) {
			return;
		}

		SILC_WIA_Storage::clear_history();

		wp_send_json_success( array(
			'message' => __( 'Insight history cleared.', 'siphon-store-analytics-for-woocommerce' ),
		) );
	}

	/**
	 * Handle: re-execute a prepared query object without calling AI.
	 *
	 * POST params: insight (JSON envelope: { query, type, chart_config,
	 *              list_config, answer_text, title })
	 * Response: Same structure as handle_generate_insight.
	 *
	 * Only the envelope is accepted. A payload carrying a raw "sql" field —
	 * or a "result_json" from a dashboard tab opened before the upgrade — is
	 * refused with an actionable message instead of executed. The query object
	 * is re-validated by the executor: an object that was generated earlier is
	 * still untrusted when it comes back from the browser.
	 */
	public static function handle_execute_query(): void {
		if ( ! check_ajax_referer( self::NONCE_ACTION, 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed.', 'siphon-store-analytics-for-woocommerce' ) ) );
			return;
		}

		if ( ! self::verify_capability() ) {
			return;
		}

		// A non-string field (insight[], sql[]) must be rejected before it
		// reaches a string function, which would throw a TypeError on PHP 8.
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- A JSON envelope cannot be run through a text sanitizer without corrupting it; it is decoded and validated field by field in SILC_WIA_Insights::execute_query().
		$envelope = isset( $_POST['insight'] ) && is_string( $_POST['insight'] ) ? wp_unslash( $_POST['insight'] ) : '';

		if ( '' === $envelope ) {
			wp_send_json_error(
				array(
					'message'    => __( 'Missing query payload. Reload the page and run the question again.', 'siphon-store-analytics-for-woocommerce' ),
					'error_code' => 'QUERY_INVALID',
				)
			);
			return;
		}

		// json_decode() can allocate a lot of memory for a large document, so
		// an oversized envelope is refused before it is parsed.
		if ( strlen( $envelope ) > 200000 ) {
			wp_send_json_error(
				array(
					'message'    => __( 'The query payload is too large.', 'siphon-store-analytics-for-woocommerce' ),
					'error_code' => 'QUERY_INVALID',
				)
			);
			return;
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- A JSON envelope cannot be run through a text sanitizer without corrupting it; it is decoded and validated field by field in SILC_WIA_Insights::execute_query().
		$stored = json_decode( $envelope, true );

		if ( ! is_array( $stored ) ) {
			wp_send_json_error(
				array(
					'message'    => __( 'The query payload could not be read. Reload the page and run the question again.', 'siphon-store-analytics-for-woocommerce' ),
					'error_code' => 'QUERY_INVALID',
				)
			);
			return;
		}

		require_once SILC_WIA_PATH . 'includes/class-insights.php';

		$result = SILC_WIA_Insights::execute_query( $stored );

		if ( ! $result['success'] ) {
			wp_send_json_error(
				array(
					'message'    => $result['error'] ?? __( 'The query could not be executed.', 'siphon-store-analytics-for-woocommerce' ),
					'error_code' => $result['error_code'] ?? '',
				)
			);
			return;
		}

		// Ensure title is present in the response.
		if ( empty( $result['title'] ) && ! empty( $stored['title'] ) && is_string( $stored['title'] ) ) {
			$result['title'] = sanitize_text_field( $stored['title'] );
		}

		wp_send_json_success( $result );
	}
}
