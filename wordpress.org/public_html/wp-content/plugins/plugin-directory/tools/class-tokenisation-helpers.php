<?php
namespace WordPressdotorg\Plugin_Directory\Tools;

use PhpToken;

/**
 * PHP source tokenisation helpers used by the importer to detect calls to
 * specific functions and extract their literal-string arguments.
 *
 * @package WordPressdotorg\Plugin_Directory\Tools
 */
class Tokenisation_Helpers {

	/**
	 * Function names whose first positional argument is treated as the wrapped
	 * literal-string value. Compared case-insensitively (PHP function-name rules).
	 */
	private const TRANSLATION_FUNCTIONS = [
		'__',
		'_e',
		'_x',
		'_ex',
		'_n',
		'_nx',
		'esc_html__',
		'esc_html_e',
		'esc_html_x',
		'esc_attr__',
		'esc_attr_e',
		'esc_attr_x',
		'translate',
		'translate_with_gettext_context',
	];

	/**
	 * Single-entry cache so back-to-back calls against the same source (e.g.
	 * scanning a file for two related function names) reuse the token stream.
	 */
	private static ?string $cached_contents = null;
	private static array $cached_tokens = [];

	/**
	 * Find calls to `$function_name` in PHP source and return structured arg
	 * values for each call.
	 *
	 * Each entry is a positional list of resolved arg values where each value
	 * is one of:
	 *   - string  literal-string value (bare, or unwrapped from a recognised
	 *             i18n function call like `__()`, `_x()`, `esc_html__()`)
	 *   - array   inline `array(...)` / `[...]` literal, recursively resolved
	 *             (only string-keyed entries are returned; values follow the
	 *             same string|array|null contract)
	 *   - null    any other expression (variable, class const, method call,
	 *             concat, non-i18n wrapper, etc.)
	 *
	 * Calls inside comments, string literals, declarations, method/static-method
	 * accesses, and constructor mismatches are ignored.
	 *
	 * @param string $contents      PHP source code.
	 * @param string $function_name Function name to match. Prefix with `'new '`
	 *                              for a constructor (e.g. `'new WP_Block_Type'`),
	 *                              or with `'->'` for an instance method call
	 *                              (e.g. `'->register'`).
	 * @return array[] One entry per matched call.
	 */
	public static function find_function_calls( string $contents, string $function_name ): array {
		// Cheap early-out: skip tokenisation entirely when the source can't
		// contain the call. `stripos()` covers both `name(` and `\name(` forms.
		$bare_needle = preg_replace( '/^(?:new |->)/', '', $function_name );
		if ( false === stripos( $contents, $bare_needle ) ) {
			return [];
		}

		$tokens = self::tokenise( $contents );
		$calls  = [];
		foreach ( self::walk_calls( $tokens, $function_name ) as $arg_tokens_per_call ) {
			$calls[] = array_map(
				static fn( array $arg_tokens ) => self::resolve_value( $arg_tokens ),
				$arg_tokens_per_call
			);
		}
		return $calls;
	}

