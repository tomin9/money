<?php
/**
 * Plugin Name:       eMoney
 * Description:       Osobná appka na výdavky: sken QR kódu bločku z eKasy, kategórie, agenti a účty. Appka beží na adrese /emoney/ a je prístupná len pre správcu webu.
 * Version:           1.0.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            Tomáš Pekár
 * License:           GPL-2.0-or-later
 * Text Domain:       emoney
 *
 * @package eMoney
 */

defined( 'ABSPATH' ) || exit;

define( 'EMONEY_VERSION', '1.0.0' );
define( 'EMONEY_FILE', __FILE__ );
define( 'EMONEY_DIR', plugin_dir_path( __FILE__ ) );
define( 'EMONEY_URL', plugin_dir_url( __FILE__ ) );
define( 'EMONEY_META', 'emoney_data' );
define( 'EMONEY_EKASA_URL', 'https://ekasa.financnasprava.sk/mdu/api/v1/opd/receipt/find' );

/**
 * Adresa appky (bez lomiek), dá sa zmeniť filtrom.
 */
function emoney_slug() {
	return trim( (string) apply_filters( 'emoney_slug', 'emoney' ), '/' );
}

/**
 * Kto smie appku používať (predvolene len správca webu).
 */
function emoney_capability() {
	return (string) apply_filters( 'emoney_capability', 'manage_options' );
}

function emoney_can_use() {
	return is_user_logged_in() && current_user_can( emoney_capability() );
}

/* ---------------------------------------------------------------------------
 * Adresy /emoney/ a /emoney/manifest.json
 * ------------------------------------------------------------------------ */

function emoney_rewrite_rules() {
	$slug = preg_quote( emoney_slug(), '#' );
	add_rewrite_rule( '^' . $slug . '/manifest\.json$', 'index.php?emoney_app=manifest', 'top' );
	add_rewrite_rule( '^' . $slug . '/?$', 'index.php?emoney_app=app', 'top' );
}
add_action( 'init', 'emoney_rewrite_rules' );

add_filter(
	'query_vars',
	function ( $vars ) {
		$vars[] = 'emoney_app';
		return $vars;
	}
);

register_activation_hook(
	__FILE__,
	function () {
		emoney_rewrite_rules();
		flush_rewrite_rules();
	}
);

register_deactivation_hook(
	__FILE__,
	function () {
		flush_rewrite_rules();
	}
);

/* Po aktualizácii pluginu (napr. cez WP Pusher) obnov adresy, ak sa zmenila verzia. */
add_action(
	'init',
	function () {
		if ( get_option( 'emoney_version' ) !== EMONEY_VERSION ) {
			flush_rewrite_rules( false );
			update_option( 'emoney_version', EMONEY_VERSION, false );
		}
	},
	20
);

add_action( 'template_redirect', 'emoney_template_redirect' );

function emoney_template_redirect() {
	$what = get_query_var( 'emoney_app' );
	if ( ! $what ) {
		return;
	}
	nocache_headers();
	header( 'X-Robots-Tag: noindex, nofollow', true );

	if ( 'manifest' === $what ) {
		emoney_output_manifest();
		exit;
	}

	if ( ! is_user_logged_in() ) {
		auth_redirect();
		exit;
	}
	if ( ! current_user_can( emoney_capability() ) ) {
		wp_die( esc_html__( 'Na túto appku nemáš oprávnenie.', 'emoney' ), esc_html__( 'eMoney', 'emoney' ), array( 'response' => 403 ) );
	}
	emoney_output_app();
	exit;
}

function emoney_get_data( $user_id ) {
	$raw = get_user_meta( $user_id, EMONEY_META, true );
	if ( ! is_string( $raw ) || '' === $raw ) {
		return new stdClass();
	}
	$data = json_decode( $raw, true );
	return is_array( $data ) ? $data : new stdClass();
}

