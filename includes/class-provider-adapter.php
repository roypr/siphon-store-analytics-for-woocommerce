<?php
/**
 * Provider Adapter
 *
 * Keeps the custom endpoint request defaults together and detects Anthropic's
 * native Messages wire format. All other endpoints use the OpenAI-compatible
 * chat completions format.
 *
 * @package SILC_WooInsight_AI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Provider adapter class.
 */
class SILC_WIA_Provider_Adapter {

	/**
	 * Completion-limit parameter names used by the supported APIs.
	 */
	const TOKEN_PARAM_MAX_TOKENS            = 'max_tokens';
	const TOKEN_PARAM_MAX_COMPLETION_TOKENS = 'max_completion_tokens';

	/**
	 * Compatibility identifiers used by callers of the adapter.
	 */
	const PROVIDER_ANTHROPIC = 'anthropic';
	const PROVIDER_CUSTOM    = 'custom';

	/**
	 * Custom endpoint defaults.
	 *
	 * Anthropic's native Messages API is detected separately because it needs
	 * different request and response handling; this is not a provider picker.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function registry(): array {
		return array(
			self::PROVIDER_CUSTOM    => array(
				'label'                => 'Custom',
				'url'                  => '',
				'hosts'                => array(),
				'native'               => 'openai',
				'token_param'          => self::TOKEN_PARAM_MAX_TOKENS,
				'supports_temperature' => true,
				'default_model'        => '',
				'key_prefixes'         => array(),
				'key_placeholder'      => 'API key',
			),
			self::PROVIDER_ANTHROPIC => array(
				'label'                => 'Anthropic-compatible endpoint',
				'url'                  => '',
				'hosts'                => array( 'anthropic.com' ),
				'native'               => 'anthropic',
				'token_param'          => self::TOKEN_PARAM_MAX_TOKENS,
				'supports_temperature' => false,
				'default_model'        => 'claude-haiku-5-5',
				'key_prefixes'         => array(),
				'key_placeholder'      => 'API key',
			),
		);
	}

	/**
	 * Detect whether the URL uses the Anthropic Messages wire format.
	 *
	 * The explicit endpoint path takes precedence, allowing custom gateways and
	 * proxies to select either protocol. The Anthropic host is also recognized
	 * when the user enters a base URL without `/messages`.
	 *
	 * @param string $api_url API base URL or complete endpoint URL.
	 * @return string Provider slug, custom for OpenAI-compatible endpoints.
	 */
	public static function detect( string $api_url ): string {
		$path = self::endpoint_path( $api_url );

		if ( preg_match( '~/(?:chat/completions|messages)/?$~i', $path, $matches ) ) {
			return false !== stripos( $matches[0], '/messages' )
				? self::PROVIDER_ANTHROPIC
				: self::PROVIDER_CUSTOM;
		}

		$host = self::host( $api_url );

		return ( 'anthropic.com' === $host || ( strlen( $host ) > 14 && '.anthropic.com' === substr( $host, -14 ) ) )
			? self::PROVIDER_ANTHROPIC
			: self::PROVIDER_CUSTOM;
	}

	/**
	 * Retained for compatibility. API keys are no longer used to select services.
	 *
	 * @param string $api_key API key.
	 * @return string Always empty.
	 */
	public static function detect_from_key( string $api_key ): string { // phpcs:ignore VariableAnalysis.CodeAnalysis.VariableAnalysis.UnusedVariable
		return '';
	}

	/**
	 * Retained for compatibility. The endpoint is now always explicitly supplied.
	 *
	 * @param string $api_key     API key.
	 * @param string $current_url Currently configured API URL.
	 * @return string The configured URL, unchanged.
	 */
	public static function suggest_url_for_key( string $api_key, string $current_url ): string { // phpcs:ignore VariableAnalysis.CodeAnalysis.VariableAnalysis.UnusedVariable
		return $current_url;
	}

	/**
	 * Get the spec for a provider slug.
	 *
	 * @param string $provider Provider slug.
	 * @return array<string, mixed>
	 */
	public static function get_spec( string $provider ): array {
		$registry = self::registry();

		return isset( $registry[ $provider ] ) ? $registry[ $provider ] : $registry[ self::PROVIDER_CUSTOM ];
	}

