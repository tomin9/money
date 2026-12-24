<?php
/**
 * Presun údajov eMoney medzi webmi: zašifrovaný súbor na stiahnutie, nahratie na druhom webe a návrat späť.
 * Každý používateľ presúva len vlastné údaje. Kľúč aplikácie Enable Banking pribalí a nahrá len správca webu.
 *
 * @package eMoney
 */

defined( 'ABSPATH' ) || exit;

define( 'EMONEY_PRESUN_FORMAT', 'emoney-presun' );
define( 'EMONEY_PRESUN_ITER', 600000 );
define( 'EMONEY_PRESUN_HESLO', 10 ); // najkratšie heslo k súboru
define( 'EMONEY_PRESUN_ZALOHA', 'emoney_pred_presunom' );

add_action(
	'admin_menu',
	function () {
		if ( emoney_can_use() ) {
			add_submenu_page( 'emoney-bank', 'eMoney – presun údajov', 'Presun údajov', 'read', 'emoney-presun', 'emoney_presun_page' );
		}
	},
	20
);
add_action( 'admin_post_emoney_presun_export', 'emoney_presun_export' );
add_action( 'admin_post_emoney_presun_import', 'emoney_presun_import' );
add_action( 'admin_post_emoney_presun_undo', 'emoney_presun_undo' );

/* ---------- šifrovanie súboru (AES-256-GCM, kľúč z hesla cez PBKDF2) ---------- */

function emoney_presun_encrypt( $plain, $password ) {
	$salt = random_bytes( 16 );
	$iv   = random_bytes( 12 );
	$tag  = '';
	$key  = hash_pbkdf2( 'sha256', $password, $salt, EMONEY_PRESUN_ITER, 32, true );
	$enc  = openssl_encrypt( gzencode( $plain, 9 ), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, EMONEY_PRESUN_FORMAT );
	if ( false === $enc ) {
		return new WP_Error( 'emoney_presun', 'Súbor sa nepodarilo zašifrovať.' );
	}
	return wp_json_encode(
		array(
			'format' => EMONEY_PRESUN_FORMAT,
			'v'      => 1,
			'iter'   => EMONEY_PRESUN_ITER,
			'salt'   => base64_encode( $salt ),
			'iv'     => base64_encode( $iv ),
			'tag'    => base64_encode( $tag ),
			'data'   => base64_encode( $enc ),
		)
	);
}

function emoney_presun_decrypt( $file, $password ) {
	$j = json_decode( $file, true );
	if ( ! is_array( $j ) || EMONEY_PRESUN_FORMAT !== ( $j['format'] ?? '' ) ) {
		return new WP_Error( 'emoney_presun', 'Toto nie je súbor s údajmi z eMoney.' );
	}
	if ( 1 !== (int) ( $j['v'] ?? 0 ) ) {
		return new WP_Error( 'emoney_presun', 'Súbor je z novšej verzie eMoney. Najprv tu aktualizuj plugin.' );
	}
	$bin = array();
	foreach ( array( 'salt', 'iv', 'tag', 'data' ) as $k ) {
		$bin[ $k ] = is_string( $j[ $k ] ?? null ) ? base64_decode( $j[ $k ], true ) : false;
	}
	$iter = (int) ( $j['iter'] ?? 0 );
	if ( in_array( false, $bin, true ) || 16 !== strlen( $bin['salt'] ) || 12 !== strlen( $bin['iv'] ) || 16 !== strlen( $bin['tag'] ) || $iter < 100000 || $iter > 2000000 ) {
		return new WP_Error( 'emoney_presun', 'Súbor je poškodený. Stiahni ho znova.' );
	}
	$key = hash_pbkdf2( 'sha256', $password, $bin['salt'], $iter, 32, true );
	$gz  = openssl_decrypt( $bin['data'], 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $bin['iv'], $bin['tag'], EMONEY_PRESUN_FORMAT );
	if ( false === $gz ) {
		return new WP_Error( 'emoney_presun', 'Heslo nesedí alebo je súbor poškodený.' );
	}
	$plain = @gzdecode( $gz, 40 * 1024 * 1024 ); // phpcs:ignore -- chybu hlásime sami
	$out   = false === $plain ? null : json_decode( $plain, true );
	return is_array( $out ) ? $out : new WP_Error( 'emoney_presun', 'Súbor je poškodený. Stiahni ho znova.' );
}