	/**
	 * Find the callbacks that PHP source hooks to an action with `add_action()`.
	 *
	 * Callbacks given by name (`'fn'`, `'Class::method'`, `[ $obj, 'method' ]`,
	 * `name(...)`) are returned by their function or method name. Inline
	 * closures and arrow functions are not named, so calls to `$methods` on
	 * their first parameter (e.g. `$registry->register( ... )`) are returned
	 * instead.
	 *
	 * @param string   $contents PHP source code.
	 * @param string   $hook     Action name.
	 * @param string[] $methods  Lowercase method names to look for on an inline callback's first parameter.
	 * @return array {
	 *     @type string[] $names Lowercase function or method names, without class or namespace.
	 *     @type array    $calls Method name => list of calls, each a list of resolved args (see find_function_calls()).
	 * }
	 */
	public static function find_hook_callbacks( string $contents, string $hook, array $methods ): array {
		$found = [
			'names' => [],
			'calls' => [],
		];
		if ( false === stripos( $contents, $hook ) ) {
			return $found;
		}

		foreach ( self::walk_calls( self::tokenise( $contents ), 'add_action' ) as $args ) {
			if ( count( $args ) < 2 || self::resolve_value( $args[0] ) !== $hook ) {
				continue;
			}

			$callback = $args[1];
			$index    = T_STATIC === $callback[0]->id ? 1 : 0;
			if ( isset( $callback[ $index ] ) && in_array( $callback[ $index ]->id, [ T_FUNCTION, T_FN ], true ) ) {
				$function = self::parse_function( $callback, $index, count( $callback ) );
				if ( $function && null !== $function['param'] ) {
					$calls = self::method_calls_on( $callback, $function['param'], $function['start'], $function['end'], $methods );
					foreach ( $calls as $method => $method_calls ) {
						$found['calls'][ $method ] = array_merge( $found['calls'][ $method ] ?? [], $method_calls );
					}
				}
				continue;
			}

			$name = self::callable_name( $callback );
			if ( null !== $name ) {
				$found['names'][] = $name;
			}
		}

		return $found;
	}

	/**
	 * Find calls to `$methods` on the first parameter of each named function
	 * or method declared in PHP source.
	 *
	 * For `function cb( $registry ) { $registry->register( 'id', [] ); }` that
	 * is `[ 'cb' => [ 'register' => [ [ 'id', [] ] ] ] ]`. Functions without
	 * such calls are left out.
	 *
	 * @param string   $contents PHP source code.
	 * @param string[] $methods  Lowercase method names.
	 * @return array Lowercase function or method name => method name => list of calls.
	 */
	public static function find_parameter_method_calls( string $contents, array $methods ): array {
		$found = [];

		$mentions_method = false;
		foreach ( $methods as $method ) {
			if ( false !== stripos( $contents, $method ) ) {
				$mentions_method = true;
				break;
			}
		}
		if ( ! $mentions_method ) {
			return $found;
		}

		$tokens = self::tokenise( $contents );
		$count  = count( $tokens );
		for ( $i = 0; $i < $count; $i++ ) {
			if ( T_FUNCTION !== $tokens[ $i ]->id ) {
				continue;
			}

			// Named declarations only; closures have no name to hook by.
			$name = self::next_significant_index( $tokens, $i + 1 );
			if ( null !== $name && $tokens[ $name ]->is( '&' ) ) {
				$name = self::next_significant_index( $tokens, $name + 1 );
			}
			if ( null === $name || T_STRING !== $tokens[ $name ]->id ) {
				continue;
			}

			$function = self::parse_function( $tokens, $i, $count );
			if ( ! $function || null === $function['param'] ) {
				continue;
			}

			$key = strtolower( $tokens[ $name ]->text );
			foreach ( self::method_calls_on( $tokens, $function['param'], $function['start'], $function['end'], $methods ) as $method => $method_calls ) {
				$found[ $key ][ $method ] = array_merge( $found[ $key ][ $method ] ?? [], $method_calls );
			}
		}

		return $found;
	}

