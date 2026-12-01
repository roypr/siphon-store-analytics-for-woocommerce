<?php
/**
 * Structural analyzer for the supported SQL subset
 *
 * The query template is untrusted: it may come from an AI model, from the
 * browser or from stored history. Preparing its *values* says nothing about
 * its *structure*, so this class decides whether the statement is inside the
 * subset the plugin is willing to run at all.
 *
 * The subset is deliberately narrow and fails closed:
 *
 *   - Tokens only. Comments, string literals, quoted literals, multiple
 *     statements and any character outside a small allowlist are rejected
 *     before any keyword is examined, so no check below can be fooled by a
 *     value that looks like SQL.
 *   - One statement: [WITH cte, ...] SELECT ... [UNION ...] [ORDER BY ...]
 *     [LIMIT %d]. Every table reference is read from a FROM/JOIN position at
 *     every nesting level (comma joins, JOIN chains, derived tables, CTEs and
 *     subqueries included) and must be an authorized, fully prefixed table or
 *     a CTE defined earlier in the same statement. Aliases are resolved, not
 *     guessed, and a schema-qualified table name is refused outright.
 *   - Wildcard projections (SELECT *, alias.*) are rejected, because a table
 *     whitelist alone cannot say which columns a wildcard will expose.
 *   - Exactly one top-level LIMIT is required and it must be a %d
 *     placeholder, so even an aggregate query binds a real value and the row
 *     cap cannot be hidden inside a subquery.
 *
 * Everything outside the subset is an error the caller reports; there is no
 * "best effort" path that hands an unanalyzed string to the database.
 *
 * @package SILC_WooInsight_AI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Raised when a template leaves the supported subset.
 */
class SILC_WIA_SQL_Parse_Exception extends RuntimeException {}

/**
 * SQL parser/analyzer.
 */
class SILC_WIA_SQL_Parser {

	/**
	 * Token types.
	 */
	const T_WORD        = 'word';
	const T_IDENT       = 'ident';
	const T_NUMBER      = 'number';
	const T_PLACEHOLDER = 'placeholder';
	const T_PUNCT       = 'punct';
	const T_EOF         = 'eof';

	/**
	 * Statement-leading keywords, allowed by the grammar.
	 */
	const JOIN_WORDS = array(
		'JOIN', 'INNER', 'LEFT', 'RIGHT', 'CROSS',
		'NATURAL', 'STRAIGHT_JOIN', 'FULL', 'OUTER',
	);

	/**
	 * Words that end a table alias (clauses and joins).
	 */
	const ALIAS_STOP_WORDS = array(
		'SELECT', 'FROM', 'WHERE', 'GROUP', 'BY', 'HAVING', 'ORDER', 'LIMIT',
		'UNION', 'INTERSECT', 'EXCEPT', 'ON', 'USING', 'AS', 'WINDOW', 'INTO',
		'FOR', 'PROCEDURE', 'WITH', 'JOIN', 'INNER', 'LEFT', 'RIGHT', 'CROSS',
		'NATURAL', 'STRAIGHT_JOIN', 'FULL', 'OUTER',
	);

	/**
	 * SELECT modifiers consumed before the select list is examined.
	 *
	 * They are part of MySQL's SELECT syntax and must be consumed here, not
	 * left for the select-list scan: otherwise `SELECT SQL_CALC_FOUND_ROWS *`
	 * would look like a column name followed by a multiplication operator and
	 * the wildcard policy would never see the `*`.
	 */
	const SELECT_MODIFIERS = array(
		'ALL', 'DISTINCT', 'DISTINCTROW', 'HIGH_PRIORITY', 'STRAIGHT_JOIN',
		'SQL_SMALL_RESULT', 'SQL_BIG_RESULT', 'SQL_BUFFER_RESULT', 'SQL_CACHE',
		'SQL_NO_CACHE', 'SQL_CALC_FOUND_ROWS',
	);

	/**
	 * Keywords that can never appear in an accepted statement.
	 *
	 * Checked against every word and quoted identifier token, before the
	 * grammar runs, so a write statement, a second statement, a file read or
	 * a comment marker cannot be smuggled in through a clause this parser does
	 * not model.
	 */
	const FORBIDDEN_WORDS = array(
		'INSERT', 'UPDATE', 'DELETE', 'DROP', 'ALTER', 'CREATE', 'TRUNCATE',
		'REPLACE', 'RENAME', 'GRANT', 'REVOKE', 'FLUSH', 'KILL', 'RESET',
		'PURGE', 'CALL', 'EXEC', 'EXECUTE', 'PREPARE', 'DEALLOCATE', 'HANDLER',
		'LOAD', 'SET', 'INTO', 'OUTFILE', 'DUMPFILE', 'LOCK', 'UNLOCK', 'SHOW',
		'DESCRIBE', 'EXPLAIN', 'USE', 'DO', 'DATABASE', 'SCHEMA',
		'SLEEP', 'BENCHMARK', 'GET_LOCK', 'RELEASE_LOCK', 'LOAD_FILE',
		'INFORMATION_SCHEMA', 'PERFORMANCE_SCHEMA', 'MYSQL',
		'PROCEDURE', 'TRIGGER', 'EVENT',
	);