/* ---------- pomocné ---------- */

function emoney_presun_url() {
	return admin_url( 'admin.php?page=emoney-presun' );
}

/** Odtlačok aplikácie Enable Banking – porovná sa, či má druhý web tú istú. Nie je tajný ani spätne čitateľný. */
function emoney_presun_app_hash( $app_id ) {
	return '' === $app_id ? '' : hash( 'sha256', 'emoney|' . $app_id );
}

/** Koľko čoho v údajoch je – na kontrolu pred presunom a po ňom. */
function emoney_presun_summary( $raw, $links ) {
	$d = is_string( $raw ) && '' !== $raw ? json_decode( $raw, true ) : array();
	$d = is_array( $d ) ? $d : array();
	$n = 0;
	foreach ( (array) ( $d['bankTx'] ?? array() ) as $list ) {
		$n += is_array( $list ) ? count( $list ) : 0;
	}
	$banks = array();
	foreach ( (array) $links as $l ) {
		$banks[] = (string) ( $l['aspsp'] ?? 'banka' );
	}
	$count = function ( $k ) use ( $d ) {
		return is_array( $d[ $k ] ?? null ) ? count( $d[ $k ] ) : 0;
	};
	return array(
		'pohyby'  => $n,
		'zaznamy' => $count( 'userRcpts' ) + $count( 'manual' ),
		'plany'   => $count( 'planned' ),
		'agenti'  => $count( 'agents' ),
		'banky'   => $banks,
	);
}

function emoney_presun_summary_text( $s ) {
	return sprintf(
		'pohyby z banky: %d, bločky a ručné záznamy: %d, plánované platby: %d, agenti: %d, prepojené banky: %s',
		$s['pohyby'],
		$s['zaznamy'],
		$s['plany'],
		$s['agenti'],
		$s['banky'] ? implode( ', ', $s['banky'] ) : 'žiadne'
	);
}

function emoney_presun_back( $msg, $ok = false ) {
	set_transient( 'emoney_presun_msg_' . get_current_user_id(), array( 'ok' => $ok, 'msg' => (array) $msg ), 5 * MINUTE_IN_SECONDS );
	wp_safe_redirect( emoney_presun_url() );
	exit;
}

function emoney_presun_guard( $action ) {
	if ( ! emoney_can_use() ) {
		wp_die( 'Tento účet nemá prístup k appke eMoney.', '', array( 'response' => 403 ) );
	}
	check_admin_referer( $action );
	if ( ! function_exists( 'openssl_encrypt' ) || ! in_array( 'aes-256-gcm', openssl_get_cipher_methods(), true ) || ! function_exists( 'gzencode' ) ) {
		emoney_presun_back( 'Na tomto hostingu chýba šifrovanie (OpenSSL) alebo zlib, bez nich sa údaje presunúť nedajú.' );
	}
}

/* ---------- stiahnutie ---------- */

function emoney_presun_payload( $user_id, $with_bank, $with_key ) {
	$raw = get_user_meta( $user_id, EMONEY_META, true );
	$cfg = emoney_eb_settings();
	$out = array(
		'verzia'    => EMONEY_VERSION,
		'web'       => home_url( '/' ),
		'vytvorene' => gmdate( 'c' ),
		'data'      => is_string( $raw ) ? $raw : '',
		'app'       => emoney_presun_app_hash( $cfg['app_id'] ),
	);
	if ( $with_bank ) {
		$out['banka'] = array();
		foreach ( emoney_bank_links( $user_id ) as $acc => $l ) {
			if ( 'fio' === ( $l['provider'] ?? '' ) ) {
				$l['token'] = emoney_fio_decrypt( (string) ( $l['token'] ?? '' ) ); // každý web má vlastný šifrovací kľúč, na druhom sa zašifruje nanovo
			}
			unset( $l['fresh'] );
			$out['banka'][ $acc ] = $l;
		}
		if ( $with_key && '' !== $cfg['app_id'] && '' !== $cfg['key'] ) {
			$out['eb'] = $cfg;
		}
	}
	return $out;
}