	/**
	 * Read a function, closure or arrow function from its `function` or `fn` token.
	 *
	 * @param PhpToken[] $tokens Tokens to read from.
	 * @param int        $index  Index of the `function` or `fn` token.
	 * @param int        $end    Index to stop searching at (exclusive).
	 * @return array{param: ?string, start: int, end: int}|null The first parameter's
	 *         variable name and the body's token range, or null when there is no body.
	 */
	private static function parse_function( array $tokens, int $index, int $end ): ?array {
		$is_arrow = T_FN === $tokens[ $index ]->id;

		$open = self::next_significant_index( $tokens, $index + 1 );
		if ( null !== $open && $tokens[ $open ]->is( '&' ) ) {
			$open = self::next_significant_index( $tokens, $open + 1 );
		}
		if ( null !== $open && T_STRING === $tokens[ $open ]->id ) {
			$open = self::next_significant_index( $tokens, $open + 1 );
		}
		if ( null === $open || $open >= $end || ! $tokens[ $open ]->is( '(' ) ) {
			return null;
		}

		$close = self::matching_index( $tokens, $open, $end );
		if ( null === $close ) {
			return null;
		}

		// The first parameter's variable, skipping its type.
		$param = null;
		for ( $p = $open + 1; $p < $close; $p++ ) {
			if ( T_VARIABLE === $tokens[ $p ]->id ) {
				$param = $tokens[ $p ]->text;
				break;
			}
			if ( $tokens[ $p ]->is( ',' ) ) {
				break;
			}
		}

		for ( $p = $close + 1; $p < $end; $p++ ) {
			$token = $tokens[ $p ];
			if ( $is_arrow ) {
				if ( T_DOUBLE_ARROW === $token->id ) {
					return [
						'param' => $param,
						'start' => $p + 1,
						'end'   => $end,
					];
				}
				continue;
			}

			if ( $token->is( ';' ) ) {
				// Abstract or interface method.
				return null;
			}
			if ( $token->is( '(' ) ) {
				// A closure's `use ( ... )` list.
				$p = self::matching_index( $tokens, $p, $end );
				if ( null === $p ) {
					return null;
				}
				continue;
			}
			if ( $token->is( '{' ) ) {
				$body_end = self::matching_index( $tokens, $p, $end );
				if ( null === $body_end ) {
					return null;
				}
				return [
					'param' => $param,
					'start' => $p + 1,
					'end'   => $body_end,
				];
			}
		}

		return null;
	}

	/**
	 * Find `$variable->method( ... )` calls within a token range.
	 *
	 * @param PhpToken[] $tokens   Tokens to search.
	 * @param string     $variable Variable name, including the `$`.
	 * @param int        $start    First index to search.
	 * @param int        $end      Index to stop at (exclusive).
	 * @param string[]   $methods  Lowercase method names.
	 * @return array Method name => list of calls, each a list of resolved args.
	 */
	private static function method_calls_on( array $tokens, string $variable, int $start, int $end, array $methods ): array {
		$calls = [];
		for ( $i = $start; $i < $end; $i++ ) {
			if ( T_VARIABLE !== $tokens[ $i ]->id || $variable !== $tokens[ $i ]->text ) {
				continue;
			}

			$operator = self::next_significant_index( $tokens, $i + 1 );
			if ( null === $operator || $operator >= $end || ! in_array( $tokens[ $operator ]->id, [ T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR ], true ) ) {
				continue;
			}

			$name = self::next_significant_index( $tokens, $operator + 1 );
			if ( null === $name || $name >= $end || T_STRING !== $tokens[ $name ]->id ) {
				continue;
			}
			$method = strtolower( $tokens[ $name ]->text );
			if ( ! in_array( $method, $methods, true ) ) {
				continue;
			}

			$paren = self::next_significant_index( $tokens, $name + 1 );
			if ( null === $paren || $paren >= $end || ! $tokens[ $paren ]->is( '(' ) ) {
				continue;
			}

			$arg_lists = self::collect_arg_lists( $tokens, $paren );
			if ( null !== $arg_lists ) {
				$calls[ $method ][] = array_map(
					static fn( array $arg_tokens ) => self::resolve_value( $arg_tokens ),
					$arg_lists
				);
			}
		}
		return $calls;
	}