	/**
	 * Get the spec for the protocol behind an API URL.
	 *
	 * @param string $api_url API base URL.
	 * @return array<string, mixed>
	 */
	public static function get( string $api_url ): array {
		return self::get_spec( self::detect( $api_url ) );
	}

	/**
	 * Get a provider's default API base URL. No named provider endpoints are
	 * supplied; callers must use the configured custom endpoint.
	 *
	 * @param string $provider Provider slug.
	 * @return string Always empty.
	 */
	public static function get_default_url( string $provider ): string { // phpcs:ignore VariableAnalysis.CodeAnalysis.VariableAnalysis.UnusedVariable
		return '';
	}

	/**
	 * Get the default model for an API URL.
	 *
	 * @param string $api_url API base URL.
	 * @return string Model id, or '' when unknown.
	 */
	public static function get_default_model( string $api_url ): string {
		$spec = self::get( $api_url );

		return (string) $spec['default_model'];
	}

	/**
	 * Whether the URL uses Anthropic's native Messages API.
	 *
	 * @param string $api_url API base URL.
	 * @return bool
	 */
	public static function is_anthropic( string $api_url ): bool {
		return self::PROVIDER_ANTHROPIC === self::detect( $api_url );
	}

	/**
	 * Custom endpoints accept arbitrary model ids; do not second-guess them.
	 *
	 * @param string $model   Model id.
	 * @param string $api_url API base URL.
	 * @return bool Always true.
	 */
	public static function model_matches_provider( string $model, string $api_url ): bool { // phpcs:ignore VariableAnalysis.CodeAnalysis.VariableAnalysis.UnusedVariable
		return true;
	}

	/**
	 * The completion-limit parameter name to send for this endpoint.
	 *
	 * @param string $api_url API base URL.
	 * @param string $model   Optional model id.
	 * @return string Parameter name.
	 */
	public static function get_token_param( string $api_url, string $model = '' ): string {
		$spec = self::get( $api_url );

		/**
		 * Filter the completion-limit parameter for an endpoint.
		 *
		 * @param string $token_param Parameter name (max_tokens|max_completion_tokens).
		 * @param string $api_url     API base URL.
		 * @param string $model       Model id.
		 */
		$token_param = (string) apply_filters( 'silc_wia_completion_token_param', (string) $spec['token_param'], $api_url, $model );

		return self::TOKEN_PARAM_MAX_COMPLETION_TOKENS === $token_param
			? self::TOKEN_PARAM_MAX_COMPLETION_TOKENS
			: self::TOKEN_PARAM_MAX_TOKENS;
	}

	/**
	 * The other completion-limit parameter name.
	 *
	 * @param string $token_param Parameter name.
	 * @return string The alternate name.
	 */
	public static function alternate_token_param( string $token_param ): string {
		return ( self::TOKEN_PARAM_MAX_COMPLETION_TOKENS === $token_param )
			? self::TOKEN_PARAM_MAX_TOKENS
			: self::TOKEN_PARAM_MAX_COMPLETION_TOKENS;
	}

	/**
	 * Whether a `temperature` value may be sent to this endpoint/model.
	 *
	 * @param string $api_url API base URL.
	 * @param string $model   Model id.
	 * @return bool
	 */
	public static function supports_temperature( string $api_url, string $model = '' ): bool {
		$spec = self::get( $api_url );

		if ( empty( $spec['supports_temperature'] ) ) {
			return false;
		}

		if ( '' !== $model && SILC_WIA_API::is_reasoning_model( $model ) ) {
			return false;
		}

		return true;
	}

	/**
	 * Build the request URL, appending a protocol path only when the user has
	 * supplied a base URL. Complete `/chat/completions` and `/messages` URLs are
	 * preserved so callers never get duplicate endpoint paths.
	 *
	 * @param string $api_url     Configured API URL.
	 * @param bool   $is_anthropic Whether the Messages wire format is in use.
	 * @return string Full request URL.
	 */
	public static function get_request_url( string $api_url, bool $is_anthropic ): string {
		$api_url = trim( $api_url );
		$parts   = preg_split( '/([?#].*)/', $api_url, 2, PREG_SPLIT_DELIM_CAPTURE );
		$path    = rtrim( (string) $parts[0], '/' );
		$suffix  = isset( $parts[1] ) ? $parts[1] : '';

		if ( preg_match( '~/(?:chat/completions|messages)$~i', $path ) ) {
			return $path . $suffix;
		}

		return $path . ( $is_anthropic ? '/messages' : '/chat/completions' ) . $suffix;
	}