function emoney_presun_export() {
	emoney_presun_guard( 'emoney_presun_export' );
	$p1 = isset( $_POST['heslo'] ) ? (string) wp_unslash( $_POST['heslo'] ) : ''; // phpcs:ignore -- heslo sa neupravuje
	$p2 = isset( $_POST['heslo2'] ) ? (string) wp_unslash( $_POST['heslo2'] ) : ''; // phpcs:ignore
	if ( mb_strlen( $p1 ) < EMONEY_PRESUN_HESLO ) {
		emoney_presun_back( 'Heslo k súboru musí mať aspoň ' . EMONEY_PRESUN_HESLO . ' znakov.' );
	}
	if ( $p1 !== $p2 ) {
		emoney_presun_back( 'Heslá sa nezhodujú.' );
	}
	$bank = ! empty( $_POST['banka'] );
	$json = wp_json_encode( emoney_presun_payload( get_current_user_id(), $bank, $bank && current_user_can( 'manage_options' ) ), JSON_UNESCAPED_UNICODE );
	$file = false === $json ? new WP_Error( 'emoney_presun', 'Údaje sa nedajú pripraviť.' ) : emoney_presun_encrypt( $json, $p1 );
	if ( is_wp_error( $file ) ) {
		emoney_presun_back( $file->get_error_message() );
	}
	while ( ob_get_level() ) {
		ob_end_clean();
	}
	nocache_headers();
	header( 'Content-Type: application/octet-stream' );
	header( 'Content-Disposition: attachment; filename="emoney-presun-' . wp_date( 'Y-m-d' ) . '.json"' );
	header( 'Content-Length: ' . strlen( $file ) );
	header( 'X-Content-Type-Options: nosniff' );
	echo $file; // phpcs:ignore -- zašifrovaný súbor
	exit;
}

/* ---------- nahratie ---------- */

/** Zo súboru vyberie len to, čo eMoney pozná. */
function emoney_presun_clean( $p ) {
	$raw = is_string( $p['data'] ?? null ) ? $p['data'] : '';
	if ( '' !== $raw && ! is_array( json_decode( $raw, true ) ) ) {
		return new WP_Error( 'emoney_presun', 'Údaje v súbore sa nedajú prečítať.' );
	}
	if ( strlen( $raw ) > 5 * 1024 * 1024 ) {
		return new WP_Error( 'emoney_presun', 'Údaje v súbore sú príliš veľké.' );
	}
	$links = null;
	if ( is_array( $p['banka'] ?? null ) ) {
		$links = array();
		foreach ( $p['banka'] as $acc => $l ) {
			$acc = sanitize_key( (string) $acc );
			if ( '' === $acc || ! is_array( $l ) || ! is_array( $l['uids'] ?? null ) ) {
				continue;
			}
			if ( 'fio' === ( $l['provider'] ?? '' ) ) {
				if ( '' === (string) ( $l['token'] ?? '' ) ) {
					continue; // bez tokenu je prepojenie nepoužiteľné, Fio sa pripojí nanovo
				}
				$l['token'] = emoney_fio_encrypt( (string) $l['token'] );
			}
			$links[ $acc ] = $l;
		}
	}
	$eb = null;
	if ( is_array( $p['eb'] ?? null ) && ! empty( $p['eb']['app_id'] ) && ! empty( $p['eb']['key'] ) && openssl_pkey_get_private( (string) $p['eb']['key'] ) ) {
		$eb = array( 'app_id' => sanitize_text_field( (string) $p['eb']['app_id'] ), 'key' => (string) $p['eb']['key'] );
	}
	return array( 'data' => $raw, 'banka' => $links, 'eb' => $eb, 'app' => is_string( $p['app'] ?? null ) ? $p['app'] : '' );
}