	/**
	 * Punctuation/operators the tokenizer accepts.
	 */
	const PUNCTUATION = '(),.=<>!+-*/|&^~';

	/**
	 * Tokens of the template being analyzed.
	 *
	 * @var array<int, array>
	 */
	private $tokens = array();

	/**
	 * Cursor into $tokens.
	 *
	 * @var int
	 */
	private $pos = 0;

	/**
	 * Fully prefixed table names the statement may read.
	 *
	 * @var array<int, string>
	 */
	private $allowed_tables = array();

	/**
	 * Physical tables the statement references (unique).
	 *
	 * @var array<string, bool>
	 */
	private $tables = array();

	/**
	 * CTE names defined so far (lower case).
	 *
	 * @var array<string, bool>
	 */
	private $ctes = array();

	/**
	 * Every word and quoted identifier in the template (lower case).
	 *
	 * @var array<string, bool>
	 */
	private $identifiers = array();

	/**
	 * Placeholder ordinal used by the top-level LIMIT, or null.
	 *
	 * @var int|null
	 */
	private $limit_param = null;

	/**
	 * Number of %s/%d placeholders seen by the tokenizer.
	 *
	 * @var int
	 */
	private $placeholder_count = 0;

	/**
	 * Analyze a template.
	 *
	 * @param string $template       Query template.
	 * @param array  $allowed_tables Fully prefixed table names allowed in FROM/JOIN.
	 * @return array{valid: bool, error: string, tables: array<int, string>, limit_param: int|null, identifiers: array<int, string>, placeholder_count: int}
	 */
	public static function analyze( string $template, array $allowed_tables ): array {
		$parser = new self();

		return $parser->run( $template, $allowed_tables );
	}

	/**
	 * Run the analysis and normalize failures into a result array.
	 *
	 * @param string $template       Query template.
	 * @param array  $allowed_tables Allowed table names.
	 * @return array
	 */
	private function run( string $template, array $allowed_tables ): array {
		$this->allowed_tables = array_values( $allowed_tables );

		try {
			$this->tokenize( $this->strip_trailing_semicolon( $template ) );
			$this->parse_statement( true );

			if ( ! $this->at_end() ) {
				throw new SILC_WIA_SQL_Parse_Exception(
					sprintf(
						/* translators: %s: the unexpected SQL token */
						esc_html__( 'Unsupported SQL near "%s".', 'siphon-store-analytics-for-woocommerce' ),
						esc_html($this->describe_token( $this->peek() ))
					)
				);
			}

			if ( null === $this->limit_param ) {
				throw new SILC_WIA_SQL_Parse_Exception(
					sprintf(
						/* translators: %s: SQL example of the required clause */
						esc_html__( 'The query must end with a top-level "%s" clause.', 'siphon-store-analytics-for-woocommerce' ),
						'LIMIT %d'
					)
				);
			}

			return array(
				'valid'             => true,
				'error'             => '',
				'tables'            => array_keys( $this->tables ),
				'limit_param'       => $this->limit_param,
				'identifiers'       => array_keys( $this->identifiers ),
				'placeholder_count' => $this->placeholder_count,
			);
		} catch ( SILC_WIA_SQL_Parse_Exception $exception ) {
			return array(
				'valid'             => false,
				'error'             => $exception->getMessage(),
				'tables'            => array(),
				'limit_param'       => null,
				'identifiers'       => array(),
				'placeholder_count' => $this->placeholder_count,
			);
		} catch ( Throwable $exception ) {
			// Anything else is unexpected, and an unexpected failure in the
			// analyzer must reject the query rather than escape it.
			return array(
				'valid'             => false,
				'error'             => __( 'The query could not be analyzed and was rejected.', 'siphon-store-analytics-for-woocommerce' ),
				'tables'            => array(),
				'limit_param'       => null,
				'identifiers'       => array(),
				'placeholder_count' => $this->placeholder_count,
			);
		}
	}

	// ----------------------------------------------------------------------- //
	//  TOKENIZER
	// ----------------------------------------------------------------------- //

