<?php
/**
 * Map dimension CSS injection.
 *
 * Width and height are copied into an inline style attribute. HTML escaping
 * does not remove CSS declaration separators, so a contributor or author who
 * can save a post (or an administrator who can save the map widget) can inject
 * extra declarations.
 *
 * These checks fail while that output is still produced. They pass once the
 * map renderer keeps only a single length for each dimension: digits, an
 * optional decimal, and one of px, em, rem, %, vh, or vw. Any other value is
 * replaced with 300px. The check has to run where the style attribute is
 * assembled, so both the shortcode and the widget are covered.
 *
 * Run:
 *   php tests/css-dimension-injection.php
 *
 * WordPress is not bundled with this plugin. The script loads WordPress 4.7.2,
 * the release current on the day of commit 9c26c3b (3 Feb 2017) and the
 * "latest" version this plugin's Travis matrix installed. The plugin's own
 * files under test are this repository, not WordPress.
 */

define( 'WP_VERSION_UNDER_TEST', '4.7.2' );

$failures = array();

function expect( $condition, $message ) {
	global $failures;
	if ( $condition ) {
		echo "PASS: {$message}\n";
		return;
	}
	$failures[] = $message;
	fwrite( STDERR, "FAIL: {$message}\n" );
}

function wordpress_core_dir() {
	$override = getenv( 'WP_CORE_DIR' );
	if ( is_string( $override ) && $override !== '' ) {
		return rtrim( $override, '/' );
	}

	$candidates = array(
		'/tmp/wordpress-' . WP_VERSION_UNDER_TEST,
		'/tmp/wp-src/wordpress',
	);
	foreach ( $candidates as $dir ) {
		if ( wordpress_version_is( $dir, WP_VERSION_UNDER_TEST ) ) {
			return $dir;
		}
	}

	$dir = '/tmp/wordpress-' . WP_VERSION_UNDER_TEST;
	$archive = $dir . '.tar.gz';
	$url = 'https://wordpress.org/wordpress-' . WP_VERSION_UNDER_TEST . '.tar.gz';
	if ( ! is_dir( $dir ) ) {
		$fetched = false;
		if ( function_exists( 'curl_init' ) ) {
			$handle = fopen( $archive, 'wb' );
			if ( $handle ) {
				$curl = curl_init( $url );
				curl_setopt( $curl, CURLOPT_FILE, $handle );
				curl_setopt( $curl, CURLOPT_FOLLOWLOCATION, true );
				curl_setopt( $curl, CURLOPT_FAILONERROR, true );
				$fetched = curl_exec( $curl );
				curl_close( $curl );
				fclose( $handle );
			}
		}
		if ( ! $fetched ) {
			$bytes = @file_get_contents( $url );
			if ( $bytes === false || file_put_contents( $archive, $bytes ) === false ) {
				fwrite( STDERR, "Could not download WordPress " . WP_VERSION_UNDER_TEST . " from {$url}\n" );
				exit( 2 );
			}
		}
		if ( ! mkdir( $dir, 0777, true ) && ! is_dir( $dir ) ) {
			fwrite( STDERR, "Could not create {$dir}\n" );
			exit( 2 );
		}
		$command = 'tar --strip-components=1 -xzf ' . escapeshellarg( $archive ) . ' -C ' . escapeshellarg( $dir );
		exec( $command, $output, $status );
		if ( $status !== 0 ) {
			fwrite( STDERR, "Could not extract {$archive}\n" );
			exit( 2 );
		}
	}

	if ( ! wordpress_version_is( $dir, WP_VERSION_UNDER_TEST ) ) {
		fwrite( STDERR, "{$dir} is not WordPress " . WP_VERSION_UNDER_TEST . "\n" );
		exit( 2 );
	}
	return $dir;
}

function wordpress_version_is( $dir, $version ) {
	$version_file = $dir . '/wp-includes/version.php';
	if ( ! is_file( $version_file ) ) {
		return false;
	}
	$contents = file_get_contents( $version_file );
	return is_string( $contents ) && strpos( $contents, "\$wp_version = '" . $version . "'" ) !== false;
}

/**
 * Stand-in for a normal post in the loop.
 *
 * prepend_attachment() only needs post_type, and returns the content unchanged
 * when that type is not "attachment". The real get_post() reads the database.
 */
function get_post( $post = null, $output = OBJECT, $filter = 'raw' ) {
	unset( $post, $output, $filter );
	return (object) array(
		'ID' => 1,
		'post_type' => 'post',
		'filter' => 'raw',
	);
}