	/**
	 * Repair a request body that a provider rejected over a parameter.
	 *
	 * @param array  $body  Rejected OpenAI-shaped request body.
	 * @param string $error Error message returned by the API.
	 * @return array|null Corrected body, or null when nothing can be fixed.
	 */
	public static function adapt_rejected_body( array $body, string $error ): ?array {
		if ( ! self::is_unsupported_param_error( $error ) ) {
			return null;
		}

		$changed = false;
		$blamed  = self::blamed_token_param( $error );

		if ( null !== $blamed && array_key_exists( $blamed, $body ) ) {
			$alternate          = self::alternate_token_param( $blamed );
			$body[ $alternate ] = $body[ $blamed ];
			unset( $body[ $blamed ] );
			$changed = true;
		}

		if ( isset( $body['temperature'] ) && false !== stripos( $error, 'temperature' ) ) {
			unset( $body['temperature'] );
			$changed = true;
		}

		if ( isset( $body['reasoning_effort'] ) && false !== stripos( $error, 'reasoning' ) ) {
			unset( $body['reasoning_effort'] );
			$changed = true;
		}

		return $changed ? $body : null;
	}

	/**
	 * Whether an error message says a parameter is not accepted at all.
	 *
	 * @param string $error Error message.
	 * @return bool
	 */
	private static function is_unsupported_param_error( string $error ): bool {
		$signals = array(
			'unsupported', 'not supported', 'unknown parameter', 'unrecognized',
			'unrecognised', 'unexpected', 'extra fields', 'extra inputs',
			'not allowed', 'deprecated', 'no longer supported',
		);

		foreach ( $signals as $signal ) {
			if ( false !== stripos( $error, $signal ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Work out which completion-limit parameter an error message blames.
	 *
	 * @param string $error Error message.
	 * @return string|null Blamed parameter name, or null.
	 */
	private static function blamed_token_param( string $error ): ?string {
		$pos_completion = stripos( $error, self::TOKEN_PARAM_MAX_COMPLETION_TOKENS );
		$pos_legacy     = stripos( $error, self::TOKEN_PARAM_MAX_TOKENS );

		if ( false !== $pos_completion && ( false === $pos_legacy || $pos_completion < $pos_legacy ) ) {
			return self::TOKEN_PARAM_MAX_COMPLETION_TOKENS;
		}

		if ( false !== $pos_legacy ) {
			return self::TOKEN_PARAM_MAX_TOKENS;
		}

		return null;
	}

	/**
	 * Custom-provider metadata for the settings screen.
	 *
	 * @return array<string, array{label: string, url: string, model: string, keyPlaceholder: string}>
	 */
	public static function all(): array {
		$spec = self::get_spec( self::PROVIDER_CUSTOM );

		return array(
			self::PROVIDER_CUSTOM => array(
				'label'          => (string) $spec['label'],
				'url'            => (string) $spec['url'],
				'model'          => (string) $spec['default_model'],
				'keyPlaceholder' => (string) $spec['key_placeholder'],
			),
		);
	}

	/**
	 * Extract the host from a URL.
	 *
	 * @param string $api_url API URL.
	 * @return string Lowercased host, or '' when the URL has none.
	 */
	private static function host( string $api_url ): string {
		$host = wp_parse_url( trim( $api_url ), PHP_URL_HOST );

		return is_string( $host ) ? strtolower( $host ) : '';
	}

	/**
	 * Extract the path from a URL.
	 *
	 * @param string $api_url API URL.
	 * @return string Path, or '' when the URL has none.
	 */
	private static function endpoint_path( string $api_url ): string {
		$path = wp_parse_url( trim( $api_url ), PHP_URL_PATH );

		return is_string( $path ) ? rtrim( $path, '/' ) : '';
	}
}