	/**
	 * Remove one trailing semicolon.
	 *
	 * A terminator the client added is harmless; any other semicolon is caught
	 * by the tokenizer as a second statement.
	 *
	 * @param string $template Query template.
	 * @return string
	 */
	private function strip_trailing_semicolon( string $template ): string {
		$template = rtrim( $template, " \t\n\r\0\x0B" );

		if ( '' !== $template && ';' === substr( $template, -1 ) ) {
			$template = rtrim( substr( $template, 0, -1 ), " \t\n\r\0\x0B" );
		}

		return $template;
	}

	/**
	 * Split the template into typed tokens.
	 *
	 * @param string $template Query template.
	 * @return void
	 */
	private function tokenize( string $template ): void {
		$length = strlen( $template );
		$index  = 0;

		while ( $index < $length ) {
			$char = $template[ $index ];
			$next = ( $index + 1 ) < $length ? $template[ $index + 1 ] : '';

			if ( preg_match( '/\s/', $char ) ) {
				$index++;
				continue;
			}

			if ( '/' === $char && '*' === $next ) {
				throw new SILC_WIA_SQL_Parse_Exception( esc_html__( 'SQL comments are not supported.', 'siphon-store-analytics-for-woocommerce' ) );
			}

			if ( '#' === $char ) {
				throw new SILC_WIA_SQL_Parse_Exception( esc_html__( 'SQL comments are not supported.', 'siphon-store-analytics-for-woocommerce' ) );
			}

			if ( '-' === $char && '-' === $next ) {
				throw new SILC_WIA_SQL_Parse_Exception( esc_html__( 'SQL comments are not supported.', 'siphon-store-analytics-for-woocommerce' ) );
			}

			if ( "'" === $char || '"' === $char ) {
				throw new SILC_WIA_SQL_Parse_Exception(
					sprintf(
						/* translators: %s: the placeholder syntax to use instead of a literal */
						esc_html__( 'String literals are not allowed in a query template. Use a %s parameter instead.', 'siphon-store-analytics-for-woocommerce' ),
						'%s'
					)
				);
			}

			if ( '`' === $char ) {
				$end = strpos( $template, '`', $index + 1 );

				if ( false === $end ) {
					throw new SILC_WIA_SQL_Parse_Exception( esc_html__( 'Unterminated quoted identifier.', 'siphon-store-analytics-for-woocommerce' ) );
				}

				$value = substr( $template, $index + 1, $end - $index - 1 );

				if ( '' === $value || ! preg_match( '/^[A-Za-z0-9_$]+$/', $value ) ) {
					throw new SILC_WIA_SQL_Parse_Exception(
						esc_html__( 'Unsupported quoted identifier.', 'siphon-store-analytics-for-woocommerce' )
					);
				}

				$this->add_identifier( $value );
				$this->tokens[] = array(
					'type'  => self::T_IDENT,
					'value' => $value,
					'upper' => strtoupper( $value ),
				);

				$index = $end + 1;
				continue;
			}

			if ( '%' === $char ) {
				if ( 's' === $next || 'd' === $next ) {
					$this->tokens[] = array(
						'type'    => self::T_PLACEHOLDER,
						'value'   => '%' . $next,
						'ordinal' => $this->placeholder_count,
					);
					$this->placeholder_count++;
					$index += 2;
					continue;
				}

				if ( '%' === $next ) {
					// The modulo operator, which $wpdb->prepare() turns back
					// into a single '%'.
					$this->tokens[] = array(
						'type'  => self::T_PUNCT,
						'value' => '%%',
					);
					$index += 2;
					continue;
				}

				throw new SILC_WIA_SQL_Parse_Exception(
					sprintf(
						/* translators: 1: the unsupported placeholder specifier, 2: literal %s, 3: literal %d */
						esc_html__( 'Unsupported placeholder "%1$s". Only %2$s, %3$s and a literal percent sign are allowed.', 'siphon-store-analytics-for-woocommerce' ),
						esc_html('' === $next ? ' ' : $next),
						'%s',
						'%d'
					)
				);
			}

			if ( preg_match( '/[0-9]/', $char ) ) {
				if ( ! preg_match( '/\G[0-9]+(?:\.[0-9]+)?/', $template, $matches, 0, $index ) ) {
					throw new SILC_WIA_SQL_Parse_Exception( esc_html__( 'Malformed numeric literal.', 'siphon-store-analytics-for-woocommerce' ) );
				}

				$number = $matches[0];
				$index += strlen( $number );

				// 0x1f, 1e10, 12abc: forms a naive numeric read would
				// misrepresent, so they are refused rather than guessed at.
				if ( $index < $length && preg_match( '/[A-Za-z0-9_.$]/', $template[ $index ] ) ) {
					throw new SILC_WIA_SQL_Parse_Exception( esc_html__( 'Malformed numeric literal.', 'siphon-store-analytics-for-woocommerce' ) );
				}

				$this->tokens[] = array(
					'type'  => self::T_NUMBER,
					'value' => $number,
				);
				continue;
			}

			if ( preg_match( '/[A-Za-z_]/', $char ) ) {
				preg_match( '/\G[A-Za-z0-9_$]+/', $template, $matches, 0, $index );

				$word  = $matches[0];
				$index += strlen( $word );
				$upper = strtoupper( $word );

				if ( in_array( $upper, self::FORBIDDEN_WORDS, true ) ) {
					throw new SILC_WIA_SQL_Parse_Exception(
						sprintf(
							/* translators: %s: forbidden SQL keyword */
							esc_html__( 'Query contains a forbidden keyword: %s', 'siphon-store-analytics-for-woocommerce' ),
							esc_html($upper)
						)
					);
				}

				$this->identifiers[ strtolower( $word ) ] = true;
				$this->tokens[] = array(
					'type'  => self::T_WORD,
					'value' => $word,
					'upper' => $upper,
				);
				continue;
			}

			if ( false !== strpos( self::PUNCTUATION, $char ) ) {
				// "expr.*" is a wildcard projection wherever it appears —
				// comma-joined alias, parenthesised expression, function
				// argument — so it is refused here rather than in the
				// select-list check, which only sees one clause at a time.
				if ( '*' === $char && $this->ends_with_qualifier() ) {
					throw new SILC_WIA_SQL_Parse_Exception(
						esc_html__( 'Wildcard columns (alias.*) are not allowed; list the columns explicitly.', 'siphon-store-analytics-for-woocommerce' )
					);
				}

				$this->tokens[] = array(
					'type'  => self::T_PUNCT,
					'value' => $char,
				);
				$index++;
				continue;
			}

			if ( ';' === $char ) {
				throw new SILC_WIA_SQL_Parse_Exception( esc_html__( 'Multi-statement queries are not allowed.', 'siphon-store-analytics-for-woocommerce' ) );
			}

			throw new SILC_WIA_SQL_Parse_Exception(
				sprintf(
					/* translators: %s: the unsupported character */
					esc_html__( 'Unsupported character "%s" in query.', 'siphon-store-analytics-for-woocommerce' ),
					esc_html($char)
				)
			);
		}

		$this->tokens[] = array(
			'type'  => self::T_EOF,
			'value' => '',
		);
	}