/**
 * Uloží údaje zo súboru k používateľovi. Predošlý stav odloží, aby sa dal vrátiť.
 *
 * @return array|WP_Error Správy pre človeka.
 */
function emoney_presun_apply( $user_id, $payload, $replace ) {
	$new = emoney_presun_clean( $payload );
	if ( is_wp_error( $new ) ) {
		return $new;
	}
	$old_raw   = get_user_meta( $user_id, EMONEY_META, true );
	$old_raw   = is_string( $old_raw ) ? $old_raw : '';
	$old_links = emoney_bank_links( $user_id );
	$old       = emoney_presun_summary( $old_raw, $old_links );
	$cfg       = emoney_eb_settings();
	$admin     = user_can( $user_id, 'manage_options' );
	if ( ! $replace && ( $old['pohyby'] || $old['zaznamy'] || $old['plany'] || $old['banky'] ) ) {
		return new WP_Error( 'emoney_presun', 'Na tomto webe už v eMoney údaje máš (' . emoney_presun_summary_text( $old ) . '). Ak ich chceš nahradiť, zaškrtni „Nahradiť údaje, ktoré tu už mám“.' );
	}
	if ( ! $replace && $new['eb'] && $admin && '' !== $cfg['app_id'] && $cfg['app_id'] !== $new['eb']['app_id'] ) {
		return new WP_Error( 'emoney_presun', 'Tento web už má nastavenú inú aplikáciu Enable Banking. Ak ju chceš nahradiť tou zo súboru, zaškrtni „Nahradiť údaje, ktoré tu už mám“.' );
	}

	$set_eb = $new['eb'] && $admin && $new['eb'] !== $cfg;
	$backup = array( 't' => time(), 'data' => $old_raw, 'banka' => $old_links );
	if ( $set_eb ) {
		$backup['eb'] = $cfg;
	}
	update_user_meta( $user_id, EMONEY_PRESUN_ZALOHA, wp_slash( $backup ) );

	if ( '' === $new['data'] ) {
		delete_user_meta( $user_id, EMONEY_META );
	} else {
		update_user_meta( $user_id, EMONEY_META, wp_slash( $new['data'] ) );
	}
	// prepojenia patria k účtom v údajoch, staré by po výmene údajov ukazovali na nesprávny účet
	update_user_meta( $user_id, 'emoney_bank', wp_slash( $new['banka'] ?? array() ) );
	if ( $set_eb ) {
		update_option( 'emoney_eb', $new['eb'], false );
	}

	$saved_raw = get_user_meta( $user_id, EMONEY_META, true );
	if ( ( is_string( $saved_raw ) ? $saved_raw : '' ) !== $new['data'] ) {
		emoney_presun_restore( $user_id );
		return new WP_Error( 'emoney_presun', 'Databáza údaje neuložila celé, preto som vrátil pôvodný stav.' );
	}
	$msg = array( 'Údaje sú nahraté: ' . emoney_presun_summary_text( emoney_presun_summary( $saved_raw, emoney_bank_links( $user_id ) ) ) . '.' );
	$eb_links = array_filter(
		emoney_bank_links( $user_id ),
		function ( $l ) {
			return 'fio' !== ( $l['provider'] ?? '' );
		}
	);
	if ( $eb_links && emoney_presun_app_hash( emoney_eb_settings()['app_id'] ) !== $new['app'] ) {
		$msg[] = 'Sťahovanie z banky zatiaľ nepôjde: správca webu musí v časti „Banka a prístupy“ nastaviť tú istú aplikáciu Enable Banking ako na pôvodnom webe.';
	} elseif ( $eb_links ) {
		$msg[] = 'Prístup k banke je spoločný pre oba weby. Na pôvodnom webe účet v appke neodpájaj, zrušil by sa aj tu.';
	}
	return $msg;
}