	/**
	 * The function or method name a callable argument refers to.
	 *
	 * @param PhpToken[] $tokens The argument's tokens.
	 * @return string|null Lowercase name without class or namespace, or null when it can't be read.
	 */
	private static function callable_name( array $tokens ): ?string {
		$count = count( $tokens );

		// A function name, or a static method as a "Class::method" string.
		if ( 1 === $count && T_CONSTANT_ENCAPSED_STRING === $tokens[0]->id ) {
			$name = self::unescape_string_token( $tokens[0]->text );
			$name = substr( $name, (int) strrpos( '::' . $name, '::' ) );
			$name = substr( $name, (int) strrpos( '\\' . $name, '\\' ) );
			return '' === $name ? null : strtolower( $name );
		}

		// An array of an object or class and a method name.
		$inner = self::array_inner_tokens( $tokens );
		if ( null !== $inner ) {
			$entries = self::split_array_entries( $inner );
			$method  = 2 === count( $entries ) ? self::resolve_value( $entries[1] ) : null;
			return is_string( $method ) && '' !== $method ? strtolower( $method ) : null;
		}

		// First-class callable syntax, for a function, an instance method or a static method.
		if ( $count >= 4
			&& $tokens[ $count - 3 ]->is( '(' )
			&& T_ELLIPSIS === $tokens[ $count - 2 ]->id
			&& $tokens[ $count - 1 ]->is( ')' )
			&& in_array( $tokens[ $count - 4 ]->id, [ T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED ], true )
		) {
			$parts = explode( '\\', $tokens[ $count - 4 ]->text );
			return strtolower( end( $parts ) );
		}

		return null;
	}

	/**
	 * Index of the bracket that closes the one at `$open`.
	 *
	 * @param PhpToken[] $tokens Tokens to search.
	 * @param int        $open   Index of an opening `(`, `[` or `{`.
	 * @param int        $end    Index to stop searching at (exclusive).
	 */
	private static function matching_index( array $tokens, int $open, int $end ): ?int {
		$depth = 0;
		for ( $i = $open; $i < $end; $i++ ) {
			$token = $tokens[ $i ];
			// `{$var}` and `${var}` in interpolated strings open a brace too.
			if ( $token->is( [ '(', '[', '{', T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES ] ) ) {
				++$depth;
			} elseif ( $token->is( [ ')', ']', '}' ] ) ) {
				--$depth;
				if ( 0 === $depth ) {
					return $i;
				}
			}
		}
		return null;
	}

	/**
	 * @return PhpToken[]
	 */
	private static function tokenise( string $contents ): array {
		if ( $contents !== self::$cached_contents ) {
			self::$cached_tokens   = PhpToken::tokenize( $contents );
			self::$cached_contents = $contents;
		}
		return self::$cached_tokens;
	}

	/**
	 * Generator: walk PHP tokens for calls to `$function_name`, yielding each
	 * call's argument list split into per-arg token slices.
	 *
	 * @param PhpToken[] $tokens
	 * @return iterable<array<PhpToken[]>>
	 */
	private static function walk_calls( array $tokens, string $function_name ): iterable {
		$is_new      = str_starts_with( $function_name, 'new ' );
		$is_method   = str_starts_with( $function_name, '->' );
		$needle      = preg_replace( '/^(?:new |->)/', '', $function_name );
		$global_form = '\\' . $needle;
		$count       = count( $tokens );

		for ( $i = 0; $i < $count; $i++ ) {
			$tok            = $tokens[ $i ];
			$matches_simple = ( T_STRING === $tok->id && 0 === strcasecmp( $tok->text, $needle ) );
			$matches_global = ( T_NAME_FULLY_QUALIFIED === $tok->id && 0 === strcasecmp( $tok->text, $global_form ) );
			if ( ! $matches_simple && ! $matches_global ) {
				continue;
			}

			$prev_id = self::previous_significant_id( $tokens, $i );
			if ( $is_method ) {
				// Only instance method calls: `$obj->name(` or `$obj?->name(`.
				if ( ! in_array( $prev_id, [ T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR ], true ) ) {
					continue;
				}
			} else {
				// Skip method/property access, function declarations, and constructor mismatches.
				if ( in_array( $prev_id, [ T_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NULLSAFE_OBJECT_OPERATOR ], true ) ) {
					continue;
				}
				if ( $is_new ? T_NEW !== $prev_id : T_NEW === $prev_id ) {
					continue;
				}
			}

			$j = self::next_significant_index( $tokens, $i + 1 );
			if ( null === $j || ! $tokens[ $j ]->is( '(' ) ) {
				continue;
			}

			$arg_lists = self::collect_arg_lists( $tokens, $j );
			if ( null !== $arg_lists ) {
				yield $arg_lists;
			}
			$i = $j;
		}
	}