	/**
	 * Record an identifier and apply the forbidden-keyword policy to it.
	 *
	 * @param string $value Identifier without quotes.
	 * @return void
	 */
	private function add_identifier( string $value ): void {
		$upper = strtoupper( $value );

		if ( in_array( $upper, self::FORBIDDEN_WORDS, true ) ) {
			throw new SILC_WIA_SQL_Parse_Exception(
				sprintf(
					/* translators: %s: forbidden SQL keyword */
					esc_html__( 'Query contains a forbidden keyword: %s', 'siphon-store-analytics-for-woocommerce' ),
					esc_html($upper)
				)
			);
		}

		$this->identifiers[ strtolower( $value ) ] = true;
	}

	// ----------------------------------------------------------------------- //
	//  STATEMENT / CLAUSE GRAMMAR
	// ----------------------------------------------------------------------- //

	/**
	 * Parse one complete SELECT statement.
	 *
	 * @param bool $top_level Whether this is the outer statement (needs a LIMIT).
	 * @return void
	 */
	private function parse_statement( bool $top_level ): void {
		if ( $this->is_word( 'WITH' ) ) {
			$this->parse_ctes();
		}

		$this->parse_select_core();

		while ( $this->is_word( 'UNION' ) || $this->is_word( 'INTERSECT' ) || $this->is_word( 'EXCEPT' ) ) {
			$this->advance();

			if ( $this->is_word( 'ALL' ) || $this->is_word( 'DISTINCT' ) ) {
				$this->advance();
			}

			$this->parse_select_core();
		}

		if ( $this->is_word( 'ORDER' ) ) {
			$this->advance();
			$this->expect_word( 'BY' );
			$this->scan_expression( array( 'LIMIT', 'OFFSET', 'FOR', 'INTO', 'PROCEDURE' ) );
		}

		if ( $this->is_word( 'LIMIT' ) ) {
			$this->advance();
			$token = $this->peek();

			if ( self::T_PLACEHOLDER !== $token['type'] || '%d' !== $token['value'] ) {
				throw new SILC_WIA_SQL_Parse_Exception(
					sprintf(
						/* translators: %s: SQL example of the required clause */
						esc_html__( 'The row limit must use an integer placeholder, for example "%s".', 'siphon-store-analytics-for-woocommerce' ),
						'LIMIT %d'
					)
				);
			}

			$this->advance();

			if ( $this->is_punct( ',' ) || $this->is_word( 'OFFSET' ) ) {
				throw new SILC_WIA_SQL_Parse_Exception( esc_html__( 'LIMIT offsets are not supported.', 'siphon-store-analytics-for-woocommerce' ) );
			}

			if ( $top_level ) {
				$this->limit_param = (int) $token['ordinal'];
			}
		} elseif ( $top_level ) {
			throw new SILC_WIA_SQL_Parse_Exception(
				sprintf(
						/* translators: %s: SQL example of the required clause */
						esc_html__( 'The query must end with a top-level "%s" clause.', 'siphon-store-analytics-for-woocommerce' ),
						'LIMIT %d'
					)
			);
		}
	}