function emoney_presun_import() {
	emoney_presun_guard( 'emoney_presun_import' );
	$f   = isset( $_FILES['subor'] ) && is_array( $_FILES['subor'] ) ? $_FILES['subor'] : array(); // phpcs:ignore
	$err = (int) ( $f['error'] ?? UPLOAD_ERR_NO_FILE );
	if ( UPLOAD_ERR_NO_FILE === $err ) {
		emoney_presun_back( 'Vyber súbor, ktorý si stiahol z pôvodného webu.' );
	}
	if ( UPLOAD_ERR_INI_SIZE === $err || UPLOAD_ERR_FORM_SIZE === $err ) {
		emoney_presun_back( 'Súbor je väčší, než tento hosting dovolí nahrať (' . size_format( wp_max_upload_size() ) . ').' );
	}
	if ( UPLOAD_ERR_OK !== $err || ! is_uploaded_file( (string) $f['tmp_name'] ) ) {
		emoney_presun_back( 'Súbor sa nepodarilo nahrať. Skús to znova.' );
	}
	$file    = (string) file_get_contents( $f['tmp_name'] ); // phpcs:ignore
	$payload = emoney_presun_decrypt( $file, isset( $_POST['heslo'] ) ? (string) wp_unslash( $_POST['heslo'] ) : '' ); // phpcs:ignore -- heslo sa neupravuje
	$res     = is_wp_error( $payload ) ? $payload : emoney_presun_apply( get_current_user_id(), $payload, ! empty( $_POST['nahradit'] ) );
	if ( is_wp_error( $res ) ) {
		emoney_presun_back( $res->get_error_message() );
	}
	emoney_presun_back( $res, true );
}

/* ---------- návrat ---------- */

function emoney_presun_restore( $user_id ) {
	$b = get_user_meta( $user_id, EMONEY_PRESUN_ZALOHA, true );
	if ( ! is_array( $b ) ) {
		return false;
	}
	if ( '' === (string) $b['data'] ) {
		delete_user_meta( $user_id, EMONEY_META );
	} else {
		update_user_meta( $user_id, EMONEY_META, wp_slash( $b['data'] ) );
	}
	update_user_meta( $user_id, 'emoney_bank', wp_slash( (array) $b['banka'] ) );
	if ( isset( $b['eb'] ) && user_can( $user_id, 'manage_options' ) ) {
		update_option( 'emoney_eb', $b['eb'], false );
	}
	delete_user_meta( $user_id, EMONEY_PRESUN_ZALOHA );
	return true;
}

function emoney_presun_undo() {
	emoney_presun_guard( 'emoney_presun_undo' );
	if ( emoney_presun_restore( get_current_user_id() ) ) {
		emoney_presun_back( 'Vrátil som stav pred nahratím.', true );
	}
	emoney_presun_back( 'Nie je čo vrátiť.' );
}

/* ---------- stránka ---------- */