function load_wordpress_and_plugin() {
	if ( ! defined( 'OBJECT' ) ) {
		define( 'OBJECT', 'OBJECT' );
	}
	if ( ! defined( 'ARRAY_A' ) ) {
		define( 'ARRAY_A', 'ARRAY_A' );
	}
	if ( ! defined( 'ARRAY_N' ) ) {
		define( 'ARRAY_N', 'ARRAY_N' );
	}

	$core = wordpress_core_dir();
	if ( ! defined( 'ABSPATH' ) ) {
		define( 'ABSPATH', $core . '/' );
	}
	if ( ! defined( 'WPINC' ) ) {
		define( 'WPINC', 'wp-includes' );
	}

	require ABSPATH . 'wp-includes/plugin.php';
	require ABSPATH . 'wp-includes/pomo/translations.php';
	require ABSPATH . 'wp-includes/l10n.php';
	require ABSPATH . 'wp-includes/shortcodes.php';
	require ABSPATH . 'wp-includes/kses.php';
	require ABSPATH . 'wp-includes/formatting.php';
	require ABSPATH . 'wp-includes/functions.php';
	require ABSPATH . 'wp-includes/load.php';
	require ABSPATH . 'wp-includes/cache.php';
	require ABSPATH . 'wp-includes/class-wp-widget.php';
	require ABSPATH . 'wp-includes/post-template.php';
	require ABSPATH . 'wp-includes/media.php';

	wp_cache_init();
	// esc_attr() reads blog_charset from the autoloaded options cache when the
	// value contains &, <, >, or a quote. Seed the default from schema.php.
	wp_cache_set( 'alloptions', array( 'blog_charset' => 'UTF-8' ), 'options' );

	// Defaults from wp-admin/includes/schema.php in this WordPress release:
	// blog_charset UTF-8, use_balanceTags 0, use_smilies 1.
	add_filter( 'pre_option_blog_charset', 'test_option_blog_charset' );
	add_filter( 'pre_option_use_balanceTags', 'test_option_use_balance_tags' );
	add_filter( 'pre_option_use_smilies', 'test_option_use_smilies' );
	smilies_init();

	require dirname( __DIR__ ) . '/google-maps.php';
	new WPAPI_GOOGLE_MAPS( 'test-api-key' );

	// content_save_pre order matches default-filters.php plus kses_init_filters().
	add_filter( 'content_save_pre', 'convert_invalid_entities' );
	add_filter( 'content_save_pre', 'wp_filter_post_kses' );
	add_filter( 'content_save_pre', 'balanceTags', 50 );

	// the_content order and priorities match default-filters.php.
	add_filter( 'the_content', 'wptexturize' );
	add_filter( 'the_content', 'convert_smilies', 20 );
	add_filter( 'the_content', 'wpautop' );
	add_filter( 'the_content', 'shortcode_unautop' );
	add_filter( 'the_content', 'prepend_attachment' );
	add_filter( 'the_content', 'wp_make_content_images_responsive' );
	add_filter( 'the_content', 'capital_P_dangit', 11 );
	add_filter( 'the_content', 'do_shortcode', 11 );
}

function test_option_blog_charset() {
	return 'UTF-8';
}

function test_option_use_balance_tags() {
	return '0';
}

function test_option_use_smilies() {
	return '1';
}

/**
 * Save path for a user without unfiltered_html.
 *
 * wp_magic_quotes() slash-escapes $_POST, sanitize_post() runs content_save_pre,
 * and wp_insert_post() unslashes immediately before the database write.
 */
function store_post_content( $content ) {
	$slashed = add_magic_quotes( array( 'post_content' => $content ) );
	$filtered = apply_filters( 'content_save_pre', $slashed['post_content'] );
	return wp_unslash( $filtered );
}

function render_post_content( $stored ) {
	return apply_filters( 'the_content', $stored );
}

function map_divs( $html ) {
	$count = preg_match_all( '/<div id="wpapi-gmap-\d+" style="([^"]*)"><\/div>/', $html, $matches );
	if ( $count === false ) {
		return array();
	}
	return $matches[1];
}

function assert_safe_styles( $html, $label, $exact_width = null, $exact_height = null ) {
	$styles = map_divs( $html );
	expect( count( $styles ) === 1, "{$label}: page contains one map container" );
	if ( count( $styles ) !== 1 ) {
		fwrite( STDERR, "HTML was:\n{$html}\n" );
		return;
	}
	$style = $styles[0];
	$length = '\\d+(?:\\.\\d+)?(?:px|em|rem|%|vh|vw)';
	$safe = preg_match( '/^width:' . $length . ';height:' . $length . '$/', $style ) === 1;
	expect( $safe, "{$label}: style is one length per axis, got [{$style}]" );
	foreach ( array( 'position', 'z-index', 'url(', '!important', 'example.invalid', 'expression(', 'background', '<', '>' ) as $token ) {
		expect( stripos( $style, $token ) === false, "{$label}: style does not contain {$token}" );
	}
	if ( $exact_width !== null ) {
		$expected = 'width:' . $exact_width . ';height:' . $exact_height;
		expect( $style === $expected, "{$label}: preserves {$exact_width} by {$exact_height}, got [{$style}]" );
	}
}

function render_shortcode_post( $width, $height ) {
	$content = '[wp_google_maps width="' . $width . '" height="' . $height . '"]';
	$stored = store_post_content( $content );
	return array( $stored, render_post_content( $stored ) );
}

