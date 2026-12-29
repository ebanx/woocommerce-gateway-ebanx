<?php
/**
 * Static tokenizer scan ensuring plugin classes do not assign undeclared
 * dynamic properties ($this->prop = ...), which emit E_DEPRECATED on PHP 8.2+.
 *
 * Usage:
 *   php tests/scripts/check-dynamic-properties.php [target_dir]
 *
 * When invoked without arguments, scans the repository root excluding
 * vendor/, .git/, node_modules/, and tests/.
 */

$is_custom_target = isset( $argv[1] ) && '' !== $argv[1];
$root             = $is_custom_target ? realpath( $argv[1] ) : realpath( __DIR__ . '/../..' );
if ( ! $root || ! is_dir( $root ) ) {
	fwrite( STDERR, "Could not resolve target directory.\n" );
	exit( 1 );
}

$start         = microtime( true );
$files         = array();
$excluded_dirs = $is_custom_target
	? array( '.git', 'vendor', 'node_modules' )
	: array( 'vendor', '.git', 'node_modules', 'tests' );

$iterator = new RecursiveIteratorIterator(
	new RecursiveCallbackFilterIterator(
		new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ),
		function ( SplFileInfo $current ) use ( $excluded_dirs ) {
			if ( $current->isDir() ) {
				return ! in_array( $current->getFilename(), $excluded_dirs, true );
			}
			return 'php' === strtolower( $current->getExtension() );
		}
	)
);

foreach ( $iterator as $file ) {
	$files[] = $file->getPathname();
}
sort( $files );

// Pass 1: collect every class's declared properties and parent class name.
$classes = array();