	/**
	 * Parse the CTE list of a WITH statement.
	 *
	 * Only non-recursive CTEs are supported: a recursive one can reference a
	 * CTE that is not fully defined yet, which the table/alias resolution here
	 * deliberately does not model.
	 *
	 * @return void
	 */
	private function parse_ctes(): void {
		$this->expect_word( 'WITH' );

		if ( $this->is_word( 'RECURSIVE' ) ) {
			throw new SILC_WIA_SQL_Parse_Exception( esc_html__( 'Recursive CTEs are not supported.', 'siphon-store-analytics-for-woocommerce' ) );
		}

		do {
			$name = $this->next();

			if ( ! $this->is_name_token( $name ) ) {
				throw new SILC_WIA_SQL_Parse_Exception( esc_html__( 'Expected a CTE name.', 'siphon-store-analytics-for-woocommerce' ) );
			}

			if ( $this->is_punct( '(' ) ) {
				$this->advance();

				do {
					$column = $this->next();

					if ( ! $this->is_name_token( $column ) ) {
						throw new SILC_WIA_SQL_Parse_Exception( esc_html__( 'Expected a CTE column name.', 'siphon-store-analytics-for-woocommerce' ) );
					}
				} while ( $this->match_punct( ',' ) );

				$this->expect_punct( ')' );
			}

			$this->expect_word( 'AS' );
			$this->expect_punct( '(' );
			$this->parse_statement( false );
			$this->expect_punct( ')' );

			// Only visible to the statements that follow it.
			$this->ctes[ strtolower( $name['value'] ) ] = true;
		} while ( $this->match_punct( ',' ) );
	}

	/**
	 * Parse the clauses of one SELECT core.
	 *
	 * ORDER BY and LIMIT belong to the statement (so a UNION is limited as a
	 * whole) and are consumed by parse_statement().
	 *
	 * @return void
	 */
	private function parse_select_core(): void {
		$this->expect_word( 'SELECT' );

		// Consume every SELECT modifier (DISTINCT, SQL_CALC_FOUND_ROWS, ...) so
		// the select-list scan starts at the first real projection token.
		while ( $this->is_select_modifier() ) {
			$this->advance();
		}

		$select_stops = array( 'FROM', 'WHERE', 'GROUP', 'HAVING', 'UNION', 'INTERSECT', 'EXCEPT', 'ORDER', 'LIMIT', 'WINDOW', 'INTO', 'PROCEDURE', 'FOR' );
		$this->scan_expression( $select_stops, true );

		if ( $this->is_word( 'FROM' ) ) {
			$this->advance();
			$this->parse_from_clause();
		}

		$tail_stops = array( 'GROUP', 'HAVING', 'UNION', 'INTERSECT', 'EXCEPT', 'ORDER', 'LIMIT', 'WINDOW', 'INTO', 'PROCEDURE', 'FOR' );

		if ( $this->is_word( 'WHERE' ) ) {
			$this->advance();
			$this->scan_expression( $tail_stops );
		}

		if ( $this->is_word( 'GROUP' ) ) {
			$this->advance();
			$this->expect_word( 'BY' );
			$this->scan_expression( array( 'HAVING', 'UNION', 'INTERSECT', 'EXCEPT', 'ORDER', 'LIMIT', 'WINDOW', 'INTO', 'PROCEDURE', 'FOR' ) );
		}

		if ( $this->is_word( 'HAVING' ) ) {
			$this->advance();
			$this->scan_expression( array( 'UNION', 'INTERSECT', 'EXCEPT', 'ORDER', 'LIMIT', 'WINDOW', 'INTO', 'PROCEDURE', 'FOR' ) );
		}
	}