function emoney_presun_page() {
	if ( ! emoney_can_use() ) {
		return;
	}
	$user_id = get_current_user_id();
	$key     = 'emoney_presun_msg_' . $user_id;
	$msg     = get_transient( $key );
	delete_transient( $key );
	$zaloha = get_user_meta( $user_id, EMONEY_PRESUN_ZALOHA, true );
	$post   = esc_url( admin_url( 'admin-post.php' ) );
	?>
	<div class="wrap">
		<h1>eMoney – presun údajov</h1>
		<?php if ( is_array( $msg ) ) : ?>
			<div class="notice notice-<?php echo $msg['ok'] ? 'success' : 'error'; ?>"><?php foreach ( $msg['msg'] as $m ) : ?><p><?php echo esc_html( $m ); ?></p><?php endforeach; ?></div>
		<?php endif; ?>
		<p>Presunie tvoje údaje z eMoney na iný web. Na tomto webe máš teraz: <?php echo esc_html( emoney_presun_summary_text( emoney_presun_summary( get_user_meta( $user_id, EMONEY_META, true ), emoney_bank_links( $user_id ) ) ) ); ?>.</p>

		<h2>1. Stiahnuť z tohto webu</h2>
		<p>Súbor je zašifrovaný heslom, ktoré si zvolíš. Bez hesla sa nedá otvoriť, preto si ho zapamätaj. Údaje na tomto webe sa nezmenia.</p>
		<form method="post" action="<?php echo $post; // phpcs:ignore ?>">
			<input type="hidden" name="action" value="emoney_presun_export">
			<?php wp_nonce_field( 'emoney_presun_export' ); ?>
			<table class="form-table">
				<tr><th><label for="em-h1">Heslo k súboru</label></th><td><input type="password" id="em-h1" name="heslo" class="regular-text" minlength="<?php echo (int) EMONEY_PRESUN_HESLO; ?>" autocomplete="new-password" required> <span class="description">aspoň <?php echo (int) EMONEY_PRESUN_HESLO; ?> znakov</span></td></tr>
				<tr><th><label for="em-h2">Heslo ešte raz</label></th><td><input type="password" id="em-h2" name="heslo2" class="regular-text" autocomplete="new-password" required></td></tr>
				<tr><th>Banka</th><td><label><input type="checkbox" name="banka" value="1" checked> Pribaliť aj prístup k banke, aby si sa na novom webe nemusel znova prihlasovať do banky</label></td></tr>
			</table>
			<p><button type="submit" class="button button-primary">Stiahnuť súbor</button></p>
		</form>

		<h2>2. Nahrať na tento web</h2>
		<p>Pred nahratím zavri appku eMoney tohto webu vo všetkých oknách aj v telefóne, aby neprepísala nové údaje starými.</p>
		<form method="post" action="<?php echo $post; // phpcs:ignore ?>" enctype="multipart/form-data">
			<input type="hidden" name="action" value="emoney_presun_import">
			<?php wp_nonce_field( 'emoney_presun_import' ); ?>
			<table class="form-table">
				<tr><th><label for="em-f">Súbor</label></th><td><input type="file" id="em-f" name="subor" accept=".json,application/json,application/octet-stream" required></td></tr>
				<tr><th><label for="em-h3">Heslo k súboru</label></th><td><input type="password" id="em-h3" name="heslo" class="regular-text" autocomplete="off" required></td></tr>
				<tr><th>Doterajšie údaje</th><td><label><input type="checkbox" name="nahradit" value="1"> Nahradiť údaje, ktoré tu už mám</label></td></tr>
			</table>
			<p><button type="submit" class="button button-primary">Nahrať údaje</button></p>
		</form>

		<?php if ( is_array( $zaloha ) ) : ?>
			<h2>Vrátiť späť</h2>
			<p>Údaje sa sem naposledy nahrali <?php echo esc_html( wp_date( 'j. n. Y H:i', (int) $zaloha['t'] ) ); ?>. Predtým tu bolo: <?php echo esc_html( emoney_presun_summary_text( emoney_presun_summary( $zaloha['data'], $zaloha['banka'] ) ) ); ?>.</p>
			<form method="post" action="<?php echo $post; // phpcs:ignore ?>" onsubmit="return confirm('Vrátiť stav pred nahratím? Všetko, čo pribudlo po ňom, sa stratí.');">
				<input type="hidden" name="action" value="emoney_presun_undo">
				<?php wp_nonce_field( 'emoney_presun_undo' ); ?>
				<p><button type="submit" class="button">Vrátiť stav pred nahratím</button></p>
			</form>
		<?php endif; ?>
	</div>
	<?php
}