function render_widget( $width, $height, $through_update ) {
	$widget = new WP_API_MAPS_WIDGET();
	$incoming = array(
		'title' => 'Map',
		'width' => $width,
		'height' => $height,
		'lat' => '0',
		'lng' => '0',
		'info' => '',
		'zoom' => '8',
	);
	// update_callback() slash-strips the admin POST before the widget's update().
	$incoming = stripslashes_deep( $incoming );
	if ( $through_update ) {
		$instance = $widget->update( $incoming, array() );
	} else {
		$instance = $incoming;
	}
	ob_start();
	$widget->widget(
		array(
			'before_title' => '',
			'after_title' => '',
			'before_widget' => '',
			'after_widget' => '',
		),
		$instance
	);
	return ob_get_clean();
}

load_wordpress_and_plugin();

$attack_width = '100vw;position:fixed !important;top:0;left:0;z-index:2147483647;background:url(https://example.invalid/overlay.png) center/cover';
$attack_height = '100vh !important';

list( $stored, $rendered ) = render_shortcode_post( $attack_width, $attack_height );
expect(
	strpos( $stored, 'width="' . $attack_width . '"' ) !== false,
	'post save keeps the shortcode width, which contains no HTML tag for kses to remove'
);
expect(
	strpos( $stored, 'height="' . $attack_height . '"' ) !== false,
	'post save keeps the shortcode height'
);
assert_safe_styles( $rendered, 'published shortcode' );

assert_safe_styles(
	WPAPI_GOOGLE_MAPS::print_map(
		array(
			'width' => $attack_width,
			'height' => $attack_height,
		),
		false
	),
	'direct print_map'
);

ob_start();
WPAPI_GOOGLE_MAPS::print_map(
	array(
		'width' => $attack_width,
		'height' => $attack_height,
	),
	true
);
assert_safe_styles( ob_get_clean(), 'echoed print_map' );

assert_safe_styles( render_widget( $attack_width, $attack_height, true ), 'widget update then render' );
assert_safe_styles( render_widget( $attack_width, $attack_height, false ), 'widget render of stored instance' );

$extra_declarations = array(
	"100px\n;position:fixed;top:0;left:0" => '300px',
	'100px/*;position:fixed*/' => '300px',
	'expression(alert(1))' => '300px',
	'100px"><img src=x>' => '300px',
	'100px<b>;position:fixed' => '300px',
	'.5em' => '300px',
	'300' => '300px',
	'100VW' => '300px',
	' 300px ' => '300px',
);

foreach ( $extra_declarations as $width => $expected_width ) {
	list( $unused, $html ) = render_shortcode_post( $width, '10.5em' );
	unset( $unused );
	assert_safe_styles( $html, 'shortcode width ' . json_encode( $width ), $expected_width, '10.5em' );
	assert_safe_styles(
		WPAPI_GOOGLE_MAPS::print_map( array( 'width' => $width, 'height' => '10.5em' ), false ),
		'print_map width ' . json_encode( $width ),
		$expected_width,
		'10.5em'
	);
}

list( $unused, $height_only ) = render_shortcode_post( '300px', $attack_height );
unset( $unused );
assert_safe_styles( $height_only, 'shortcode with only height injected', '300px', '300px' );

$preserved = array(
	array( '300px', '300px' ),
	array( '100vw', '100vh' ),
	array( '50%', '10.5em' ),
	array( '2rem', '1.25rem' ),
	array( '0px', '0%' ),
	array( '10.50em', '8px' ),
);

foreach ( $preserved as $pair ) {
	list( $unused, $html ) = render_shortcode_post( $pair[0], $pair[1] );
	unset( $unused );
	assert_safe_styles( $html, 'shortcode keeps ' . $pair[0] . ' by ' . $pair[1], $pair[0], $pair[1] );
	assert_safe_styles(
		WPAPI_GOOGLE_MAPS::print_map( array( 'width' => $pair[0], 'height' => $pair[1] ), false ),
		'print_map keeps ' . $pair[0] . ' by ' . $pair[1],
		$pair[0],
		$pair[1]
	);
	assert_safe_styles(
		render_widget( $pair[0], $pair[1], true ),
		'widget keeps ' . $pair[0] . ' by ' . $pair[1],
		$pair[0],
		$pair[1]
	);
}

$equivalent = '<div style="width:' . $attack_width . ';height:' . $attack_height . '"></div>';
$filtered_html = wp_kses_post( $equivalent );
expect( strpos( $filtered_html, 'position' ) === false, 'kses drops position from the same declarations on a div' );
expect( strpos( $filtered_html, 'url(' ) === false, 'kses drops url() from the same declarations on a div' );

if ( $failures ) {
	fwrite( STDERR, count( $failures ) . " assertion(s) failed.\n" );
	exit( 1 );
}

echo "All assertions passed.\n";
exit( 0 );