	/**
	 * Parse the FROM clause: comma joins, JOIN chains and their ON/USING.
	 *
	 * Every table factor goes through parse_table_factor(), so a comma-joined
	 * table after an aliased one is analyzed exactly like a JOINed one.
	 *
	 * @return void
	 */
	private function parse_from_clause(): void {
		$this->parse_table_factor();

		while ( true ) {
			if ( $this->match_punct( ',' ) ) {
				$this->parse_table_factor();
				continue;
			}

			if ( $this->is_join_start() ) {
				$this->parse_join_operator();
				$this->parse_table_factor();

				if ( $this->is_word( 'ON' ) ) {
					$this->advance();
					$this->scan_expression(
						array( 'WHERE', 'GROUP', 'HAVING', 'ORDER', 'LIMIT', 'UNION', 'INTERSECT', 'EXCEPT', 'USING', 'WINDOW', 'INTO', 'PROCEDURE', 'FOR', 'JOIN', 'INNER', 'LEFT', 'RIGHT', 'CROSS', 'NATURAL', 'STRAIGHT_JOIN', 'FULL', 'OUTER' )
					);
				} elseif ( $this->is_word( 'USING' ) ) {
					$this->advance();
					$this->expect_punct( '(' );

					do {
						$column = $this->next();

						if ( ! $this->is_name_token( $column ) ) {
							throw new SILC_WIA_SQL_Parse_Exception( esc_html__( 'Expected a column name after USING.', 'siphon-store-analytics-for-woocommerce' ) );
						}
					} while ( $this->match_punct( ',' ) );

					$this->expect_punct( ')' );
				}

				continue;
			}

			break;
		}
	}

	/**
	 * Consume a JOIN operator, including its modifiers.
	 *
	 * @return void
	 */
	private function parse_join_operator(): void {
		$guard = 0;

		while ( ! $this->is_word( 'JOIN' ) ) {
			$token = $this->peek();

			if ( self::T_WORD !== $token['type'] || ! in_array( $token['upper'], self::JOIN_WORDS, true ) || $guard > 2 ) {
				throw new SILC_WIA_SQL_Parse_Exception( esc_html__( 'Unsupported join syntax.', 'siphon-store-analytics-for-woocommerce' ) );
			}

			$this->advance();
			$guard++;
		}

		$this->advance();
	}

	/**
	 * Parse one table factor: physical table, CTE or derived table.
	 *
	 * @return void
	 */
	private function parse_table_factor(): void {
		if ( $this->is_punct( '(' ) ) {
			$this->advance();

			if ( ! $this->is_word( 'SELECT' ) && ! $this->is_word( 'WITH' ) ) {
				throw new SILC_WIA_SQL_Parse_Exception( esc_html__( 'Parenthesized table references are not supported.', 'siphon-store-analytics-for-woocommerce' ) );
			}

			$this->parse_statement( false );
			$this->expect_punct( ')' );
			$this->parse_optional_alias( true );

			return;
		}

		$name = $this->next();

		if ( ! $this->is_name_token( $name ) ) {
			throw new SILC_WIA_SQL_Parse_Exception( esc_html__( 'Expected a table name.', 'siphon-store-analytics-for-woocommerce' ) );
		}

		if ( $this->is_punct( '.' ) ) {
			throw new SILC_WIA_SQL_Parse_Exception( esc_html__( 'Schema-qualified table names are not supported.', 'siphon-store-analytics-for-woocommerce' ) );
		}

		$this->record_table( $name['value'] );
		$this->parse_optional_alias( false );
	}

	/**
	 * Consume an optional (or required) table alias.
	 *
	 * @param bool $required Whether the factor must be aliased (derived tables).
	 * @return void
	 */
	private function parse_optional_alias( bool $required ): void {
		if ( $this->is_word( 'AS' ) ) {
			$this->advance();
			$alias = $this->next();

			if ( ! $this->is_name_token( $alias ) ) {
				throw new SILC_WIA_SQL_Parse_Exception( esc_html__( 'Expected a table alias.', 'siphon-store-analytics-for-woocommerce' ) );
			}

			return;
		}

		$token = $this->peek();

		if ( $this->is_name_token( $token ) && ( self::T_IDENT === $token['type'] || ! in_array( $token['upper'], self::ALIAS_STOP_WORDS, true ) ) ) {
			$this->advance();

			return;
		}

		if ( $required ) {
			throw new SILC_WIA_SQL_Parse_Exception( esc_html__( 'A derived table must have an alias.', 'siphon-store-analytics-for-woocommerce' ) );
		}
	}