function emoney_output_app() {
	$user_id = get_current_user_id();
	$asset   = EMONEY_DIR . 'assets/app.js';
	$ver     = file_exists( $asset ) ? (string) filemtime( $asset ) : EMONEY_VERSION;
	$config  = array(
		'live'    => true,
		'rest'    => esc_url_raw( rest_url( 'emoney/v1/' ) ),
		'nonce'   => wp_create_nonce( 'wp_rest' ),
		'data'    => emoney_get_data( $user_id ),
		'version' => EMONEY_VERSION,
	);
	$slug     = emoney_slug();
	$icon     = EMONEY_URL . 'assets/icon-180.png';
	$manifest = home_url( '/' . $slug . '/manifest.json' );

	header( 'Content-Type: text/html; charset=utf-8' );
	?>
<!doctype html>
<html lang="sk">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="robots" content="noindex, nofollow">
<meta name="theme-color" content="#1B1715">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-status-bar-style" content="black">
<meta name="apple-mobile-web-app-title" content="eMoney">
<title>eMoney</title>
<link rel="manifest" href="<?php echo esc_url( $manifest ); ?>">
<link rel="apple-touch-icon" href="<?php echo esc_url( $icon ); ?>">
<link rel="icon" type="image/png" href="<?php echo esc_url( EMONEY_URL . 'assets/icon-512.png' ); ?>">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&amp;display=swap" rel="stylesheet">
<style>
html,body{margin:0;height:100%;background:#111111;overscroll-behavior:none;-webkit-tap-highlight-color:transparent;-webkit-text-size-adjust:100%}
#blocky-root{position:fixed;top:0;left:0;right:0;bottom:env(safe-area-inset-bottom,0px);background:linear-gradient(175deg,#2A221E 0%,#1B1715 45%,#111111 100%)}
#blocky-root>div{height:100%}
input,textarea,select{font-size:16px}
</style>
<script>window.BLOCKY = <?php echo wp_json_encode( $config, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP ); ?>;</script>
</head>
<body>
<div id="blocky-root"></div>
<noscript>Appka eMoney potrebuje zapnutý JavaScript.</noscript>
<script src="<?php echo esc_url( EMONEY_URL . 'assets/app.js?ver=' . rawurlencode( $ver ) ); ?>"></script>
</body>
</html>
	<?php
}

function emoney_output_manifest() {
	$slug = emoney_slug();
	header( 'Content-Type: application/manifest+json; charset=utf-8' );
	echo wp_json_encode(
		array(
			'name'             => 'eMoney',
			'short_name'       => 'eMoney',
			'start_url'        => home_url( '/' . $slug . '/' ),
			'scope'            => home_url( '/' . $slug . '/' ),
			'display'          => 'standalone',
			'background_color' => '#1B1715',
			'theme_color'      => '#1B1715',
			'lang'             => 'sk',
			'icons'            => array(
				array( 'src' => EMONEY_URL . 'assets/icon-180.png', 'sizes' => '180x180', 'type' => 'image/png' ),
				array( 'src' => EMONEY_URL . 'assets/icon-512.png', 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'any maskable' ),
			),
		),
		JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
	);
}

/* ---------------------------------------------------------------------------
 * REST API: /wp-json/emoney/v1/state a /wp-json/emoney/v1/ekasa
 * ------------------------------------------------------------------------ */

add_action( 'rest_api_init', 'emoney_register_routes' );

function emoney_register_routes() {
	register_rest_route(
		'emoney/v1',
		'/state',
		array(
			array(
				'methods'             => 'GET',
				'callback'            => 'emoney_rest_get_state',
				'permission_callback' => 'emoney_can_use',
			),
			array(
				'methods'             => 'POST',
				'callback'            => 'emoney_rest_save_state',
				'permission_callback' => 'emoney_can_use',
			),
		)
	);
	register_rest_route(
		'emoney/v1',
		'/ekasa',
		array(
			'methods'             => 'POST',
			'callback'            => 'emoney_rest_ekasa',
			'permission_callback' => 'emoney_can_use',
			'args'                => array(
				'code' => array(
					'type'     => 'string',
					'required' => true,
				),
			),
		)
	);
}

function emoney_rest_get_state() {
	return rest_ensure_response( array( 'data' => emoney_get_data( get_current_user_id() ) ) );
}

function emoney_rest_save_state( WP_REST_Request $request ) {
	$params = $request->get_json_params();
	if ( ! is_array( $params ) || ! isset( $params['data'] ) || ! is_array( $params['data'] ) ) {
		return new WP_Error( 'emoney_bad_data', 'Chýbajú dáta na uloženie.', array( 'status' => 400 ) );
	}
	$json = wp_json_encode( $params['data'], JSON_UNESCAPED_UNICODE );
	if ( false === $json ) {
		return new WP_Error( 'emoney_bad_data', 'Dáta sa nedajú uložiť.', array( 'status' => 400 ) );
	}
	if ( strlen( $json ) > 5 * 1024 * 1024 ) {
		return new WP_Error( 'emoney_too_big', 'Dáta sú príliš veľké.', array( 'status' => 413 ) );
	}
	$user_id = get_current_user_id();
	$old     = get_user_meta( $user_id, EMONEY_META, true );
	if ( is_string( $old ) && '' !== $old && $old !== $json ) {
		// jedna záloha predošlej verzie pre prípad nechcenej zmeny
		update_user_meta( $user_id, EMONEY_META . '_prev', wp_slash( $old ) );
	}
	update_user_meta( $user_id, EMONEY_META, wp_slash( $json ) );
	return rest_ensure_response( array( 'ok' => true, 'saved' => gmdate( 'c' ) ) );
}

/**
 * Z obsahu QR kódu (alebo ručne zadaného kódu) vytiahne ID dokladu eKasa.
 */
function emoney_parse_code( $code ) {
	$code = trim( (string) $code );
	if ( preg_match( '#^https?://#i', $code ) ) {
		$query = wp_parse_url( $code, PHP_URL_QUERY );
		if ( $query ) {
			parse_str( $query, $q );
			foreach ( array( 'receiptId', 'id', 'uid' ) as $k ) {
				if ( ! empty( $q[ $k ] ) ) {
					$code = (string) $q[ $k ];
					break;
				}
			}
		}
	}
	if ( preg_match( '/\bO-[0-9A-F]{32}\b/i', $code, $m ) ) {
		return array( 'type' => 'online', 'id' => strtoupper( $m[0] ) );
	}
	if ( preg_match( '/^[0-9A-F]{32}$/i', $code ) ) {
		return array( 'type' => 'online', 'id' => 'O-' . strtoupper( $code ) );
	}
	if ( 0 === stripos( $code, 'OKP' ) || substr_count( $code, ':' ) >= 3 ) {
		return array( 'type' => 'offline', 'id' => $code );
	}
	return array( 'type' => 'unknown', 'id' => $code );
}

function emoney_num( $v ) {
	if ( is_numeric( $v ) ) {
		return (float) $v;
	}
	return (float) str_replace( array( ' ', ',' ), array( '', '.' ), (string) $v );
}

function emoney_qty_label( $qty, $unit = '' ) {
	$q = emoney_num( $qty );
	if ( ! $q ) {
		$q = 1;
	}
	$txt  = ( abs( $q - round( $q ) ) < 0.0001 ) ? (string) (int) round( $q ) : rtrim( rtrim( number_format( $q, 3, ',', '' ), '0' ), ',' );
	$unit = trim( (string) $unit );
	return $txt . ' ' . ( '' !== $unit ? $unit : 'ks' );
}

function emoney_clean_shop( $name ) {
	$name = trim( (string) $name );
	if ( '' === $name ) {
		return '';
	}
	$name = trim( explode( ',', $name )[0] );
	$name = trim( preg_replace( '/\s+(s\.\s?r\.\s?o\.?|spol\.\s?s\s?r\.\s?o\.?|a\.\s?s\.?|v\.\s?o\.\s?s\.?|k\.\s?s\.?|s\.\s?e\.?|GmbH)$/iu', '', $name ) );
	if ( function_exists( 'mb_strtoupper' ) && mb_strlen( $name ) > 3 && mb_strtoupper( $name, 'UTF-8' ) === $name && ! preg_match( '/\d/', $name ) ) {
		$name = mb_convert_case( mb_strtolower( $name, 'UTF-8' ), MB_CASE_TITLE, 'UTF-8' );
	}
	return $name;
}

function emoney_rest_ekasa( WP_REST_Request $request ) {
	$parsed = emoney_parse_code( $request->get_param( 'code' ) );
	if ( 'offline' === $parsed['type'] ) {
		return new WP_Error( 'emoney_offline', 'Toto je offline bloček (OKP). Ten eKasa online nevie vyhľadať – zapíš ho ručne.', array( 'status' => 422 ) );
	}
	if ( 'online' !== $parsed['type'] ) {
		return new WP_Error( 'emoney_bad_code', 'Toto nevyzerá ako QR kód bločku z eKasy.', array( 'status' => 422 ) );
	}

	$response = wp_remote_post(
		EMONEY_EKASA_URL,
		array(
			'timeout' => 20,
			'headers' => array(
				'Content-Type' => 'application/json',
				'Accept'       => 'application/json',
			),
			'body'    => wp_json_encode( array( 'receiptId' => $parsed['id'] ) ),
		)
	);
	if ( is_wp_error( $response ) ) {
		return new WP_Error( 'emoney_ekasa_down', 'eKasa teraz neodpovedá. Skús to o chvíľu.', array( 'status' => 502 ) );
	}
	$status = (int) wp_remote_retrieve_response_code( $response );
	$body   = json_decode( wp_remote_retrieve_body( $response ), true );
	if ( $status >= 500 ) {
		return new WP_Error( 'emoney_ekasa_down', 'eKasa teraz neodpovedá. Skús to o chvíľu.', array( 'status' => 502 ) );
	}
	$r = ( is_array( $body ) && isset( $body['receipt'] ) && is_array( $body['receipt'] ) ) ? $body['receipt'] : null;
	if ( ! $r ) {
		return new WP_Error( 'emoney_not_found', 'Doklad sa v eKase nenašiel. Nové bločky sa niekedy objavia až o pár minút.', array( 'status' => 404 ) );
	}

	$org  = isset( $r['organization'] ) && is_array( $r['organization'] ) ? $r['organization'] : array();
	$unit = isset( $r['unit'] ) && is_array( $r['unit'] ) ? $r['unit'] : array();
	$shop = '';
	foreach ( array( $org['name'] ?? '', $unit['name'] ?? '', $r['name'] ?? '' ) as $cand ) {
		if ( is_string( $cand ) && '' !== trim( $cand ) ) {
			$shop = trim( $cand );
			break;
		}
	}

	// „BILLA s.r.o.“ → „Billa“, „LIDL Slovenská republika, v.o.s.“ → „LIDL Slovenská republika“
	$shop = emoney_clean_shop( $shop );

	$date = '';
	$time = '';
	$when = (string) ( $r['issueDate'] ?? $r['createDate'] ?? '' );
	if ( preg_match( '/^(\d{1,2})\.(\d{1,2})\.(\d{4})\s+(\d{1,2}):(\d{2})/', $when, $m ) ) {
		$date = sprintf( '%04d-%02d-%02d', $m[3], $m[2], $m[1] );
		$time = sprintf( '%02d:%02d', $m[4], $m[5] );
	} elseif ( preg_match( '/^(\d{4})-(\d{2})-(\d{2})[T\s](\d{2}):(\d{2})/', $when, $m ) ) {
		$date = sprintf( '%04d-%02d-%02d', $m[1], $m[2], $m[3] );
		$time = $m[4] . ':' . $m[5];
	} else {
		$date = wp_date( 'Y-m-d' );
		$time = wp_date( 'H:i' );
	}

	$items = array();
	foreach ( ( isset( $r['items'] ) && is_array( $r['items'] ) ) ? $r['items'] : array() as $it ) {
		if ( ! is_array( $it ) ) {
			continue;
		}
		$name = trim( (string) ( $it['name'] ?? '' ) );
		if ( '' === $name ) {
			$name = 'Položka';
		}
		$items[] = array(
			'name'  => $name,
			'qty'   => emoney_qty_label( $it['quantity'] ?? 1, $it['unit'] ?? '' ),
			'price' => round( emoney_num( $it['price'] ?? 0 ), 2 ),
			'vat'   => emoney_num( $it['vatRate'] ?? 0 ),
		);
	}

	$vat = 0.0;
	foreach ( array( 'vatAmountBasic', 'vatAmountReduced', 'vatAmountReduced2', 'vatAmountZero' ) as $k ) {
		if ( isset( $r[ $k ] ) ) {
			$vat += emoney_num( $r[ $k ] );
		}
	}

	return rest_ensure_response(
		array(
			'receipt' => array(
				'code'  => (string) ( $r['receiptId'] ?? $parsed['id'] ),
				'shop'  => '' !== $shop ? $shop : 'Neznámy obchod',
				'ico'   => (string) ( $r['ico'] ?? $org['ico'] ?? '' ),
				'date'  => $date,
				'time'  => $time,
				'total' => round( emoney_num( $r['totalPrice'] ?? 0 ), 2 ),
				'vat'   => round( $vat, 2 ),
				'items' => $items,
			),
		)
	);
}

/* ---------------------------------------------------------------------------
 * Odkaz v administrácii
 * ------------------------------------------------------------------------ */

add_action(
	'admin_bar_menu',
	function ( $bar ) {
		if ( ! emoney_can_use() ) {
			return;
		}
		$bar->add_node(
			array(
				'id'    => 'emoney',
				'title' => 'eMoney',
				'href'  => home_url( '/' . emoney_slug() . '/' ),
			)
		);
	},
	90
);

add_filter(
	'plugin_action_links_' . plugin_basename( __FILE__ ),
	function ( $links ) {
		array_unshift( $links, '<a href="' . esc_url( home_url( '/' . emoney_slug() . '/' ) ) . '">Otvoriť appku</a>' );
		return $links;
	}
);
