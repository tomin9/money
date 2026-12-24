<?php
/**
 * Plugin Name:       eMoney
 * Description:       Osobná appka na výdavky: sken QR kódu bločku z eKasy, kategórie, agenti a účty. Appka beží na adrese /emoney/ a je prístupná len pre správcu webu.
 * Version:           1.6.41
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            Tomáš Pekár
 * License:           GPL-2.0-or-later
 * Text Domain:       emoney
 *
 * @package eMoney
 */

defined( 'ABSPATH' ) || exit;

define( 'EMONEY_VERSION', '1.6.41' );
define( 'EMONEY_FILE', __FILE__ );
define( 'EMONEY_DIR', plugin_dir_path( __FILE__ ) );
define( 'EMONEY_URL', plugin_dir_url( __FILE__ ) );
define( 'EMONEY_META', 'emoney_data' );
define( 'EMONEY_EKASA_URL', 'https://ekasa.financnasprava.sk/mdu/api/v1/opd/receipt/find' );

require_once EMONEY_DIR . 'presun.php';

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

/* správca + používatelia, ktorým správca povolil prístup v eMoney → Banka a prístupy */
function emoney_user_allowed( $user_id ) {
	$user_id = (int) $user_id;
	if ( $user_id <= 0 ) {
		return false;
	}
	if ( user_can( $user_id, emoney_capability() ) ) {
		return true;
	}
	return in_array( $user_id, array_map( 'intval', (array) get_option( 'emoney_users', array() ) ), true );
}

function emoney_can_use() {
	return is_user_logged_in() && emoney_user_allowed( get_current_user_id() );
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

	/* odhlásenie vo vlastnom okne eMoney (nie cez wp-login.php) */
	if ( isset( $_GET['emoney_logout'] ) ) {
		$home = home_url( '/' . emoney_slug() . '/' );
		if ( ! is_user_logged_in() ) {
			wp_safe_redirect( $home );
			exit;
		}
		$n = isset( $_REQUEST['_n'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['_n'] ) ) : '';
		if ( '' !== $n && wp_verify_nonce( $n, 'emoney_logout' ) ) {
			wp_logout();
			wp_safe_redirect( add_query_arg( 'odhlaseny', '1', $home ) );
			exit;
		}
		emoney_login_page( '', false, 'logout' );
		exit;
	}

	if ( ! is_user_logged_in() ) {
		emoney_login_page();
		exit;
	}
	if ( ! emoney_can_use() ) {
		status_header( 403 );
		emoney_login_page( 'Tento účet nemá prístup k appke eMoney.', true );
		exit;
	}
	if ( isset( $_GET['code'], $_GET['state'] ) ) {
		emoney_bank_callback( sanitize_text_field( wp_unslash( $_GET['code'] ) ), sanitize_text_field( wp_unslash( $_GET['state'] ) ) );
		exit;
	}
	emoney_output_app();
	exit;
}

/* ---------------------------------------------------------------------------
 * Vlastné prihlásenie len pre appku (v dizajne eMoney)
 * ------------------------------------------------------------------------ */

function emoney_client_ip() {
	return isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '0';
}

function emoney_logout_url() {
	return add_query_arg( array( 'emoney_logout' => '1', '_n' => wp_create_nonce( 'emoney_logout' ) ), home_url( '/' . emoney_slug() . '/' ) );
}

function emoney_login_page( $notice = '', $logged_in_without_access = false, $mode = 'login' ) {
	$error    = $notice;
	$username = '';
	$key      = 'emoney_login_fail_' . md5( emoney_client_ip() );
	$fails    = (int) get_transient( $key );

	if ( ! $logged_in_without_access && 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? '' ) && isset( $_POST['emoney_login'] ) ) {
		$username = isset( $_POST['log'] ) ? sanitize_user( wp_unslash( $_POST['log'] ) ) : '';
		if ( $fails >= 5 ) {
			$error = 'Príliš veľa neúspešných pokusov. Skús to znova o 15 minút.';
		} elseif ( ! isset( $_POST['_emoney_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_emoney_nonce'] ) ), 'emoney_login' ) ) {
			$error = 'Stránka bola otvorená príliš dlho. Skús sa prihlásiť znova.';
		} else {
			$user = wp_signon(
				array(
					'user_login'    => $username,
					'user_password' => isset( $_POST['pwd'] ) ? (string) wp_unslash( $_POST['pwd'] ) : '', // heslo sa neupravuje
					'remember'      => ! empty( $_POST['rememberme'] ),
				),
				is_ssl()
			);
			if ( is_wp_error( $user ) ) {
				set_transient( $key, $fails + 1, 15 * MINUTE_IN_SECONDS );
				$error = 'Nesprávne meno alebo heslo.';
			} else {
				delete_transient( $key );
				wp_safe_redirect( home_url( '/' . emoney_slug() . '/' ) );
				exit;
			}
		}
	}

	$slug   = emoney_slug();
	$action = home_url( '/' . $slug . '/' );
	$lost   = wp_lostpassword_url( $action );
	$logout = emoney_logout_url();
	$info   = ( 'login' === $mode && isset( $_GET['odhlaseny'] ) && ! $error ) ? 'Bol si odhlásený.' : '';
	nocache_headers();
	header( 'Content-Type: text/html; charset=utf-8' );
	?>