	/**
	 * Authorize and record a table reference.
	 *
	 * @param string $name Table or CTE name as written.
	 * @return void
	 */
	private function record_table( string $name ): void {
		$lower = strtolower( $name );

		if ( isset( $this->ctes[ $lower ] ) ) {
			return;
		}

		if ( in_array( $name, $this->allowed_tables, true ) ) {
			$this->tables[ $name ] = true;

			return;
		}

		throw new SILC_WIA_SQL_Parse_Exception(
			sprintf(
				/* translators: %s: table name */
				esc_html__( 'Unauthorized table reference: %s', 'siphon-store-analytics-for-woocommerce' ),
				esc_html($name)
			)
		);
	}

	// ----------------------------------------------------------------------- //
	//  EXPRESSIONS
	// ----------------------------------------------------------------------- //

	/**
	 * Scan an expression region.
	 *
	 * Expressions are not parsed into a tree: the plugin never rewrites them.
	 * They are scanned so that nested subqueries are analyzed by the same
	 * grammar, parentheses stay balanced, and the region ends where the next
	 * clause begins.
	 *
	 * @param array $stops       Keyword stops at this level.
	 * @param bool  $select_list Whether this is a select list (split on commas
	 *                           and apply the wildcard policy).
	 * @return void
	 */
	private function scan_expression( array $stops, bool $select_list = false ): void {
		$items   = array();
		$current = array();

		while ( ! $this->at_end() ) {
			if ( $this->is_stop_word( $stops ) ) {
				break;
			}

			if ( $this->is_punct( ')' ) ) {
				break;
			}

			if ( $this->is_punct( '(' ) ) {
				$this->advance();

				if ( $this->is_word( 'SELECT' ) || $this->is_word( 'WITH' ) ) {
					$this->parse_statement( false );
					$this->expect_punct( ')' );
				} else {
					$this->scan_expression( array( ')' ) );
					$this->expect_punct( ')' );
				}

				$current[] = array( 'type' => 'group' );
				continue;
			}

			if ( $select_list && $this->is_punct( ',' ) ) {
				$this->advance();
				$items[] = $current;
				$current = array();
				continue;
			}

			$current[] = $this->next();
		}

		if ( $select_list ) {
			$items[] = $current;
			$this->check_select_items( $items );
		}
	}

	/**
	 * Apply the wildcard policy to a select list.
	 *
	 * A table whitelist cannot say which columns a wildcard exposes, so only
	 * named columns (and aggregate expressions such as COUNT(*)) are accepted.
	 * The `alias.*` form is already refused by the tokenizer, which sees every
	 * nesting level; this check covers the bare `*` that only makes sense at
	 * the start of a projection.
	 *
	 * @param array $items Select-list items, each a token array.
	 * @return void
	 */
	private function check_select_items( array $items ): void {
		foreach ( $items as $item ) {
			if ( empty( $item ) ) {
				throw new SILC_WIA_SQL_Parse_Exception( esc_html__( 'Empty select list item.', 'siphon-store-analytics-for-woocommerce' ) );
			}

			$first = $item[0];

			if ( self::T_PUNCT === $first['type'] && '*' === $first['value'] ) {
				throw new SILC_WIA_SQL_Parse_Exception( esc_html__( 'Wildcard projections (SELECT *) are not allowed; list the columns explicitly.', 'siphon-store-analytics-for-woocommerce' ) );
			}

			$count = count( $item );

			for ( $i = 1; $i < $count; $i++ ) {
				$token = $item[ $i ];

				if ( self::T_PUNCT !== $token['type'] || '*' !== $token['value'] ) {
					continue;
				}

				$previous = $item[ $i - 1 ];

				if ( self::T_PUNCT === $previous['type'] && '.' === $previous['value'] ) {
					throw new SILC_WIA_SQL_Parse_Exception( esc_html__( 'Wildcard columns (alias.*) are not allowed; list the columns explicitly.', 'siphon-store-analytics-for-woocommerce' ) );
				}
			}
		}
	}

	// ----------------------------------------------------------------------- //
	//  TOKEN HELPERS
	// ----------------------------------------------------------------------- //

	/**
	 * Current token.
	 *
	 * @return array
	 */
	private function peek(): array {
		return $this->tokens[ $this->pos ];
	}

	/**
	 * Consume and return the current token.
	 *
	 * @return array
	 */
	private function next(): array {
		$token = $this->peek();

		if ( self::T_EOF !== $token['type'] ) {
			$this->pos++;
		}

		return $token;
	}

	/**
	 * Consume the current token.
	 *
	 * @return void
	 */
	private function advance(): void {
		$this->next();
	}