	/**
	 * @param PhpToken[] $tokens
	 */
	private static function previous_significant_id( array $tokens, int $from ): ?int {
		for ( $p = $from - 1; $p >= 0; $p-- ) {
			if ( $tokens[ $p ]->isIgnorable() ) {
				continue;
			}
			return $tokens[ $p ]->id;
		}
		return null;
	}

	/**
	 * @param PhpToken[] $tokens
	 */
	private static function next_significant_index( array $tokens, int $from ): ?int {
		$count = count( $tokens );
		for ( $k = $from; $k < $count; $k++ ) {
			if ( ! $tokens[ $k ]->isIgnorable() ) {
				return $k;
			}
		}
		return null;
	}

	/**
	 * Walk from the index of `(` through the matching `)`, returning per-arg
	 * token slices (split at top-level commas). Returns null when parens are
	 * unbalanced.
	 *
	 * @param PhpToken[] $tokens
	 * @return PhpToken[][]|null
	 */
	private static function collect_arg_lists( array $tokens, int $open_paren_index ): ?array {
		$args  = [];
		$cur   = [];
		$depth = 1;
		$count = count( $tokens );

		for ( $i = $open_paren_index + 1; $i < $count; $i++ ) {
			$tok = $tokens[ $i ];

			if ( $tok->isIgnorable() ) {
				continue;
			}
			if ( $tok->is( [ '(', '[', '{' ] ) ) {
				$depth++;
				$cur[] = $tok;
				continue;
			}
			if ( $tok->is( [ ')', ']', '}' ] ) ) {
				$depth--;
				if ( 0 === $depth ) {
					if ( $cur ) {
						$args[] = $cur;
					}
					return $args;
				}
				$cur[] = $tok;
				continue;
			}
			if ( $tok->is( ',' ) && 1 === $depth ) {
				$args[] = $cur;
				$cur    = [];
				continue;
			}
			$cur[] = $tok;
		}
		return null;
	}

	/**
	 * Resolve an arg-token list to a structured value: string | array | null.
	 *
	 * @param PhpToken[] $tokens
	 */
	private static function resolve_value( array $tokens ): string|array|null {
		$count = count( $tokens );
		if ( 0 === $count ) {
			return null;
		}
		$first = $tokens[0];

		// Bare literal: a single T_CONSTANT_ENCAPSED_STRING token.
		if ( 1 === $count && T_CONSTANT_ENCAPSED_STRING === $first->id ) {
			return self::unescape_string_token( $first->text );
		}

		// Inline `array(...)` / `[...]` literal.
		$inner = self::array_inner_tokens( $tokens );
		if ( null !== $inner ) {
			return self::resolve_array_literal( $inner );
		}

		// Known translation wrapper: `T_STRING '(' ... ')'`.
		if ( T_STRING === $first->id
			&& ( $tokens[1] ?? null )?->is( '(' )
			&& self::is_translation_function( $first->text )
		) {
			return self::resolve_value( self::first_inner_arg_tokens( $tokens ) );
		}

		return null;
	}