foreach ( $files as $path ) {
	$code   = file_get_contents( $path );
	$tokens = token_get_all( $code );
	$count  = count( $tokens );

	$current_class   = null;
	$brace_depth     = 0;
	$paren_depth     = 0;
	$bracket_depth   = 0;
	$class_depth     = null;
	$in_function_sig = false;
	$in_prop_default = false;

	for ( $i = 0; $i < $count; $i++ ) {
		$tok = $tokens[ $i ];

		if ( is_array( $tok ) && T_CLASS === $tok[0] ) {
			// Skip anonymous classes (new class { ... }).
			$prev = $i - 1;
			while ( $prev >= 0 && is_array( $tokens[ $prev ] ) && in_array( $tokens[ $prev ][0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true ) ) {
				$prev--;
			}
			if ( $prev >= 0 && is_array( $tokens[ $prev ] ) && T_NEW === $tokens[ $prev ][0] ) {
				continue;
			}

			$j = $i + 1;
			while ( $j < $count && is_array( $tokens[ $j ] ) && T_WHITESPACE === $tokens[ $j ][0] ) {
				$j++;
			}
			if ( $j < $count && is_array( $tokens[ $j ] ) && T_STRING === $tokens[ $j ][0] ) {
				$name   = $tokens[ $j ][1];
				$parent = null;

				$k = $j + 1;
				while ( $k < $count && '{' !== $tokens[ $k ] ) {
					if ( is_array( $tokens[ $k ] ) && T_EXTENDS === $tokens[ $k ][0] ) {
						$m = $k + 1;
						while ( $m < $count && is_array( $tokens[ $m ] ) && T_WHITESPACE === $tokens[ $m ][0] ) {
							$m++;
						}
						$parent_parts = array();
						while ( $m < $count && is_array( $tokens[ $m ] ) && in_array( $tokens[ $m ][0], array( T_STRING, T_NS_SEPARATOR ), true ) ) {
							$parent_parts[] = $tokens[ $m ][1];
							$m++;
						}
						if ( ! empty( $parent_parts ) ) {
							$full_parent = ltrim( implode( '', $parent_parts ), '\\' );
							$segments    = explode( '\\', $full_parent );
							$parent      = end( $segments );
						}
						break;
					}
					$k++;
				}

				$current_class   = $name;
				$class_depth     = $brace_depth + 1;
				$in_function_sig = false;
				$in_prop_default = false;
				if ( ! isset( $classes[ $current_class ] ) ) {
					$classes[ $current_class ] = array(
						'parent'  => $parent,
						'props'   => array(),
						'assigns' => array(),
					);
				}
			}
			continue;
		}

		if ( '(' === $tok ) {
			$paren_depth++;
			continue;
		}
		if ( ')' === $tok ) {
			$paren_depth = max( 0, $paren_depth - 1 );
			continue;
		}
		if ( '[' === $tok ) {
			$bracket_depth++;
			continue;
		}
		if ( ']' === $tok ) {
			$bracket_depth = max( 0, $bracket_depth - 1 );
			continue;
		}

		if ( '{' === $tok || ( is_array( $tok ) && in_array( $tok[0], array( T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES ), true ) ) ) {
			if ( null !== $class_depth && $brace_depth === $class_depth ) {
				$in_function_sig = false;
				$in_prop_default = false;
			}
			$brace_depth++;
			continue;
		}
		if ( '}' === $tok ) {
			$brace_depth--;
			if ( null !== $class_depth && $brace_depth < $class_depth ) {
				$current_class   = null;
				$class_depth     = null;
				$in_function_sig = false;
				$in_prop_default = false;
			}
			continue;
		}

		if ( null === $current_class ) {
			continue;
		}

		if ( $brace_depth === $class_depth && 0 === $paren_depth && 0 === $bracket_depth ) {
			if ( is_array( $tok ) && T_FUNCTION === $tok[0] ) {
				$in_function_sig = true;
				$in_prop_default = false;
				continue;
			}
			if ( ';' === $tok ) {
				$in_function_sig = false;
				$in_prop_default = false;
				continue;
			}
			if ( ',' === $tok && ! $in_function_sig ) {
				$in_prop_default = false;
				continue;
			}
			if ( '=' === $tok && ! $in_function_sig ) {
				$in_prop_default = true;
				continue;
			}

			// Class-level property declarations occur at $brace_depth === $class_depth,
			// outside method signatures, parentheses, brackets, and default-value expressions.
			if ( ! $in_function_sig && ! $in_prop_default && is_array( $tok ) && T_VARIABLE === $tok[0] ) {
				$prop = ltrim( $tok[1], '$' );
				$classes[ $current_class ]['props'][ $prop ] = true;
				continue;
			}
		}

		// Method-level $this->prop = ... assignments occur at $brace_depth > $class_depth.
		if ( $brace_depth > $class_depth && is_array( $tok ) && T_VARIABLE === $tok[0] && '$this' === $tok[1] ) {
			$n1 = $i + 1;
			while ( $n1 < $count && is_array( $tokens[ $n1 ] ) && T_WHITESPACE === $tokens[ $n1 ][0] ) {
				$n1++;
			}
			if ( $n1 < $count && is_array( $tokens[ $n1 ] ) && T_OBJECT_OPERATOR === $tokens[ $n1 ][0] ) {
				$n2 = $n1 + 1;
				while ( $n2 < $count && is_array( $tokens[ $n2 ] ) && T_WHITESPACE === $tokens[ $n2 ][0] ) {
					$n2++;
				}
				if ( $n2 < $count && is_array( $tokens[ $n2 ] ) && T_STRING === $tokens[ $n2 ][0] ) {
					$prop = $tokens[ $n2 ][1];
					$n3   = $n2 + 1;
					while ( $n3 < $count && is_array( $tokens[ $n3 ] ) && T_WHITESPACE === $tokens[ $n3 ][0] ) {
						$n3++;
					}
					if ( $n3 < $count && '=' === $tokens[ $n3 ] ) {
						$classes[ $current_class ]['assigns'][] = array(
							'prop' => $prop,
							'file' => str_replace( $root . '/', '', $path ),
							'line' => $tokens[ $n2 ][2],
						);
					}
				}
			}
		}
	}
}

// Known properties inherited from external WooCommerce base classes (WC_Payment_Gateway / WC_Settings_API).
$wc_gateway_props = array(
	'id'                   => true,
	'icon'                 => true,
	'has_fields'           => true,
	'countries'            => true,
	'method_title'         => true,
	'method_description'   => true,
	'supports'             => true,
	'title'                => true,
	'description'          => true,
	'enabled'              => true,
	'settings'             => true,
	'form_fields'          => true,
	'plugin_id'            => true,
	'errors'               => true,
	'order_button_text'    => true,
	'view_transaction_url' => true,
	'max_amount'           => true,
);

$has_prop = function ( $class_name, $prop ) use ( &$has_prop, $classes, $wc_gateway_props ) {
	if ( ! isset( $classes[ $class_name ] ) ) {
		return false;
	}
	if ( isset( $classes[ $class_name ]['props'][ $prop ] ) ) {
		return true;
	}
	$parent = $classes[ $class_name ]['parent'];
	if ( null === $parent ) {
		return false;
	}
	if ( in_array( $parent, array( 'WC_Payment_Gateway', 'WC_Settings_API', 'WC_Payment_Gateway_CC' ), true ) ) {
		return isset( $wc_gateway_props[ $prop ] );
	}
	return $has_prop( $parent, $prop );
};

$violations = array();
foreach ( $classes as $class_name => $info ) {
	foreach ( $info['assigns'] as $assign ) {
		if ( ! $has_prop( $class_name, $assign['prop'] ) ) {
			$violations[] = sprintf(
				'%s:%d %s::$%s',
				$assign['file'],
				$assign['line'],
				$class_name,
				$assign['prop']
			);
		}
	}
}

$elapsed = round( microtime( true ) - $start, 2 );
echo sprintf(
	"L1 dynamic-property scan: files=%d classes=%d violations=%d duration=%ss\n",
	count( $files ),
	count( $classes ),
	count( $violations ),
	$elapsed
);

if ( ! empty( $violations ) ) {
	foreach ( $violations as $v ) {
		fwrite( STDERR, "VIOLATION: {$v}\n" );
	}
	exit( 1 );
}