	/**
	 * Whether the cursor is at the end of the token stream.
	 *
	 * @return bool
	 */
	private function at_end(): bool {
		return self::T_EOF === $this->peek()['type'];
	}

	/**
	 * Whether the current token is a given keyword.
	 *
	 * @param string $keyword Upper-case keyword.
	 * @return bool
	 */
	private function is_word( string $keyword ): bool {
		$token = $this->peek();

		return self::T_WORD === $token['type'] && $keyword === $token['upper'];
	}

	/**
	 * Whether the most recently tokenized token is a "." qualifier.
	 *
	 * Used while tokenizing: a `*` right after a `.` is a wildcard column
	 * (`alias.*`), never a multiplication operator.
	 *
	 * @return bool
	 */
	private function ends_with_qualifier(): bool {
		$count = count( $this->tokens );

		if ( 0 === $count ) {
			return false;
		}

		$last = $this->tokens[ $count - 1 ];

		return self::T_PUNCT === $last['type'] && '.' === $last['value'];
	}

	/**
	 * Whether the current token is a SELECT modifier.
	 *
	 * @return bool
	 */
	private function is_select_modifier(): bool {
		$token = $this->peek();

		return self::T_WORD === $token['type'] && in_array( $token['upper'], self::SELECT_MODIFIERS, true );
	}

	/**
	 * Whether the current token is a given punctuation value.
	 *
	 * @param string $value Punctuation.
	 * @return bool
	 */
	private function is_punct( string $value ): bool {
		$token = $this->peek();

		return self::T_PUNCT === $token['type'] && $value === $token['value'];
	}

	/**
	 * Whether the current token is any of the given keywords.
	 *
	 * @param array $keywords Upper-case keywords.
	 * @return bool
	 */
	private function is_stop_word( array $keywords ): bool {
		$token = $this->peek();

		return self::T_WORD === $token['type'] && in_array( $token['upper'], $keywords, true );
	}

	/**
	 * Consume a keyword if present.
	 *
	 * @param string $keyword Upper-case keyword.
	 * @return bool Whether it was consumed.
	 */
	private function match_word( string $keyword ): bool {
		if ( ! $this->is_word( $keyword ) ) {
			return false;
		}

		$this->advance();

		return true;
	}

	/**
	 * Consume a keyword or fail.
	 *
	 * @param string $keyword Upper-case keyword.
	 * @return void
	 */
	private function expect_word( string $keyword ): void {
		if ( ! $this->match_word( $keyword ) ) {
			throw new SILC_WIA_SQL_Parse_Exception(
				sprintf(
					/* translators: 1: expected token, 2: the token that was found */
					esc_html__( 'Expected "%1$s" but found "%2$s".', 'siphon-store-analytics-for-woocommerce' ),
					esc_html($keyword),
					esc_html($this->describe_token( $this->peek() ))
				)
			);
		}
	}

	/**
	 * Consume punctuation if present.
	 *
	 * @param string $value Punctuation.
	 * @return bool Whether it was consumed.
	 */
	private function match_punct( string $value ): bool {
		if ( ! $this->is_punct( $value ) ) {
			return false;
		}

		$this->advance();

		return true;
	}

	/**
	 * Consume punctuation or fail.
	 *
	 * @param string $value Punctuation.
	 * @return void
	 */
	private function expect_punct( string $value ): void {
		if ( ! $this->match_punct( $value ) ) {
			throw new SILC_WIA_SQL_Parse_Exception(
				sprintf(
					/* translators: 1: expected token, 2: the token that was found */
					esc_html__( 'Expected "%1$s" but found "%2$s".', 'siphon-store-analytics-for-woocommerce' ),
					esc_html($value),
					esc_html($this->describe_token( $this->peek() ))
				)
			);
		}
	}

	/**
	 * Whether the current token can be a table, alias or column name.
	 *
	 * @param array $token Token.
	 * @return bool
	 */
	private function is_name_token( array $token ): bool {
		return self::T_WORD === $token['type'] || self::T_IDENT === $token['type'];
	}

	/**
	 * Whether a JOIN operator starts at the cursor.
	 *
	 * @return bool
	 */
	private function is_join_start(): bool {
		$token = $this->peek();

		return self::T_WORD === $token['type'] && in_array( $token['upper'], self::JOIN_WORDS, true );
	}

	/**
	 * Human-readable token value for error messages.
	 *
	 * @param array $token Token.
	 * @return string
	 */
	private function describe_token( array $token ): string {
		if ( self::T_EOF === $token['type'] ) {
			return __( 'end of query', 'siphon-store-analytics-for-woocommerce' );
		}

		return (string) $token['value'];
	}
}