<!doctype html>
<html lang="sk">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, maximum-scale=1, viewport-fit=cover">
<meta name="robots" content="noindex, nofollow">
<meta name="theme-color" content="#1B1715">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
<meta name="apple-mobile-web-app-title" content="eMoney">
<title><?php echo 'logout' === $mode ? 'Odhlásenie' : 'Prihlásenie'; ?> · eMoney</title>
<link rel="manifest" href="<?php echo esc_url( home_url( '/' . $slug . '/manifest.json' ) ); ?>">
<link rel="apple-touch-icon" href="<?php echo esc_url( EMONEY_URL . 'assets/icon-180.png' ); ?>">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600&amp;display=swap" rel="stylesheet">
<style>
*{box-sizing:border-box}
html{min-height:100%;background:#111}
body{margin:0;min-height:100%;padding:calc(9vh + env(safe-area-inset-top,0px)) 20px calc(40px + env(safe-area-inset-bottom,0px));font-family:Inter,system-ui,sans-serif;color:#F3EFEB;-webkit-font-smoothing:antialiased;overscroll-behavior-y:none}
html{background:radial-gradient(90% 45% at 100% 38%,rgba(140,84,56,.38),rgba(140,84,56,0) 70%),radial-gradient(70% 35% at 0% 0%,rgba(90,70,60,.35),rgba(90,70,60,0) 70%),linear-gradient(175deg,#2A221E 0%,#1B1715 45%,#111 100%)}
.wrap{width:100%;max-width:380px;margin:0 auto;display:flex;flex-direction:column;align-items:center;gap:24px}
.logo{width:64px;height:64px;border-radius:22px;box-shadow:0 14px 40px rgba(224,104,62,.28)}
h1{margin:0;font-size:30px;font-weight:300;letter-spacing:-.02em}
.sub{margin:-18px 0 0;font-size:14px;color:#A39C96}
form{width:100%;display:flex;flex-direction:column;gap:12px}
.card{border-radius:24px;border:1px solid rgba(255,255,255,.09);background:rgba(255,255,255,.04);overflow:hidden}
.field{display:flex;flex-direction:column;padding:10px 18px 12px}
.field+.field{border-top:1px solid rgba(255,255,255,.07)}
.field label{font-size:12px;color:#A39C96}
.field input{border:0;background:transparent;color:#F3EFEB;font:inherit;font-size:17px;padding:6px 0 0;outline:none;width:100%}
.field input::placeholder{color:#6F6863}
.row{display:flex;align-items:center;justify-content:space-between;padding:4px 6px;font-size:14px;color:#CFC8C2}
.row label{display:flex;align-items:center;gap:10px}
.row input{width:20px;height:20px;accent-color:#E0683E}
.row a{color:#A39C96;text-decoration:none}
button{height:54px;border:0;border-radius:27px;background:linear-gradient(90deg,#E0683E,#F0B48E);color:#1B1715;font:inherit;font-size:16px;font-weight:600;cursor:pointer;margin-top:6px}
button:active{transform:scale(.99)}
.err{border-radius:16px;background:rgba(238,107,91,.16);color:#F3B4A9;font-size:14px;padding:12px 16px;width:100%}
.out{color:#A39C96;font-size:14px;text-decoration:none}
.ok{border-radius:16px;background:rgba(108,197,154,.14);color:#A8E0C3;font-size:14px;padding:12px 16px;width:100%}
.who{width:100%;display:flex;align-items:center;gap:14px;padding:14px 18px}
.who .av{width:44px;height:44px;border-radius:22px;background:rgba(255,255,255,.08);display:flex;align-items:center;justify-content:center;font-weight:600}
.who b{display:block;font-weight:500;font-size:16px}.who small{display:block;color:#A39C96;font-size:13px;margin-top:2px}
</style>
</head>
<body>
<main class="wrap">
<img class="logo" src="<?php echo esc_url( EMONEY_URL . 'assets/icon-180.png' ); ?>" alt="">
<h1>eMoney</h1>
<p class="sub">Tvoje bločky a výdavky</p>
<?php if ( $error ) : ?>
<div class="err" role="alert"><?php echo esc_html( $error ); ?></div>
<?php endif; ?>
<?php if ( $info ) : ?>
<div class="ok" role="status"><?php echo esc_html( $info ); ?></div>
<?php endif; ?>
<?php if ( 'logout' === $mode ) : ?>
<?php $me = wp_get_current_user(); ?>
<div class="card who"><span class="av"><?php echo esc_html( strtoupper( mb_substr( $me->display_name, 0, 1 ) ) ); ?></span><span><b><?php echo esc_html( $me->display_name ); ?></b><small><?php echo esc_html( $me->user_email ); ?></small></span></div>
<form method="post" action="<?php echo esc_url( add_query_arg( 'emoney_logout', '1', $action ) ); ?>">
<input type="hidden" name="_n" value="<?php echo esc_attr( wp_create_nonce( 'emoney_logout' ) ); ?>">
<button type="submit">Odhlásiť sa</button>
</form>
<a class="out" href="<?php echo esc_url( $action ); ?>">Zrušiť</a>
<?php elseif ( $logged_in_without_access ) : ?>
<a class="out" href="<?php echo esc_url( $logout ); ?>">Odhlásiť sa a prihlásiť iným účtom</a>
<?php else : ?>
<form method="post" action="<?php echo esc_url( $action ); ?>">
<div class="card">
<div class="field"><label for="em-log">E-mail alebo meno</label><input id="em-log" name="log" type="text" autocomplete="username" autocapitalize="off" autocorrect="off" spellcheck="false" required value="<?php echo esc_attr( $username ); ?>"></div>
<div class="field"><label for="em-pwd">Heslo</label><input id="em-pwd" name="pwd" type="password" autocomplete="current-password" required></div>
</div>
<div class="row"><label><input type="checkbox" name="rememberme" value="1" checked> Zostať prihlásený</label><a href="<?php echo esc_url( $lost ); ?>">Zabudnuté heslo?</a></div>
<?php wp_nonce_field( 'emoney_login', '_emoney_nonce' ); ?>
<input type="hidden" name="emoney_login" value="1">
<button type="submit">Prihlásiť sa</button>
</form>
<?php endif; ?>
</main>
</body>
</html>
	<?php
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
		'user'    => array(
			'id'    => $user_id,
			'name'  => wp_get_current_user()->display_name,
			'email' => wp_get_current_user()->user_email,
		),
		'logout'  => emoney_logout_url(),
		'addAccount' => emoney_logout_url(), // po odhlásení vlastné prihlasovacie okno eMoney
		'bank'    => emoney_bank_public( $user_id ),
		'fx'      => emoney_fx_rates(),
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
<meta name="viewport" content="width=device-width, initial-scale=1, maximum-scale=1, viewport-fit=cover">
<meta name="robots" content="noindex, nofollow">
<meta name="theme-color" content="#1B1715">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
<meta name="apple-mobile-web-app-title" content="eMoney">
<title>eMoney</title>
<link rel="manifest" href="<?php echo esc_url( $manifest ); ?>">
<link rel="apple-touch-icon" href="<?php echo esc_url( $icon ); ?>">
<link rel="icon" type="image/png" href="<?php echo esc_url( EMONEY_URL . 'assets/icon-512.png' ); ?>">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&amp;display=swap" rel="stylesheet">
<style>
html,body{margin:0;height:100%;background:#111111;overscroll-behavior:none;overflow:hidden;-webkit-tap-highlight-color:transparent;-webkit-text-size-adjust:100%}
#blocky-root{position:fixed;inset:0;box-sizing:border-box;padding-top:max(0px,calc(env(safe-area-inset-top,0px) - 34px));background:radial-gradient(90% 45% at 100% 38%,rgba(140,84,56,.38),rgba(140,84,56,0) 70%),radial-gradient(70% 35% at 0% 0%,rgba(90,70,60,.35),rgba(90,70,60,0) 70%),linear-gradient(175deg,#2A221E 0%,#1B1715 45%,#111111 100%)}
#blocky-root>div{height:100%}
#blocky-root,#blocky-root *{-webkit-user-select:none;user-select:none;-webkit-touch-callout:none;-webkit-tap-highlight-color:transparent}
#blocky-root input,#blocky-root textarea{-webkit-user-select:text;user-select:text;-webkit-touch-callout:default}
#blocky-root section>button:last-of-type{border-bottom-color:transparent!important}
#blocky-root [data-band]>*{pointer-events:auto}
@keyframes subIn{from{opacity:0;transform:translateY(-8px)}to{opacity:1;transform:none}}
@keyframes emSpin{to{transform:rotate(360deg)}}
@keyframes svL0{from{transform:translateX(100%)}to{transform:none}}@keyframes svL1{from{transform:translateX(100%)}to{transform:none}}@keyframes svR0{from{transform:translateX(-100%)}to{transform:none}}@keyframes svR1{from{transform:translateX(-100%)}to{transform:none}}
@media (display-mode: standalone){html,body,#blocky-root{height:calc(100vh + env(safe-area-inset-top,0px))}#blocky-root{bottom:auto}}
/* celá obrazovka iPhonu: tlačidlo + a jeho menu nad indikátorom domovskej obrazovky */
[aria-label="Pridať platbu alebo naskenovať bloček"],[data-fabmenu],[data-tabbar]{margin-bottom:max(0px,calc(env(safe-area-inset-bottom,0px) - 22px))}
input,textarea,select{font-size:16px}
</style>
<script>window.BLOCKY = <?php echo wp_json_encode( $config, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP ); ?>;</script>
</head>
<body>
<div id="blocky-root"></div>
<script>
/* iOS appka z plochy: výška okna nezahŕňa pruh s hodinami, preto by dole ostal pás – výšku dorovnáme na celú obrazovku */
(function(){var r=document.getElementById('blocky-root');function fit(){var sa=navigator.standalone||(window.matchMedia&&(matchMedia('(display-mode: standalone)').matches||matchMedia('(display-mode: fullscreen)').matches));if(!sa)return;var a=screen.width,b=screen.height,land=window.innerWidth>window.innerHeight,full=land?Math.min(a,b):Math.max(a,b),h=window.innerHeight;var H=Math.max(h,full)+'px',de=document.documentElement;de.style.height=H;document.body.style.height=H;r.style.bottom='auto';r.style.height=H;}fit();window.addEventListener('resize',fit);window.addEventListener('orientationchange',function(){setTimeout(fit,300);});})();
</script>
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

function emoney_register_bank_routes() {
	foreach ( array( 'aspsps' => 'emoney_rest_bank_aspsps', 'start' => 'emoney_rest_bank_start', 'sync' => 'emoney_rest_bank_sync', 'unlink' => 'emoney_rest_bank_unlink', 'fio' => 'emoney_rest_bank_fio' ) as $route => $cb ) {
		register_rest_route(
			'emoney/v1',
			'/bank/' . $route,
			array(
				'methods'             => 'POST',
				'callback'            => $cb,
				'permission_callback' => 'emoney_can_use',
			)
		);
	}
}
add_action( 'rest_api_init', 'emoney_register_bank_routes' );

/* ---------- prepínanie medzi účtmi na tomto zariadení ----------
 * Každé prihlásenie si v prehliadači uloží tajný kľúč zariadenia (v databáze len jeho hash).
 * Prepnutie na iný účet overí kľúč a nastaví prihlásenie bez hesla. */
function emoney_register_switch_routes() {
	register_rest_route( 'emoney/v1', '/switch/remember', array( 'methods' => 'POST', 'callback' => 'emoney_rest_switch_remember', 'permission_callback' => 'emoney_can_use' ) );
	register_rest_route( 'emoney/v1', '/switch/forget', array( 'methods' => 'POST', 'callback' => 'emoney_rest_switch_forget', 'permission_callback' => '__return_true' ) );
	register_rest_route( 'emoney/v1', '/switch/to', array( 'methods' => 'POST', 'callback' => 'emoney_rest_switch_to', 'permission_callback' => '__return_true' ) );
}
add_action( 'rest_api_init', 'emoney_register_switch_routes' );

function emoney_switch_tokens( $user_id ) {
	$t = get_user_meta( $user_id, 'emoney_devices', true );
	return is_array( $t ) ? $t : array();
}

function emoney_rest_switch_remember() {
	$user_id = get_current_user_id();
	$tokens  = emoney_switch_tokens( $user_id );
	if ( count( $tokens ) >= 10 ) {
		asort( $tokens );
		$tokens = array_slice( $tokens, -9, null, true );
	}
	$token                          = wp_generate_password( 48, false, false );
	$tokens[ hash( 'sha256', $token ) ] = time();
	update_user_meta( $user_id, 'emoney_devices', $tokens );
	$u = wp_get_current_user();
	return rest_ensure_response( array( 'id' => $user_id, 'token' => $token, 'name' => $u->display_name, 'email' => $u->user_email ) );
}

function emoney_switch_check( WP_REST_Request $req ) {
	$id    = (int) $req->get_param( 'id' );
	$token = (string) $req->get_param( 'token' );
	if ( $id <= 0 || strlen( $token ) < 20 || ! get_userdata( $id ) ) {
		return 0;
	}
	$tokens = emoney_switch_tokens( $id );
	return isset( $tokens[ hash( 'sha256', $token ) ] ) ? $id : 0;
}

function emoney_rest_switch_to( WP_REST_Request $req ) {
	$id = emoney_switch_check( $req );
	if ( ! $id ) {
		return new WP_Error( 'emoney_switch', 'Tento účet treba prihlásiť znova.', array( 'status' => 403 ) );
	}
	if ( ! emoney_user_allowed( $id ) ) {
		return new WP_Error( 'emoney_switch', 'Tento účet nemá prístup k appke eMoney.', array( 'status' => 403 ) );
	}
	$tokens = emoney_switch_tokens( $id );
	$tokens[ hash( 'sha256', (string) $req->get_param( 'token' ) ) ] = time();
	update_user_meta( $id, 'emoney_devices', $tokens );
	if ( $req->get_param( 'logout' ) && is_user_logged_in() && get_current_user_id() !== $id ) {
		wp_destroy_current_session(); // odhlásenie aktuálneho účtu a prepnutie na ďalší uložený
	}
	wp_clear_auth_cookie();
	wp_set_current_user( $id );
	wp_set_auth_cookie( $id, true, is_ssl() );
	return rest_ensure_response( array( 'ok' => true ) );
}

function emoney_rest_switch_forget( WP_REST_Request $req ) {
	$id = emoney_switch_check( $req );
	if ( $id ) {
		$tokens = emoney_switch_tokens( $id );
		unset( $tokens[ hash( 'sha256', (string) $req->get_param( 'token' ) ) ] );
		update_user_meta( $id, 'emoney_devices', $tokens );
	}
	return rest_ensure_response( array( 'ok' => true ) );
}

function emoney_rest_get_state() {
	return rest_ensure_response( array( 'data' => emoney_get_data( get_current_user_id() ) ) );
}

function emoney_rest_save_state( WP_REST_Request $request ) {
	$params  = $request->get_json_params();
	$user_id = get_current_user_id();
	$old     = get_user_meta( $user_id, EMONEY_META, true );
	if ( is_array( $params ) && isset( $params['patch'] ) && is_array( $params['patch'] ) ) {
		// appka posiela len zmenené časti – doplnia sa do uložených dát
		$data = is_string( $old ) && '' !== $old ? json_decode( $old, true ) : array();
		if ( ! is_array( $data ) ) {
			$data = array();
		}
		foreach ( $params['patch'] as $key => $value ) {
			if ( is_string( $key ) && preg_match( '/^[A-Za-z][A-Za-z0-9_]{0,40}$/', $key ) ) {
				$data[ $key ] = $value;
			}
		}
	} elseif ( is_array( $params ) && isset( $params['data'] ) && is_array( $params['data'] ) ) {
		$data = $params['data']; // staršia verzia appky posiela všetko naraz
	} else {
		return new WP_Error( 'emoney_bad_data', 'Chýbajú dáta na uloženie.', array( 'status' => 400 ) );
	}
	$json = wp_json_encode( $data, JSON_UNESCAPED_UNICODE );
	if ( false === $json ) {
		return new WP_Error( 'emoney_bad_data', 'Dáta sa nedajú uložiť.', array( 'status' => 400 ) );
	}
	if ( strlen( $json ) > 5 * 1024 * 1024 ) {
		return new WP_Error( 'emoney_too_big', 'Dáta sú príliš veľké.', array( 'status' => 413 ) );
	}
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


/* ---------------------------------------------------------------------------
 * Napojenie na banku cez Enable Banking (PSD2) – v bezplatnom režime len na
 * vlastné účty. Kľúče sa zadávajú v eMoney → Banka a prístupy.
 * ------------------------------------------------------------------------ */

define( 'EMONEY_EB_API', 'https://api.enablebanking.com' );

function emoney_eb_settings() {
	$o = get_option( 'emoney_eb', array() );
	return array(
		'app_id' => isset( $o['app_id'] ) ? (string) $o['app_id'] : '',
		'key'    => isset( $o['key'] ) ? (string) $o['key'] : '',
	);
}

function emoney_eb_redirect_url() {
	return home_url( '/' . emoney_slug() . '/' );
}

function emoney_b64url( $data ) {
	return rtrim( strtr( base64_encode( $data ), '+/', '-_' ), '=' );
}

function emoney_eb_jwt() {
	$cfg = emoney_eb_settings();
	if ( '' === $cfg['app_id'] || '' === $cfg['key'] ) {
		return new WP_Error( 'emoney_bank_cfg', 'Napojenie na banku ešte nie je nastavené (eMoney → Banka a prístupy).' );
	}
	$now     = time();
	$header  = emoney_b64url( wp_json_encode( array( 'typ' => 'JWT', 'alg' => 'RS256', 'kid' => $cfg['app_id'] ) ) );
	$payload = emoney_b64url( wp_json_encode( array( 'iss' => 'enablebanking.com', 'aud' => 'api.enablebanking.com', 'iat' => $now, 'exp' => $now + 3600 ) ) );
	$pkey    = openssl_pkey_get_private( $cfg['key'] );
	if ( ! $pkey ) {
		return new WP_Error( 'emoney_bank_key', 'Súkromný kľúč pre Enable Banking sa nedá načítať.' );
	}
	$sig = '';
	if ( ! openssl_sign( $header . '.' . $payload, $sig, $pkey, OPENSSL_ALGO_SHA256 ) ) {
		return new WP_Error( 'emoney_bank_sign', 'Podpísanie požiadavky zlyhalo.' );
	}
	return $header . '.' . $payload . '.' . emoney_b64url( $sig );
}

/* Kurzy ECB (koľko jednotiek meny za 1 €), raz za pár hodín */
function emoney_fx_rates() {
	$r = get_transient( 'emoney_fx' );
	if ( is_array( $r ) && $r ) {
		return $r;
	}
	$res = wp_remote_get( 'https://www.ecb.europa.eu/stats/eurofxref/eurofxref-daily.xml', array( 'timeout' => 8 ) );
	$out = array();
	if ( ! is_wp_error( $res ) && 200 === (int) wp_remote_retrieve_response_code( $res ) ) {
		if ( preg_match_all( "/currency='([A-Z]{3})'\\s+rate='([0-9.]+)'/", wp_remote_retrieve_body( $res ), $m, PREG_SET_ORDER ) ) {
			foreach ( $m as $x ) {
				$out[ $x[1] ] = (float) $x[2];
			}
		}
	}
	if ( $out ) {
		set_transient( 'emoney_fx', $out, 6 * HOUR_IN_SECONDS );
		update_option( 'emoney_fx_last', $out, false );
		return $out;
	}
	$last = get_option( 'emoney_fx_last' );
	return is_array( $last ) ? $last : array();
}

function emoney_eb_request( $method, $path, $body = null ) {
	$jwt = emoney_eb_jwt();
	if ( is_wp_error( $jwt ) ) {
		return $jwt;
	}
	$args = array(
		'method'  => $method,
		'timeout' => 25,
		'headers' => array(
			'Authorization' => 'Bearer ' . $jwt,
			'Content-Type'  => 'application/json',
			'Accept'        => 'application/json',
		),
	);
	if ( null !== $body ) {
		$args['body'] = wp_json_encode( $body );
	}
	$res = wp_remote_request( EMONEY_EB_API . $path, $args );
	if ( is_wp_error( $res ) ) {
		return new WP_Error( 'emoney_bank_net', 'Banka momentálne neodpovedá. Skús to neskôr.' );
	}
	$code = (int) wp_remote_retrieve_response_code( $res );
	$json = json_decode( wp_remote_retrieve_body( $res ), true );
	if ( $code < 200 || $code >= 300 ) {
		$msg = is_array( $json ) && ! empty( $json['message'] ) ? (string) $json['message'] : 'Chyba ' . $code;
		$err = is_array( $json ) ? strtoupper( (string) ( $json['error'] ?? '' ) ) : '';
		if ( 429 === $code || false !== strpos( $err, 'RATE_LIMIT' ) || false !== stripos( $msg, 'rate limit' ) || false !== stripos( $msg, 'too many' ) ) {
			return new WP_Error( 'emoney_bank_limit', 'Banka dnes už ďalšie sťahovanie nepovolila – bez tvojho prihlásenia dovoľuje len pár sťahovaní denne. Skús to zajtra, alebo v detaile účtu ťukni „Znovu pripojiť“ a prihlás sa do banky.', array( 'status' => 429 ) );
		}
		if ( false !== strpos( $err, 'SESSION' ) || false !== strpos( $err, 'EXPIRED' ) || false !== stripos( $msg, 'expired' ) ) {
			return new WP_Error( 'emoney_bank_expired', 'Prístup k banke vypršal. V detaile účtu ťukni „Znovu pripojiť“ a prihlás sa do banky.', array( 'status' => 401 ) );
		}
		if ( false !== strpos( $err, 'REDIRECT' ) || false !== stripos( $msg, 'redirect' ) ) {
			return new WP_Error( 'emoney_bank_redirect', 'Enable Banking ešte nepozná adresu tohto webu. V Control Panel uprav svoju aplikáciu a k Redirect URLs pridaj ' . emoney_eb_redirect_url(), array( 'status' => 502 ) );
		}
		return new WP_Error( 'emoney_bank_http', 'Banka vrátila chybu: ' . $msg, array( 'status' => 502 ) );
	}
	return is_array( $json ) ? $json : array();
}

function emoney_bank_links( $user_id ) {
	$l = get_user_meta( $user_id, 'emoney_bank', true );
	return is_array( $l ) ? $l : array();
}

/* čo smie vidieť appka – bez session_id */
function emoney_bank_public( $user_id ) {
	$out = array( 'configured' => '' !== emoney_eb_settings()['app_id'] && '' !== emoney_eb_settings()['key'], 'links' => array() );
	foreach ( emoney_bank_links( $user_id ) as $acc => $l ) {
		$out['links'][ $acc ] = array(
			'bank'        => isset( $l['aspsp'] ) ? $l['aspsp'] : '',
			'country'     => isset( $l['country'] ) ? $l['country'] : '',
			'provider'    => isset( $l['provider'] ) ? $l['provider'] : 'eb',
			'valid_until' => isset( $l['valid_until'] ) ? $l['valid_until'] : '',
			'iban'        => isset( $l['iban'] ) ? $l['iban'] : '',
			'synced'      => isset( $l['synced'] ) ? (int) $l['synced'] : 0,
			'accounts'    => isset( $l['accounts'] ) && is_array( $l['accounts'] ) ? array_values( $l['accounts'] ) : array(),
		);
	}
	$done = get_user_meta( $user_id, 'emoney_bank_msg', true );
	if ( $done ) {
		$out['msg'] = $done;
		delete_user_meta( $user_id, 'emoney_bank_msg' );
	}
	return $out;
}

function emoney_rest_bank_aspsps( WP_REST_Request $req ) {
	$country = strtoupper( preg_replace( '/[^A-Za-z]/', '', (string) $req->get_param( 'country' ) ) );
	$country = $country ? substr( $country, 0, 2 ) : 'SK';
	$cache   = get_transient( 'emoney_eb_aspsps_' . $country );
	if ( is_array( $cache ) ) {
		return rest_ensure_response( array( 'banks' => $cache ) );
	}
	$res = emoney_eb_request( 'GET', '/aspsps?country=' . rawurlencode( $country ) . '&psu_type=personal' );
	if ( is_wp_error( $res ) ) {
		return $res;
	}
	$banks = array();
	foreach ( (array) ( $res['aspsps'] ?? array() ) as $a ) {
		if ( empty( $a['name'] ) ) {
			continue;
		}
		$banks[] = array( 'name' => (string) $a['name'], 'country' => (string) ( $a['country'] ?? $country ), 'logo' => (string) ( $a['logo'] ?? '' ) );
	}
	set_transient( 'emoney_eb_aspsps_' . $country, $banks, DAY_IN_SECONDS );
	return rest_ensure_response( array( 'banks' => $banks ) );
}

function emoney_rest_bank_start( WP_REST_Request $req ) {
	$acc     = sanitize_key( (string) $req->get_param( 'acc' ) );
	$name    = sanitize_text_field( (string) $req->get_param( 'bank' ) );
	$country = strtoupper( substr( preg_replace( '/[^A-Za-z]/', '', (string) $req->get_param( 'country' ) ), 0, 2 ) );
	if ( '' === $acc || '' === $name || '' === $country ) {
		return new WP_Error( 'emoney_bank_args', 'Chýba účet alebo banka.', array( 'status' => 400 ) );
	}
	$state = wp_generate_password( 32, false );
	update_user_meta( get_current_user_id(), 'emoney_bank_pending', array( 'state' => $state, 'acc' => $acc, 'aspsp' => $name, 'country' => $country, 't' => time() ) );
	$res = emoney_eb_request(
		'POST',
		'/auth',
		array(
			'access'       => array( 'valid_until' => gmdate( 'Y-m-d\TH:i:s\Z', time() + 179 * DAY_IN_SECONDS ) ),
			'aspsp'        => array( 'name' => $name, 'country' => $country ),
			'state'        => $state,
			'redirect_url' => emoney_eb_redirect_url(),
			'psu_type'     => 'personal',
		)
	);
	if ( is_wp_error( $res ) ) {
		return $res;
	}
	if ( empty( $res['url'] ) ) {
		return new WP_Error( 'emoney_bank_url', 'Banka nevrátila adresu na prihlásenie.', array( 'status' => 502 ) );
	}
	return rest_ensure_response( array( 'url' => esc_url_raw( $res['url'] ) ) );
}

function emoney_bank_callback( $code, $state ) {
	$user_id = get_current_user_id();
	$pending = get_user_meta( $user_id, 'emoney_bank_pending', true );
	delete_user_meta( $user_id, 'emoney_bank_pending' );
	$back = emoney_eb_redirect_url();
	if ( ! is_array( $pending ) || empty( $pending['state'] ) || ! hash_equals( $pending['state'], $state ) || time() - (int) $pending['t'] > HOUR_IN_SECONDS ) {
		update_user_meta( $user_id, 'emoney_bank_msg', 'Prepojenie s bankou vypršalo, skús to znova.' );
		wp_safe_redirect( $back );
		return;
	}
	$res = emoney_eb_request( 'POST', '/sessions', array( 'code' => $code ) );
	if ( is_wp_error( $res ) || empty( $res['session_id'] ) ) {
		update_user_meta( $user_id, 'emoney_bank_msg', is_wp_error( $res ) ? $res->get_error_message() : 'Banka nevrátila prístup.' );
		wp_safe_redirect( $back );
		return;
	}
	$uids  = array();
	$iban  = '';
	$accts = array();
	foreach ( (array) ( $res['accounts'] ?? array() ) as $a ) {
		if ( ! empty( $a['uid'] ) ) {
			$uids[] = (string) $a['uid'];
			$ai     = (string) ( $a['account_id']['iban'] ?? '' );
			if ( '' === $iban && '' !== $ai ) {
				$iban = $ai;
			}
			$accts[] = array(
				'uid'      => (string) $a['uid'],
				'name'     => (string) ( $a['name'] ?? ( $a['product'] ?? ( $a['details'] ?? '' ) ) ),
				'product'  => (string) ( $a['product'] ?? '' ),
				'details'  => (string) ( $a['details'] ?? '' ),
				'iban'     => $ai,
				'currency' => (string) ( $a['currency'] ?? '' ),
			);
		}
	}
	$links                     = emoney_bank_links( $user_id );
	$links[ $pending['acc'] ] = array(
		'session'     => (string) $res['session_id'],
		'uids'        => $uids,
		'aspsp'       => $pending['aspsp'],
		'country'     => $pending['country'],
		'iban'        => $iban,
		'accounts'    => $accts,
		'valid_until' => (string) ( $res['access']['valid_until'] ?? '' ),
		'synced'      => 0,
		'v'           => 2,
		'fresh'       => time(), // hneď po overení v banke sa dá stiahnuť aj staršia história
	);
	update_user_meta( $user_id, 'emoney_bank', $links );
	update_user_meta( $user_id, 'emoney_bank_msg', 'ok:' . $pending['acc'] );
	wp_safe_redirect( $back );
}

function emoney_rest_bank_unlink( WP_REST_Request $req ) {
	$acc   = sanitize_key( (string) $req->get_param( 'acc' ) );
	$links = emoney_bank_links( get_current_user_id() );
	if ( isset( $links[ $acc ] ) ) {
		if ( empty( $links[ $acc ]['provider'] ) || 'fio' !== $links[ $acc ]['provider'] ) {
			emoney_eb_request( 'DELETE', '/sessions/' . rawurlencode( $links[ $acc ]['session'] ) );
		}
		unset( $links[ $acc ] );
		update_user_meta( get_current_user_id(), 'emoney_bank', $links );
	}
	return rest_ensure_response( array( 'ok' => true ) );
}

function emoney_rest_bank_sync( WP_REST_Request $req ) {
	$user_id = get_current_user_id();
	$acc     = sanitize_key( (string) $req->get_param( 'acc' ) );
	$links   = emoney_bank_links( $user_id );
	if ( ! isset( $links[ $acc ] ) ) {
		return new WP_Error( 'emoney_bank_none', 'Účet nie je prepojený s bankou.', array( 'status' => 400 ) );
	}
	$link    = $links[ $acc ];
	if ( isset( $link['provider'] ) && 'fio' === $link['provider'] ) {
		$r = emoney_fio_fetch( emoney_fio_decrypt( (string) $link['token'] ), $link['synced'] ? (int) $link['synced'] - 10 * DAY_IN_SECONDS : 0 );
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		$links[ $acc ]['synced'] = time();
		update_user_meta( $user_id, 'emoney_bank', $links );
		return rest_ensure_response( array( 'txs' => $r['txs'], 'balance' => $r['balance'], 'subs' => array( $r['sub'] ), 'synced' => time(), 'from' => $r['from'] ) );
	}
	$full    = empty( $link['v'] ) || (int) $link['v'] < 2; // prvé stiahnutie po zmene identifikátorov – celé obdobie, appka nahradí staré
	$long    = ! empty( $link['fresh'] ) && time() - (int) $link['fresh'] < 15 * MINUTE_IN_SECONDS; // tesne po pripojení: čo najdlhšia história (banky ju dávajú len hneď po overení)
	$tried   = $long;
	$lerr    = '';
	$from    = gmdate( 'Y-m-d', $long ? time() - 730 * DAY_IN_SECONDS : ( $link['synced'] && ! $full ? $link['synced'] - 10 * DAY_IN_SECONDS : time() - 90 * DAY_IN_SECONDS ) );
	$seen    = array();
	$txs     = array();
	$balance = null;
	$subs    = array();
	$meta    = array();
	foreach ( (array) ( $link['accounts'] ?? array() ) as $m ) {
		$meta[ $m['uid'] ] = $m;
	}
	foreach ( $link['uids'] as $uid ) {
		$b = emoney_eb_request( 'GET', '/accounts/' . rawurlencode( $uid ) . '/balances' );
		if ( is_wp_error( $b ) ) {
			return $b;
		}
		$sub_bal = null;
		$cur     = '';
		foreach ( (array) ( $b['balances'] ?? array() ) as $bal ) {
			if ( isset( $bal['balance_amount']['amount'] ) ) {
				$sub_bal = (float) $bal['balance_amount']['amount'];
				$cur     = (string) ( $bal['balance_amount']['currency'] ?? '' );
				break;
			}
		}
		if ( null !== $sub_bal && ( '' === $cur || 'EUR' === strtoupper( $cur ) ) ) {
			$balance = ( null === $balance ? 0 : $balance ) + $sub_bal; // do súčtu len eurové podúčty
		}
		if ( empty( $meta[ $uid ]['name'] ) || ! isset( $meta[ $uid ]['details'] ) ) {
			$d = emoney_eb_request( 'GET', '/accounts/' . rawurlencode( $uid ) . '/details' );
			if ( ! is_wp_error( $d ) ) {
				$meta[ $uid ] = array(
					'uid'      => $uid,
					'name'     => (string) ( $d['name'] ?? ( $d['product'] ?? ( $d['details'] ?? '' ) ) ),
					'product'  => (string) ( $d['product'] ?? '' ),
					'details'  => (string) ( $d['details'] ?? '' ),
					'iban'     => (string) ( $d['account_id']['iban'] ?? ( $meta[ $uid ]['iban'] ?? '' ) ),
					'currency' => (string) ( $d['currency'] ?? $cur ),
				);
			}
		}
		$subs[] = array(
			'uid'      => $uid,
			'name'     => (string) ( $meta[ $uid ]['name'] ?? '' ),
			'product'  => (string) ( $meta[ $uid ]['product'] ?? '' ),
			'details'  => (string) ( $meta[ $uid ]['details'] ?? '' ),
			'iban'     => (string) ( $meta[ $uid ]['iban'] ?? '' ),
			'currency' => '' !== $cur ? $cur : (string) ( $meta[ $uid ]['currency'] ?? '' ),
			'balance'  => $sub_bal,
		);
		$cont  = '';
		$pages = 0;
		do {
			$q = '/accounts/' . rawurlencode( $uid ) . '/transactions?date_from=' . $from . ( $long ? '&strategy=longest' : '' ) . ( $cont ? '&continuation_key=' . rawurlencode( $cont ) : '' );
			$t = emoney_eb_request( 'GET', $q );
			if ( is_wp_error( $t ) && $long && 0 === $pages ) { // banka dlhšiu históriu nedá – aspoň 90 dní
				$lerr = $t->get_error_message();
				$long = false;
				$from = gmdate( 'Y-m-d', time() - 90 * DAY_IN_SECONDS );
				$t    = emoney_eb_request( 'GET', '/accounts/' . rawurlencode( $uid ) . '/transactions?date_from=' . $from );
			}
			if ( is_wp_error( $t ) ) {
				return $t;
			}
			foreach ( (array) ( $t['transactions'] ?? array() ) as $x ) {
				$pend = isset( $x['status'] ) && 'BOOK' !== $x['status']; // nezaúčtované (napr. platby kartou) – banka ich zaúčtuje o pár dní
				if ( $pend && ! in_array( $x['status'], array( 'PDNG', 'PNDG', 'PENDING', 'INFO' ), true ) ) {
					continue;
				}
				$amt  = (float) ( $x['transaction_amount']['amount'] ?? 0 );
				$tcur = strtoupper( (string) ( $x['transaction_amount']['currency'] ?? $cur ) );
				$ind  = strtoupper( (string) ( $x['credit_debit_indicator'] ?? '' ) );
				$raw  = (string) ( $x['transaction_amount']['amount'] ?? '' );
				if ( $amt < 0 ) { // záporná suma je odchádzajúca, nech banka pošle čokoľvek
					$out = true;
				} elseif ( 'DBIT' === $ind ) {
					$out = true;
				} elseif ( 'CRDT' === $ind ) {
					$out = false;
				} else { // banka smer neposlala (napr. VÚB pri nezaúčtovaných platbách kartou): podľa znamienka, inak ide o platbu
					$out = $amt < 0 || $pend;
				}
				$amt  = $out ? -abs( $amt ) : abs( $amt );
				$who  = $out ? ( $x['creditor']['name'] ?? '' ) : ( $x['debtor']['name'] ?? '' );
				$info = is_array( $x['remittance_information'] ?? null ) ? implode( ' ', $x['remittance_information'] ) : '';
				$date = (string) ( $x['booking_date'] ?? ( $x['value_date'] ?? ( $x['transaction_date'] ?? gmdate( 'Y-m-d' ) ) ) );
				$key  = ( $pend ? 'p|' : '' ) . $uid . '|' . $date . '|' . round( $amt, 2 ) . '|' . trim( $who ) . '|' . trim( $info );
				$seen[ $key ] = isset( $seen[ $key ] ) ? $seen[ $key ] + 1 : 1; // rovnaké pohyby v ten istý deň sa rozlíšia poradím
				$id   = $key . '|' . $seen[ $key ];
				$txs[] = array(
					'uid'   => $uid,
					'id'    => substr( md5( $id ), 0, 16 ),
					'date'  => $date,
					'amt'   => round( $amt, 2 ),
					'title' => trim( $who ) !== '' ? trim( $who ) : ( trim( $info ) !== '' ? trim( $info ) : ( $out ? 'Platba' : 'Príjem' ) ),
					'note'  => $pend ? trim( 'Čaká na zaúčtovanie · ' . trim( $info ), ' ·' ) : trim( $info ),
					'pend'  => $pend ? 1 : 0,
					'cur'   => '' !== $tcur ? $tcur : 'EUR',
					'bk'    => trim( ( '' !== $ind ? $ind : '–' ) . ' · ' . ( $x['status'] ?? '–' ) . ' · ' . $raw . ( ! empty( $x['bank_transaction_code']['description'] ) ? ' · ' . $x['bank_transaction_code']['description'] : '' ) ),
				);
			}
			$cont = (string) ( $t['continuation_key'] ?? '' );
			++$pages;
		} while ( $cont && $pages < ( $long ? 60 : 20 ) );
	}
	$subs = emoney_sub_names( $subs );
	$links[ $acc ]['synced']   = time();
	$links[ $acc ]['v']        = 2;
	unset( $links[ $acc ]['fresh'] );
	$links[ $acc ]['accounts'] = array_values( $meta );
	update_user_meta( $user_id, 'emoney_bank', $links );
	$oldest = '';
	foreach ( $txs as $x ) {
		if ( '' !== $x['date'] && ( '' === $oldest || $x['date'] < $oldest ) ) {
			$oldest = $x['date'];
		}
	}
	return rest_ensure_response( array( 'txs' => $txs, 'balance' => $balance, 'subs' => $subs, 'synced' => time(), 'from' => $from, 'history' => $tried ? array( 'oldest' => $oldest, 'error' => $lerr ) : null, 'fx' => emoney_fx_rates() ) );
}

/* Revolut a pod. dávajú ako názov podúčtu meno majiteľa – vtedy sa použije typ účtu, popis alebo mena */
function emoney_sub_names( $subs ) {
	$cnt = array();
	foreach ( $subs as $s ) {
		$k         = mb_strtolower( trim( (string) $s['name'] ) );
		$cnt[ $k ] = ( $cnt[ $k ] ?? 0 ) + 1;
	}
	$used = array();
	foreach ( $subs as $i => $s ) {
		$n = trim( (string) $s['name'] );
		if ( '' === $n || $cnt[ mb_strtolower( $n ) ] > 1 ) {
			$alt = trim( (string) ( $s['details'] ?? '' ) );
			if ( '' === $alt || mb_strtolower( $alt ) === mb_strtolower( $n ) ) {
				$alt = trim( (string) ( $s['product'] ?? '' ) );
			}
			if ( '' === $alt || mb_strtolower( $alt ) === mb_strtolower( $n ) ) {
				$alt = 'Účet';
			}
			$cur = strtoupper( trim( (string) ( $s['currency'] ?? '' ) ) );
			if ( '' !== $cur && false === stripos( $alt, $cur ) ) {
				$alt .= ' ' . $cur;
			}
			$n = $alt;
		}
		$base = $n;
		$k    = 2;
		while ( isset( $used[ mb_strtolower( $n ) ] ) ) {
			$n = $base . ' ' . $k++;
		}
		$used[ mb_strtolower( $n ) ] = true;
		$subs[ $i ]['name']          = $n;
	}
	return $subs;
}

/* ---------- Fio banka cez vlastné API (token iba na čítanie) ---------- */
function emoney_fio_key() {
	return hash( 'sha256', wp_salt( 'auth' ) . 'emoney-fio', true );
}

function emoney_fio_encrypt( $plain ) {
	if ( ! function_exists( 'openssl_encrypt' ) ) {
		return 'p:' . base64_encode( $plain );
	}
	$iv = random_bytes( 16 );
	return 'e:' . base64_encode( $iv . openssl_encrypt( $plain, 'aes-256-cbc', emoney_fio_key(), OPENSSL_RAW_DATA, $iv ) );
}

function emoney_fio_decrypt( $stored ) {
	$raw = base64_decode( substr( $stored, 2 ) );
	if ( 0 === strpos( $stored, 'p:' ) ) {
		return (string) $raw;
	}
	if ( strlen( $raw ) < 17 || ! function_exists( 'openssl_decrypt' ) ) {
		return '';
	}
	return (string) openssl_decrypt( substr( $raw, 16 ), 'aes-256-cbc', emoney_fio_key(), OPENSSL_RAW_DATA, substr( $raw, 0, 16 ) );
}

/* stiahne pohyby za obdobie; Fio povolí jeden dopyt na token za 30 s */
function emoney_fio_fetch( $token, $since ) {
	if ( ! preg_match( '/^[A-Za-z0-9]{20,100}$/', $token ) ) {
		return new WP_Error( 'emoney_fio_token', 'Neplatný Fio token.', array( 'status' => 400 ) );
	}
	$from = gmdate( 'Y-m-d', max( $since, time() - 89 * DAY_IN_SECONDS ) );
	$to   = gmdate( 'Y-m-d', time() + DAY_IN_SECONDS );
	$res  = wp_remote_get( 'https://fioapi.fio.cz/v1/rest/periods/' . rawurlencode( $token ) . '/' . $from . '/' . $to . '/transactions.json', array( 'timeout' => 30 ) );
	if ( is_wp_error( $res ) ) {
		return new WP_Error( 'emoney_fio_net', 'Fio API je nedostupné: ' . $res->get_error_message(), array( 'status' => 502 ) );
	}
	$code = (int) wp_remote_retrieve_response_code( $res );
	if ( 409 === $code ) {
		return new WP_Error( 'emoney_fio_wait', 'Fio dovolí sťahovať pohyby najviac raz za 30 sekúnd. Skús to o chvíľu.', array( 'status' => 429 ) );
	}
	if ( 200 !== $code ) {
		return new WP_Error( 'emoney_fio_http', 401 === $code || 404 === $code || 500 === $code ? 'Fio token nefunguje – skontroluj, či je platný a celý.' : 'Fio vrátilo chybu ' . $code . '.', array( 'status' => 502 ) );
	}
	$j    = json_decode( wp_remote_retrieve_body( $res ), true );
	$st   = is_array( $j ) && isset( $j['accountStatement'] ) ? $j['accountStatement'] : null;
	if ( ! is_array( $st ) ) {
		return new WP_Error( 'emoney_fio_body', 'Fio vrátilo nečakanú odpoveď.', array( 'status' => 502 ) );
	}
	$info = (array) ( $st['info'] ?? array() );
	$uid  = 'fio-' . preg_replace( '/[^0-9]/', '', (string) ( $info['accountId'] ?? '' ) );
	$cur  = strtoupper( (string) ( $info['currency'] ?? 'EUR' ) );
	$bal  = isset( $info['closingBalance'] ) ? (float) $info['closingBalance'] : null;
	$txs  = array();
	$col  = function ( $x, $n ) {
		return isset( $x[ 'column' . $n ]['value'] ) ? $x[ 'column' . $n ]['value'] : '';
	};
	foreach ( (array) ( $st['transactionList']['transaction'] ?? array() ) as $x ) {
		$amt  = (float) $col( $x, 1 );
		$date = substr( (string) $col( $x, 0 ), 0, 10 );
		$who  = trim( (string) $col( $x, 10 ) );
		$msg  = trim( (string) $col( $x, 16 ) );
		$ui   = trim( (string) $col( $x, 7 ) );
		$com  = trim( (string) $col( $x, 25 ) );
		$id   = (string) $col( $x, 22 );
		$note = trim( implode( ' · ', array_unique( array_filter( array( $msg, $ui ) ) ) ) );
		$title = '' !== $who ? $who : ( '' !== $ui ? $ui : ( '' !== $msg ? $msg : ( '' !== $com ? $com : ( $amt < 0 ? 'Platba' : 'Príjem' ) ) ) );
		$txs[] = array(
			'uid'   => $uid,
			'id'    => substr( md5( $uid . '|' . ( '' !== $id ? $id : $date . $amt . $title ) ), 0, 16 ),
			'date'  => $date,
			'amt'   => round( $amt, 2 ),
			'title' => $title,
			'note'  => $note,
		);
	}
	$iban = (string) ( $info['iban'] ?? '' );
	return array(
		'txs'     => $txs,
		'balance' => 'EUR' === $cur ? $bal : null,
		'iban'    => $iban,
		'from'    => $from,
		'sub'     => array( 'uid' => $uid, 'name' => 'Fio účet', 'iban' => $iban, 'currency' => $cur, 'balance' => $bal ),
	);
}

function emoney_rest_bank_fio( WP_REST_Request $req ) {
	$user_id = get_current_user_id();
	$acc     = sanitize_key( (string) $req->get_param( 'acc' ) );
	$token   = preg_replace( '/\s+/', '', (string) $req->get_param( 'token' ) );
	if ( '' === $acc ) {
		return new WP_Error( 'emoney_bank_args', 'Chýba účet.', array( 'status' => 400 ) );
	}
	$r = emoney_fio_fetch( $token, 0 );
	if ( is_wp_error( $r ) ) {
		return $r;
	}
	$links         = emoney_bank_links( $user_id );
	$links[ $acc ] = array(
		'provider'    => 'fio',
		'token'       => emoney_fio_encrypt( $token ),
		'session'     => '',
		'uids'        => array( $r['sub']['uid'] ),
		'aspsp'       => 'Fio banka',
		'country'     => 'SK',
		'iban'        => $r['iban'],
		'accounts'    => array( array( 'uid' => $r['sub']['uid'], 'name' => 'Fio účet', 'product' => '', 'iban' => $r['iban'], 'currency' => $r['sub']['currency'] ) ),
		'valid_until' => '',
		'synced'      => time(),
	);
	update_user_meta( $user_id, 'emoney_bank', $links );
	$pub = emoney_bank_public( $user_id );
	return rest_ensure_response(
		array(
			'txs'     => $r['txs'],
			'balance' => $r['balance'],
			'subs'    => array( $r['sub'] ),
			'synced'  => time(),
			'from'    => $r['from'],
			'link'    => $pub['links'][ $acc ],
		)
	);
}

/* nastavenia kľúčov */
add_action( 'admin_menu', function () {
	add_menu_page( 'eMoney', 'eMoney', 'manage_options', 'emoney-bank', 'emoney_bank_settings_page', 'dashicons-money-alt', 30 );
	add_submenu_page( 'emoney-bank', 'eMoney – banka a prístupy', 'Banka a prístupy', 'manage_options', 'emoney-bank', 'emoney_bank_settings_page' );
	add_submenu_page( 'emoney-bank', 'Otvoriť eMoney', 'Otvoriť appku', 'read', 'emoney-open', '__return_null' );
} );

/* položka „Otvoriť appku“ vedie priamo na /emoney/ */
add_action( 'admin_init', function () {
	if ( isset( $_GET['page'] ) && 'emoney-open' === $_GET['page'] ) {
		wp_safe_redirect( home_url( '/' . emoney_slug() . '/' ) );
		exit;
	}
} );

function emoney_bank_settings_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	if ( isset( $_POST['emoney_eb_save'] ) && check_admin_referer( 'emoney_eb' ) ) {
		$cur = emoney_eb_settings();
		$key = isset( $_POST['emoney_eb_key'] ) ? trim( (string) wp_unslash( $_POST['emoney_eb_key'] ) ) : '';
		update_option(
			'emoney_eb',
			array(
				'app_id' => sanitize_text_field( wp_unslash( $_POST['emoney_eb_app'] ?? '' ) ),
				'key'    => '' !== $key ? $key : $cur['key'],
			),
			false
		);
		echo '<div class="updated"><p>Uložené.</p></div>';
	}
	if ( isset( $_POST['emoney_users_save'] ) && check_admin_referer( 'emoney_users' ) ) {
		update_option( 'emoney_users', array_values( array_filter( array_map( 'intval', (array) wp_unslash( $_POST['emoney_users'] ?? array() ) ) ) ), false );
		echo '<div class="updated"><p>Prístupy uložené.</p></div>';
	}
	$cfg = emoney_eb_settings();
	$allowed = array_map( 'intval', (array) get_option( 'emoney_users', array() ) );
	?>
	<div class="wrap">
		<h1>eMoney – napojenie na banku</h1>
		<p>Pohyby z účtov sa sťahujú cez <a href="https://enablebanking.com" target="_blank" rel="noopener">Enable Banking</a> (PSD2). Na vlastné účty je to zadarmo:</p>
		<ol>
			<li>Zaregistruj sa na enablebanking.com a v Control Panel vytvor aplikáciu typu <b>Production</b>.</li>
			<li>Ako Redirect URL zadaj: <code><?php echo esc_html( emoney_eb_redirect_url() ); ?></code>. Ak už aplikáciu máš z iného webu, novú nevytváraj: uprav ju (Edit) a túto adresu pridaj k doterajšej.</li>
			<li>Stiahni si súkromný kľúč (.pem) a skopíruj ID aplikácie.</li>
			<li>V Control Panel daj <b>Link accounts</b> a prepoj svoje banky (VÚB, Revolut…) – len tieto účty potom appka uvidí.</li>
			<li>ID a kľúč vlož sem a v appke pri účte ťukni na „Pripojiť účet“.</li>
		</ol>
		<form method="post">
			<?php wp_nonce_field( 'emoney_eb' ); ?>
			<table class="form-table">
				<tr><th><label for="emoney_eb_app">ID aplikácie</label></th><td><input type="text" class="regular-text" id="emoney_eb_app" name="emoney_eb_app" value="<?php echo esc_attr( $cfg['app_id'] ); ?>"></td></tr>
				<tr><th><label for="emoney_eb_key">Súkromný kľúč (PEM)</label></th><td><textarea id="emoney_eb_key" name="emoney_eb_key" rows="8" class="large-text code" placeholder="<?php echo $cfg['key'] ? esc_attr( 'Kľúč je uložený – nechaj prázdne, ak ho nemeníš' ) : '-----BEGIN PRIVATE KEY-----'; ?>"></textarea></td></tr>
			</table>
			<p><button type="submit" name="emoney_eb_save" class="button button-primary">Uložiť</button></p>
		</form>
		<h2>Kto môže používať eMoney</h2>
		<p>Správcovia webu majú prístup vždy. Ďalším používateľom ho tu povolíš – každý má v appke vlastné údaje. V appke sa medzi účtami prepína podržaním profilovej ikonky vľavo hore.</p>
		<form method="post">
			<?php wp_nonce_field( 'emoney_users' ); ?>
			<table class="form-table"><tr><th>Používatelia</th><td>
			<?php foreach ( get_users( array( 'orderby' => 'display_name', 'number' => 200 ) ) as $u ) : ?>
				<?php $admin = user_can( $u, emoney_capability() ); ?>
				<label style="display:block;margin:4px 0"><input type="checkbox" name="emoney_users[]" value="<?php echo (int) $u->ID; ?>" <?php checked( $admin || in_array( (int) $u->ID, $allowed, true ) ); ?> <?php disabled( $admin ); ?>> <?php echo esc_html( $u->display_name . ' (' . $u->user_email . ')' ); ?><?php echo $admin ? ' – správca' : ''; ?></label>
			<?php endforeach; ?>
			</td></tr></table>
			<p><button type="submit" name="emoney_users_save" class="button button-primary">Uložiť prístupy</button></p>
		</form>
	</div>
	<?php
}