	private static function is_translation_function( string $name ): bool {
		foreach ( self::TRANSLATION_FUNCTIONS as $candidate ) {
			if ( 0 === strcasecmp( $name, $candidate ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Given tokens that begin with `T_STRING '('`, return the tokens of the
	 * call's first positional argument (between `(` and the first top-level
	 * `,` or the matching `)`).
	 *
	 * @param PhpToken[] $tokens
	 * @return PhpToken[]
	 */
	private static function first_inner_arg_tokens( array $tokens ): array {
		$inner = [];
		$depth = 1;
		$count = count( $tokens );
		for ( $k = 2; $k < $count; $k++ ) {
			$t = $tokens[ $k ];
			if ( $t->is( [ '(', '[', '{' ] ) ) {
				$depth++;
				$inner[] = $t;
				continue;
			}
			if ( $t->is( [ ')', ']', '}' ] ) ) {
				$depth--;
				if ( 0 === $depth ) {
					break;
				}
				$inner[] = $t;
				continue;
			}
			if ( $t->is( ',' ) && 1 === $depth ) {
				break;
			}
			$inner[] = $t;
		}
		return $inner;
	}

	/**
	 * Walk the inner tokens of an array literal and return an associative
	 * array of `string-key => resolved-value`. Entries without an explicit
	 * `=>` (implicit integer keys) or with non-literal-string keys are
	 * skipped.
	 *
	 * @param PhpToken[] $inner_tokens
	 */
	private static function resolve_array_literal( array $inner_tokens ): array {
		$result = [];
		foreach ( self::split_array_entries( $inner_tokens ) as $entry_tokens ) {
			[ $key_tokens, $value_tokens ] = self::split_key_value( $entry_tokens );
			if ( null === $key_tokens ) {
				continue;
			}
			$key = self::resolve_value( $key_tokens );
			if ( ! is_string( $key ) ) {
				continue;
			}
			$result[ $key ] = self::resolve_value( $value_tokens );
		}
		return $result;
	}

	/**
	 * Split a list of array-inner tokens at top-level commas.
	 *
	 * @param PhpToken[] $tokens
	 * @return PhpToken[][]
	 */
	private static function split_array_entries( array $tokens ): array {
		$entries = [];
		$cur     = [];
		$depth   = 0;
		foreach ( $tokens as $t ) {
			if ( $t->is( [ '(', '[', '{' ] ) ) {
				$depth++;
				$cur[] = $t;
				continue;
			}
			if ( $t->is( [ ')', ']', '}' ] ) ) {
				$depth--;
				$cur[] = $t;
				continue;
			}
			if ( $t->is( ',' ) && 0 === $depth ) {
				if ( $cur ) {
					$entries[] = $cur;
				}
				$cur = [];
				continue;
			}
			$cur[] = $t;
		}
		if ( $cur ) {
			$entries[] = $cur;
		}
		return $entries;
	}

	/**
	 * Split a single array-entry token list at the top-level `=>` operator.
	 *
	 * @param PhpToken[] $tokens
	 * @return array{0: PhpToken[]|null, 1: PhpToken[]} [ key_tokens, value_tokens ];
	 *         key_tokens is null when no top-level `=>` is present.
	 */
	private static function split_key_value( array $tokens ): array {
		$depth = 0;
		$count = count( $tokens );
		for ( $i = 0; $i < $count; $i++ ) {
			$t = $tokens[ $i ];
			if ( 0 === $depth && T_DOUBLE_ARROW === $t->id ) {
				return [ array_slice( $tokens, 0, $i ), array_slice( $tokens, $i + 1 ) ];
			}
			if ( $t->is( [ '(', '[', '{' ] ) ) {
				$depth++;
			} elseif ( $t->is( [ ')', ']', '}' ] ) ) {
				$depth--;
			}
		}
		return [ null, $tokens ];
	}

	/**
	 * Return the inner tokens of an `array(...)` or `[...]` literal, or null
	 * when the given tokens are not such a literal.
	 *
	 * @param PhpToken[] $tokens
	 * @return PhpToken[]|null
	 */
	private static function array_inner_tokens( array $tokens ): ?array {
		$count = count( $tokens );
		if ( $count < 2 ) {
			return null;
		}
		$first = $tokens[0];
		$last  = $tokens[ $count - 1 ];
		if ( $first->is( '[' ) && $last->is( ']' ) ) {
			return array_slice( $tokens, 1, $count - 2 );
		}
		if ( $count >= 3 && T_ARRAY === $first->id && $tokens[1]->is( '(' ) && $last->is( ')' ) ) {
			return array_slice( $tokens, 2, $count - 3 );
		}
		return null;
	}

	/**
	 * Decode a PHP string literal token (with surrounding quotes) to its value.
	 */
	private static function unescape_string_token( string $literal ): string {
		if ( strlen( $literal ) < 2 ) {
			return $literal;
		}
		$body = substr( $literal, 1, -1 );
		return "'" === $literal[0]
			? str_replace( [ "\\'", '\\\\' ], [ "'", '\\' ], $body )
			: stripcslashes( $body );
	}
}
