<?php
/**
 * Rastreamento de cliques nos sites dos clientes (WhatsApp, telefone, e-mail e formulários).
 *
 * Fluxo:
 *  1. Cada site recebe UMA linha no cabeçalho: <script src=".../wp-json/dmarts-ads/v1/tag?site=slug" async></script>.
 *  2. A tag guarda a origem do visitante (gclid, UTMs, campanha) e envia cada clique de contato para /hit.
 *  3. O painel valida o domínio, grava uma cópia leve (tabela dmads_clicks) e a ponte de cliques
 *     (Apps Script na conta Google do César) copia tudo para a planilha de cada cliente — o registro oficial.
 *
 * Privacidade: nada do que a pessoa digita é lido. O IP vira um código (hash com sal do site) e nunca é guardado puro.
 * gclid e IP não aparecem no painel nem nos relatórios: só contagens.
 *
 * @package dmarts-ads
 */

defined( 'ABSPATH' ) || exit;

define( 'DMADS_CLICKS_DB', '2' );
define( 'DMADS_CLICKS_KEEP_DAYS', 180 ); // a planilha guarda para sempre; o painel só os últimos meses.

function dmads_clicks_table() {
	global $wpdb;
	return $wpdb->prefix . 'dmads_clicks';
}

/** Colunas na ordem da planilha (a ponte usa esta ordem). */
function dmads_clicks_sheet_columns() {
	return array( 'ID', 'Data e hora', 'Site', 'Tipo', 'Destino', 'Rótulo', 'Origem', 'Campanha (UTM)', 'ID da campanha', 'Palavra (UTM)', 'Conteúdo (UTM)', 'Fonte (UTM)', 'Mídia (UTM)', 'gclid', 'gbraid', 'wbraid', 'Página do clique', 'Página de entrada', 'Chegada pelo anúncio', 'Visitante', 'IP (código)', 'Dispositivo', 'Grupo de anúncios', 'Correspondência', 'Rede' );
}

function dmads_clicks_install() {
	global $wpdb;
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	$t       = dmads_clicks_table();
	$charset = $wpdb->get_charset_collate();
	dbDelta(
		"CREATE TABLE {$t} (
		id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
		at datetime NOT NULL,
		site varchar(40) NOT NULL,
		type varchar(12) NOT NULL,
		target varchar(40) NOT NULL DEFAULT '',
		label varchar(60) NOT NULL DEFAULT '',
		origin varchar(20) NOT NULL DEFAULT '',
		utm_campaign varchar(150) NOT NULL DEFAULT '',
		campaign_id varchar(24) NOT NULL DEFAULT '',
		utm_term varchar(150) NOT NULL DEFAULT '',
		utm_content varchar(150) NOT NULL DEFAULT '',
		utm_source varchar(100) NOT NULL DEFAULT '',
		utm_medium varchar(100) NOT NULL DEFAULT '',
		gclid varchar(255) NOT NULL DEFAULT '',
		gbraid varchar(255) NOT NULL DEFAULT '',
		wbraid varchar(255) NOT NULL DEFAULT '',
		page varchar(255) NOT NULL DEFAULT '',
		landing varchar(255) NOT NULL DEFAULT '',
		arrived_at datetime NULL,
		visitor varchar(32) NOT NULL DEFAULT '',
		ip_hash varchar(16) NOT NULL DEFAULT '',
		device varchar(10) NOT NULL DEFAULT '',
		adgroup varchar(150) NOT NULL DEFAULT '',
		matchtype varchar(12) NOT NULL DEFAULT '',
		network varchar(12) NOT NULL DEFAULT '',
		synced tinyint(1) NOT NULL DEFAULT 0,
		PRIMARY KEY  (id),
		KEY site_at (site, at),
		KEY ip_at (ip_hash, at),
		KEY synced (synced)
		) {$charset};"
	);
	update_option( 'dmads_clicks_db', DMADS_CLICKS_DB, false );
}

// 1.7.1: nomes dos números da Chama Quente informados pelo César (só se ainda não houver nomes).
add_action( 'init', function () {
	if ( get_option( 'dmads_tag_mig' ) === '171' ) {
		return;
	}
	$all = dmads_tag_sites();
	if ( isset( $all['chamaquente'] ) && empty( $all['chamaquente']['labels'] ) ) {
		$all['chamaquente']['labels'] = array(
			'5511957296864' => 'Nora (principal)',
			'5511980385654' => 'Alexandre (24 h)',
			'5511994085209' => 'Alexandre',
			'551150112404'  => 'Fixo central',
		);
		update_option( 'dmads_tag_sites', $all, false );
	}
	update_option( 'dmads_tag_mig', '171', false );
}, 20 );

// 1.7.2: os dois fixos da Chama Quente.
add_action( 'init', function () {
	if ( get_option( 'dmads_tag_mig2' ) === '172' ) {
		return;
	}
	$all = dmads_tag_sites();
	if ( isset( $all['chamaquente'] ) ) {
		$labels                  = (array) $all['chamaquente']['labels'];
		$labels['551155662173'] = 'Fixo comercial';
		$labels['551150112404'] = 'Fixo 24 h';
		$all['chamaquente']['labels'] = $labels; // atribuição direta: array_merge renumeraria as chaves numéricas.
		update_option( 'dmads_tag_sites', $all, false );
	}
	update_option( 'dmads_tag_mig2', '172', false );
}, 21 );

add_action( 'init', function () {
	if ( get_option( 'dmads_clicks_db' ) !== DMADS_CLICKS_DB ) {
		dmads_clicks_install();
	}
	if ( ! wp_next_scheduled( 'dmads_clicks_cleanup' ) ) {
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'dmads_clicks_cleanup' );
	}
} );

// Limpeza: apaga do painel só o que já está na planilha e passou do prazo.
add_action( 'dmads_clicks_cleanup', function () {
	global $wpdb;
	$t   = dmads_clicks_table();
	$lim = wp_date( 'Y-m-d H:i:s', time() - DMADS_CLICKS_KEEP_DAYS * DAY_IN_SECONDS );
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$t} WHERE synced = 1 AND at < %s", $lim ) ); // phpcs:ignore WordPress.DB
} );

/* ---------------------------------------------------------------------
 * Sites cadastrados
 * ------------------------------------------------------------------ */

function dmads_tag_settings() {
	$s = get_option( 'dmads_tag_settings', array() );
	$s = is_array( $s ) ? $s : array();
	if ( empty( $s['token'] ) ) {
		$s['token'] = wp_generate_password( 40, false, false );
		update_option( 'dmads_tag_settings', $s, false );
	}
	return $s + array( 'bridge_at' => '', 'bridge_error' => '' );
}

function dmads_tag_sites() {
	$v = get_option( 'dmads_tag_sites', null );
	if ( null === $v ) {
		// Primeira vez: já deixa os três sites combinados (domínio da Chama Quente conhecido; os outros o César completa).
		$v = array(
			'chamaquente' => array( 'slug' => 'chamaquente', 'client' => 'Aquecedores Chama Quente', 'domains' => array( 'assistenciaaquecedorsp.com.br' ), 'linkify' => true, 'ddd' => '11', 'labels' => array(), 'wa_numbers' => array( '5511957296864', '5511994085209', '5511980385654' ), 'sheet_id' => '1gVI3CrNgsDsg_n4AvHBVJjVKinOZlX3C5hUMQEKM80s', 'enabled' => true ),
			'jabaquara'   => array( 'slug' => 'jabaquara', 'client' => 'Aquecedores Jabaquara', 'domains' => array(), 'linkify' => false, 'ddd' => '11', 'labels' => array(), 'wa_numbers' => array(), 'sheet_id' => '1Yr3azpLjPVX-aEvW52a2Am0upwrzeBHrkY1_SWVCrJw', 'enabled' => true ),
			'mega'        => array( 'slug' => 'mega', 'client' => 'Aquecedores Mega', 'domains' => array(), 'linkify' => false, 'ddd' => '11', 'labels' => array(), 'wa_numbers' => array(), 'sheet_id' => '14wFL8oXhkALeDgKEibYNH8btr1oiOTTq5bpPDkgNVuQ', 'enabled' => true ),
		);
		update_option( 'dmads_tag_sites', $v, false );
	}
	return is_array( $v ) ? $v : array();
}

function dmads_tag_site( $slug ) {
	$all = dmads_tag_sites();
	return isset( $all[ $slug ] ) ? $all[ $slug ] : null;
}

/** Só dígitos; números brasileiros ficam com 55 na frente. */
function dmads_norm_phone( $s, $ddd = '11' ) {
	$d = preg_replace( '/\D+/', '', (string) $s );
	if ( '' === $d ) {
		return '';
	}
	$d = ltrim( $d, '0' );
	if ( strlen( $d ) === 8 || strlen( $d ) === 9 ) {
		$d = $ddd . $d;
	}
	if ( strlen( $d ) === 10 || strlen( $d ) === 11 ) {
		$d = '55' . $d;
	}
	return substr( $d, 0, 15 );
}

function dmads_clean_domain( $d ) {
	$d = strtolower( trim( (string) $d ) );
	$d = preg_replace( '#^[a-z]+://#', '', $d );
	$d = preg_replace( '#[/?:].*$#', '', $d );
	$d = preg_replace( '/^www\./', '', $d );
	return preg_match( '/^[a-z0-9.-]+\.[a-z]{2,}$/', $d ) ? $d : '';
}

function dmads_tag_site_save( $in ) {
	$in   = (array) $in;
	$all  = dmads_tag_sites();
	$slug = sanitize_key( isset( $in['slug'] ) ? $in['slug'] : '' );
	if ( '' === $slug && ! empty( $in['client'] ) ) {
		$slug = substr( preg_replace( '/[^a-z0-9]+/', '', strtolower( remove_accents( preg_replace( '/^aquecedores?\s+/i', '', (string) $in['client'] ) ) ) ), 0, 30 );
	}
	if ( '' === $slug ) {
		return new WP_Error( 'dmads_site', 'Informe o cliente.', array( 'status' => 400 ) );
	}
	$cur = isset( $all[ $slug ] ) ? $all[ $slug ] : array( 'slug' => $slug, 'client' => '', 'domains' => array(), 'linkify' => false, 'ddd' => '11', 'labels' => array(), 'wa_numbers' => array(), 'sheet_id' => '', 'enabled' => true );
	if ( ! empty( $in['delete'] ) ) {
		unset( $all[ $slug ] );
		update_option( 'dmads_tag_sites', $all, false );
		return array( 'deleted' => $slug );
	}
	if ( isset( $in['client'] ) ) {
		$c             = dmads_resolve_client( $in['client'] );
		$cur['client'] = is_wp_error( $c ) ? sanitize_text_field( $in['client'] ) : $c;
	}
	if ( isset( $in['domains'] ) ) {
		$list = is_array( $in['domains'] ) ? $in['domains'] : preg_split( '/[\s,;]+/', (string) $in['domains'] );
		$cur['domains'] = array_values( array_unique( array_filter( array_map( 'dmads_clean_domain', $list ) ) ) );
	}
	if ( isset( $in['linkify'] ) ) {
		$cur['linkify'] = (bool) $in['linkify'];
	}
	if ( isset( $in['enabled'] ) ) {
		$cur['enabled'] = (bool) $in['enabled'];
	}
	if ( isset( $in['ddd'] ) ) {
		$cur['ddd'] = preg_match( '/^\d{2}$/', (string) $in['ddd'] ) ? (string) $in['ddd'] : '11';
	}
	if ( isset( $in['sheet_id'] ) ) {
		$sid = (string) $in['sheet_id'];
		if ( preg_match( '#/d/([a-zA-Z0-9_-]{20,})#', $sid, $m ) ) {
			$sid = $m[1];
		}
		$cur['sheet_id'] = preg_match( '/^[a-zA-Z0-9_-]{20,}$/', $sid ) ? $sid : '';
	}
	if ( isset( $in['wa_numbers'] ) ) {
		$list = is_array( $in['wa_numbers'] ) ? $in['wa_numbers'] : preg_split( '/[\r\n,;]+/', (string) $in['wa_numbers'] );
		$cur['wa_numbers'] = array_values( array_unique( array_filter( array_map( function ( $n ) use ( $cur ) {
			$d = dmads_norm_phone( $n, $cur['ddd'] );
			return strlen( $d ) >= 12 ? $d : '';
		}, $list ) ) ) );
	}
	if ( isset( $in['labels'] ) ) {
		// Aceita objeto {numero: rotulo} ou texto "11 95729-6864 = Nora" por linha.
		$labels = array();
		$src    = $in['labels'];
		if ( is_string( $src ) ) {
			foreach ( preg_split( '/\r?\n/', $src ) as $line ) {
				$p = preg_split( '/\s*[=:]\s*/', trim( $line ), 2 );
				if ( count( $p ) === 2 ) {
					$labels[ dmads_norm_phone( $p[0], $cur['ddd'] ) ] = $p[1];
				}
			}
		} else {
			foreach ( (array) $src as $k => $l ) {
				$labels[ dmads_norm_phone( $k, $cur['ddd'] ) ] = $l;
			}
		}
		$cur['labels'] = array();
		foreach ( $labels as $k => $l ) {
			if ( strlen( $k ) >= 10 && '' !== trim( (string) $l ) ) {
				$cur['labels'][ $k ] = substr( sanitize_text_field( $l ), 0, 40 );
			}
		}
	}
	$all[ $slug ] = $cur;
	ksort( $all );
	update_option( 'dmads_tag_sites', $all, false );
	return $cur;
}

function dmads_tag_url( $slug ) {
	return add_query_arg( 'site', rawurlencode( $slug ), rest_url( 'dmarts-ads/v1/tag' ) );
}

function dmads_tag_snippet( $slug ) {
	return '<script src="' . esc_url( dmads_tag_url( $slug ) ) . '" async></script>';
}

/* ---------------------------------------------------------------------
 * Recebimento dos cliques
 * ------------------------------------------------------------------ */

function dmads_host_allowed( $url, $site ) {
	$host = dmads_clean_domain( (string) wp_parse_url( (string) $url, PHP_URL_HOST ) );
	if ( '' === $host ) {
		return false;
	}
	foreach ( (array) $site['domains'] as $d ) {
		if ( $host === $d || substr( $host, -strlen( '.' . $d ) ) === '.' . $d ) {
			return true;
		}
	}
	return false;
}

function dmads_ip_hash() {
	$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? (string) $_SERVER['REMOTE_ADDR'] : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
	return '' === $ip ? '' : substr( hash_hmac( 'sha256', $ip, wp_salt( 'auth' ) ), 0, 16 );
}

function dmads_url_path( $u ) {
	$p = wp_parse_url( (string) $u );
	if ( ! $p ) {
		return '';
	}
	$path = isset( $p['path'] ) ? $p['path'] : '/';
	return substr( sanitize_text_field( $path ), 0, 250 );
}

function dmads_clicks_receive( WP_REST_Request $r ) {
	$raw = (string) $r->get_body();
	if ( strlen( $raw ) > 6000 ) {
		return new WP_REST_Response( null, 413 );
	}
	$p    = json_decode( $raw, true );
	$p    = is_array( $p ) ? $p : array();
	$slug = sanitize_key( isset( $p['site'] ) ? $p['site'] : '' );
	$site = dmads_tag_site( $slug );
	if ( ! $site || empty( $site['enabled'] ) ) {
		return new WP_REST_Response( null, 404 );
	}
	// O clique precisa vir de um domínio cadastrado (Origin; se não houver, o Referer).
	$origin = (string) $r->get_header( 'origin' );
	$from   = '' !== $origin && 'null' !== $origin ? $origin : (string) $r->get_header( 'referer' );
	if ( ! dmads_host_allowed( $from, $site ) ) {
		return new WP_REST_Response( null, 403 );
	}
	$type = isset( $p['type'] ) ? sanitize_key( $p['type'] ) : '';
	if ( ! in_array( $type, array( 'whatsapp', 'phone', 'email', 'form' ), true ) ) {
		return new WP_REST_Response( null, 400 );
	}
	$ip = dmads_ip_hash();
	// Limite: 40 cliques por IP a cada 10 minutos (o resto é descartado).
	$rk  = 'dmads_rl_' . $ip;
	$cnt = (int) get_transient( $rk );
	if ( $cnt >= 40 ) {
		return new WP_REST_Response( null, 429 );
	}
	set_transient( $rk, $cnt + 1, 10 * MINUTE_IN_SECONDS );

	$s   = function ( $k, $len = 150 ) use ( $p ) {
		return isset( $p[ $k ] ) && is_scalar( $p[ $k ] ) ? substr( sanitize_text_field( (string) $p[ $k ] ), 0, $len ) : '';
	};
	$src = isset( $p['src'] ) && is_array( $p['src'] ) ? $p['src'] : array();
	$g   = function ( $k, $len = 150 ) use ( $src ) {
		return isset( $src[ $k ] ) && is_scalar( $src[ $k ] ) ? substr( sanitize_text_field( (string) $src[ $k ] ), 0, $len ) : '';
	};

	$target = '';
	if ( 'whatsapp' === $type || 'phone' === $type ) {
		$target = dmads_norm_phone( $s( 'target', 40 ), $site['ddd'] );
	} elseif ( 'form' === $type ) {
		$target = substr( preg_replace( '/[^a-z0-9_-]+/i', '', $s( 'target', 40 ) ), 0, 40 );
	}
	$label = '';
	if ( $target && isset( $site['labels'][ $target ] ) ) {
		$label = $site['labels'][ $target ];
	}

	$gclid  = preg_replace( '/[^A-Za-z0-9_-]/', '', $g( 'gclid', 255 ) );
	$gbraid = preg_replace( '/[^A-Za-z0-9_-]/', '', $g( 'gbraid', 255 ) );
	$wbraid = preg_replace( '/[^A-Za-z0-9_-]/', '', $g( 'wbraid', 255 ) );
	$med    = strtolower( $g( 'utm_medium', 100 ) );
	$usrc   = strtolower( $g( 'utm_source', 100 ) );
	$ref    = strtolower( $g( 'ref', 100 ) );
	if ( $gclid || $gbraid || $wbraid || $g( 'gad_source', 10 ) || ( false !== strpos( $usrc, 'google' ) && in_array( $med, array( 'cpc', 'ppc', 'paid', 'ads' ), true ) ) ) {
		$origin_k = 'google_ads';
	} elseif ( $usrc || $med ) {
		$origin_k = 'utm';
	} elseif ( $ref && preg_match( '/google|bing|yahoo|duckduckgo/', $ref ) ) {
		$origin_k = 'busca_organica';
	} elseif ( $ref ) {
		$origin_k = 'outro_site';
	} else {
		$origin_k = 'direto';
	}
	$arrived = '';
	if ( ! empty( $src['at'] ) && is_numeric( $src['at'] ) ) {
		$ts = (int) ( $src['at'] / 1000 );
		if ( $ts > time() - 120 * DAY_IN_SECONDS && $ts <= time() + 300 ) {
			$arrived = wp_date( 'Y-m-d H:i:s', $ts );
		}
	}
	$dev   = $s( 'dev', 10 );
	$cname = $g( 'campaign_name' );
	$ucamp = $g( 'utm_campaign' );
	$cid   = preg_replace( '/\D/', '', $g( 'gad_campaignid', 24 ) );
	if ( '' === $cid && preg_match( '/^cid_(\d{5,20})$/', $ucamp, $mm ) ) {
		$cid = $mm[1];
	}
	$mts = array( 'b' => 'Ampla', 'p' => 'Frase', 'e' => 'Exata' );
	$nts = array( 'g' => 'Pesquisa', 's' => 'Parceiros', 'd' => 'Display', 'ytv' => 'YouTube', 'x' => 'Performance Max' );
	$mt  = $g( 'mt', 5 );
	$nt  = $g( 'net', 5 );
	$row = array(
		'at'           => wp_date( 'Y-m-d H:i:s' ),
		'site'         => $slug,
		'type'         => $type,
		'target'       => $target,
		'label'        => $label,
		'origin'       => $origin_k,
		'utm_campaign' => '' !== $cname ? $cname : $ucamp,
		'campaign_id'  => $cid,
		'utm_term'     => $g( 'utm_term' ),
		'utm_content'  => $g( 'utm_content' ),
		'utm_source'   => $g( 'utm_source', 100 ),
		'utm_medium'   => $g( 'utm_medium', 100 ),
		'gclid'        => $gclid,
		'gbraid'       => $gbraid,
		'wbraid'       => $wbraid,
		'page'         => dmads_url_path( $s( 'page', 300 ) ),
		'landing'      => substr( sanitize_text_field( $g( 'landing', 250 ) ), 0, 250 ),
		'arrived_at'   => $arrived ? $arrived : null,
		'visitor'      => preg_replace( '/[^a-z0-9]/', '', strtolower( $s( 'vid', 32 ) ) ),
		'ip_hash'      => $ip,
		'device'       => in_array( $dev, array( 'mobile', 'desktop', 'tablet' ), true ) ? $dev : '',
		'adgroup'      => $g( 'adgroup_name' ),
		'matchtype'    => isset( $mts[ $mt ] ) ? $mts[ $mt ] : $mt,
		'network'      => isset( $nts[ $nt ] ) ? $nts[ $nt ] : $nt,
		'synced'       => 0,
	);
	// Mesmo visitante, mesmo botão, em menos de 20 s: conta uma vez só.
	global $wpdb;
	$t   = dmads_clicks_table();
	$dup = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$t} WHERE site=%s AND type=%s AND target=%s AND ip_hash=%s AND at >= %s LIMIT 1", $slug, $type, $target, $ip, wp_date( 'Y-m-d H:i:s', time() - 20 ) ) ); // phpcs:ignore WordPress.DB
	if ( ! $dup ) {
		$wpdb->insert( $t, $row ); // phpcs:ignore WordPress.DB
	}
	$res = new WP_REST_Response( null, 204 );
	return $res;
}

/* ---------------------------------------------------------------------
 * A tag (JavaScript servido para os sites)
 * ------------------------------------------------------------------ */

function dmads_tag_js( $site ) {
	$cfg = array(
		'site'     => $site['slug'],
		'endpoint' => esc_url_raw( rest_url( 'dmarts-ads/v1/hit' ) ),
		'linkify'  => ! empty( $site['linkify'] ),
		'ddd'      => $site['ddd'],
		'wa'       => array_values( (array) ( isset( $site['wa_numbers'] ) ? $site['wa_numbers'] : array() ) ),
	);
	$code = (string) file_get_contents( __DIR__ . '/../assets/tag.js' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
	return str_replace( '__DMADS_CFG__', wp_json_encode( $cfg ), $code );
}

/* ---------------------------------------------------------------------
 * Resumo (painel e agente) — só contagens
 * ------------------------------------------------------------------ */

function dmads_clicks_summary( $slug, $days = 30 ) {
	global $wpdb;
	$t     = dmads_clicks_table();
	$days  = max( 1, min( 180, (int) $days ) );
	$since = wp_date( 'Y-m-d 00:00:00', time() - ( $days - 1 ) * DAY_IN_SECONDS );
	$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT at, type, target, label, origin, utm_campaign, campaign_id, utm_term, adgroup, page, ip_hash, visitor, device FROM {$t} WHERE site=%s AND at >= %s ORDER BY at ASC", $slug, $since ), ARRAY_A ); // phpcs:ignore WordPress.DB
	$site  = dmads_tag_site( $slug );
	$out   = array(
		'site'      => $slug,
		'client'    => $site ? $site['client'] : '',
		'days'      => $days,
		'total'     => 0,
		'from_ads'  => 0,
		'visitors'  => 0,
		'by_type'   => array(),
		'by_origin' => array(),
		'daily'     => array(),
		'by_number' => array(),
		'by_campaign' => array(),
		'by_term'   => array(),
		'by_adgroup' => array(),
		'by_page'   => array(),
		'by_device' => array(),
		'suspicious' => array(),
		'last_at'   => (string) $wpdb->get_var( $wpdb->prepare( "SELECT MAX(at) FROM {$t} WHERE site=%s", $slug ) ), // phpcs:ignore WordPress.DB
		'pending_sync' => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t} WHERE site=%s AND synced=0", $slug ) ), // phpcs:ignore WordPress.DB
	);
	for ( $i = $days - 1; $i >= 0; $i-- ) {
		$d                  = wp_date( 'Y-m-d', time() - $i * DAY_IN_SECONDS );
		$out['daily'][ $d ] = array( 'date' => $d, 'total' => 0, 'ads' => 0 );
	}
	$inc  = function ( &$arr, $k, $ads ) {
		if ( '' === $k ) {
			$k = '(não informado)';
		}
		if ( ! isset( $arr[ $k ] ) ) {
			$arr[ $k ] = array( 'name' => $k, 'total' => 0, 'ads' => 0 );
		}
		++$arr[ $k ]['total'];
		if ( $ads ) {
			++$arr[ $k ]['ads'];
		}
	};
	$vis  = array();
	$ipd  = array();
	foreach ( $rows as $r ) {
		$ads = 'google_ads' === $r['origin'];
		++$out['total'];
		if ( $ads ) {
			++$out['from_ads'];
		}
		$d = substr( $r['at'], 0, 10 );
		if ( isset( $out['daily'][ $d ] ) ) {
			++$out['daily'][ $d ]['total'];
			if ( $ads ) {
				++$out['daily'][ $d ]['ads'];
			}
		}
		$inc( $out['by_type'], $r['type'], $ads );
		$inc( $out['by_origin'], $r['origin'], $ads );
		if ( in_array( $r['type'], array( 'whatsapp', 'phone' ), true ) ) {
			$num = $r['label'] ? $r['label'] . ' (' . ( 'whatsapp' === $r['type'] ? 'WhatsApp' : 'telefone' ) . ' ' . substr( $r['target'], -4 ) . ')' : ( 'whatsapp' === $r['type'] ? 'WhatsApp' : 'Telefone' ) . ' final ' . substr( $r['target'], -4 );
			$inc( $out['by_number'], $num, $ads );
		}
		if ( $ads ) {
			$inc( $out['by_campaign'], $r['campaign_id'] ? $r['campaign_id'] . ( $r['utm_campaign'] ? ' · ' . $r['utm_campaign'] : '' ) : $r['utm_campaign'], true );
			$inc( $out['by_term'], strtolower( $r['utm_term'] ), true );
			$inc( $out['by_adgroup'], $r['adgroup'], true );
		}
		$inc( $out['by_page'], $r['page'], $ads );
		$inc( $out['by_device'], $r['device'], $ads );
		if ( $r['visitor'] ) {
			$vis[ $r['visitor'] ] = 1;
		}
		if ( $r['ip_hash'] ) {
			$k = $r['ip_hash'] . '|' . $d;
			if ( ! isset( $ipd[ $k ] ) ) {
				$ipd[ $k ] = array( 'ip' => substr( $r['ip_hash'], 0, 6 ), 'date' => $d, 'clicks' => 0, 'ads' => 0, 'first' => $r['at'], 'last' => $r['at'] );
			}
			++$ipd[ $k ]['clicks'];
			if ( $ads ) {
				++$ipd[ $k ]['ads'];
			}
			$ipd[ $k ]['last'] = $r['at'];
		}
	}
	$out['visitors'] = count( $vis );
	foreach ( $ipd as $x ) {
		if ( $x['clicks'] >= 5 ) {
			$out['suspicious'][] = $x;
		}
	}
	$sort = function ( $arr, $max = 15 ) {
		$arr = array_values( $arr );
		usort( $arr, function ( $a, $b ) {
			return $b['total'] - $a['total'];
		} );
		return array_slice( $arr, 0, $max );
	};
	foreach ( array( 'by_type', 'by_origin', 'by_number', 'by_campaign', 'by_term', 'by_adgroup', 'by_page', 'by_device' ) as $k ) {
		$out[ $k ] = $sort( $out[ $k ] );
	}
	$out['daily'] = array_values( $out['daily'] );
	return $out;
}

/* ---------------------------------------------------------------------
 * Ponte para as planilhas (Apps Script do César busca e grava)
 * ------------------------------------------------------------------ */

function dmads_tag_token_ok( WP_REST_Request $r ) {
	$s     = dmads_tag_settings();
	$given = (string) $r->get_header( 'x-dmads-token' );
	return '' !== $given && hash_equals( (string) $s['token'], $given );
}

function dmads_clicks_pending( $limit = 500 ) {
	global $wpdb;
	$t     = dmads_clicks_table();
	$sites = dmads_tag_sites();
	$with  = array();
	foreach ( $sites as $slug => $st ) {
		if ( ! empty( $st['sheet_id'] ) ) {
			$with[] = esc_sql( $slug );
		}
	}
	if ( ! $with ) {
		return array( 'columns' => dmads_clicks_sheet_columns(), 'clicks' => array() );
	}
	$in    = "'" . implode( "','", $with ) . "'";
	$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t} WHERE synced=0 AND site IN ({$in}) ORDER BY id ASC LIMIT %d", max( 1, min( 2000, (int) $limit ) ) ), ARRAY_A ); // phpcs:ignore WordPress.DB
	$out   = array();
	$names = array( 'google_ads' => 'Google Ads', 'utm' => 'Outra campanha (UTM)', 'busca_organica' => 'Busca orgânica', 'outro_site' => 'Outro site', 'direto' => 'Direto' );
	$types = array( 'whatsapp' => 'WhatsApp', 'phone' => 'Telefone', 'email' => 'E-mail', 'form' => 'Formulário' );
	foreach ( $rows as $r ) {
		$sheet = isset( $sites[ $r['site'] ]['sheet_id'] ) ? $sites[ $r['site'] ]['sheet_id'] : '';
		$out[] = array(
			'id'       => (int) $r['id'],
			'sheet_id' => $sheet,
			'row'      => array(
				(int) $r['id'], $r['at'], $r['site'], isset( $types[ $r['type'] ] ) ? $types[ $r['type'] ] : $r['type'], $r['target'], $r['label'],
				isset( $names[ $r['origin'] ] ) ? $names[ $r['origin'] ] : $r['origin'], $r['utm_campaign'], $r['campaign_id'], $r['utm_term'], $r['utm_content'],
				$r['utm_source'], $r['utm_medium'], $r['gclid'], $r['gbraid'], $r['wbraid'], $r['page'], $r['landing'], (string) $r['arrived_at'], $r['visitor'], $r['ip_hash'], $r['device'],
				$r['adgroup'], $r['matchtype'], $r['network'],
			),
		);
	}
	return array( 'columns' => dmads_clicks_sheet_columns(), 'clicks' => $out );
}

function dmads_clicks_mark_synced( $ids, $error = '' ) {
	global $wpdb;
	$t   = dmads_clicks_table();
	$ids = array_values( array_filter( array_map( 'intval', (array) $ids ) ) );
	if ( $ids ) {
		$in = implode( ',', $ids );
		$wpdb->query( "UPDATE {$t} SET synced=1 WHERE id IN ({$in})" ); // phpcs:ignore WordPress.DB -- inteiros já validados.
	}
	$s                 = dmads_tag_settings();
	$s['bridge_at']    = wp_date( 'Y-m-d H:i' );
	$s['bridge_error'] = substr( sanitize_text_field( (string) $error ), 0, 300 );
	update_option( 'dmads_tag_settings', $s, false );
	return array( 'marked' => count( $ids ) );
}

function dmads_clicks_bridge_code() {
	$s    = dmads_tag_settings();
	$code = (string) file_get_contents( __DIR__ . '/../assets/ponte-cliques.js' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
	return str_replace( array( '__DMADS_ENDPOINT__', '__DMADS_TOKEN__' ), array( esc_url_raw( rest_url( 'dmarts-ads/v1/clicks/' ) ), $s['token'] ), $code );
}

function dmads_tag_sites_view() {
	$out = array();
	foreach ( dmads_tag_sites() as $slug => $s ) {
		$s['snippet'] = dmads_tag_snippet( $slug );
		$s['summary'] = dmads_clicks_summary( $slug, 30 );
		$s['sheet_url'] = $s['sheet_id'] ? 'https://docs.google.com/spreadsheets/d/' . $s['sheet_id'] . '/edit' : '';
		$out[]        = $s;
	}
	return $out;
}

/* ---------------------------------------------------------------------
 * Rotas
 * ------------------------------------------------------------------ */

add_action( 'rest_api_init', function () {
	$admin = function () {
		return current_user_can( DMADS_CAP );
	};

	// Público: a tag e o recebimento dos cliques.
	register_rest_route( 'dmarts-ads/v1', '/tag', array(
		'methods'             => 'GET',
		'permission_callback' => '__return_true',
		'callback'            => function ( WP_REST_Request $r ) {
			$site = dmads_tag_site( sanitize_key( (string) $r->get_param( 'site' ) ) );
			header( 'Content-Type: application/javascript; charset=utf-8' );
			header( 'Cache-Control: public, max-age=600' );
			header( 'X-Content-Type-Options: nosniff' );
			echo ( $site && ! empty( $site['enabled'] ) ) ? dmads_tag_js( $site ) : '/* DM Arts: site não cadastrado */'; // phpcs:ignore WordPress.Security.EscapeOutput -- JavaScript gerado com JSON codificado.
			exit;
		},
	) );
	register_rest_route( 'dmarts-ads/v1', '/hit', array(
		'methods'             => array( 'POST', 'OPTIONS' ),
		'permission_callback' => '__return_true',
		'callback'            => 'dmads_clicks_receive',
	) );

	// Ponte das planilhas (token).
	register_rest_route( 'dmarts-ads/v1', '/clicks/pending', array(
		'methods'             => 'GET',
		'permission_callback' => 'dmads_tag_token_ok',
		'callback'            => function ( WP_REST_Request $r ) {
			$st              = dmads_tag_settings();
			$st['bridge_at'] = wp_date( 'Y-m-d H:i' ); // a ponte passou por aqui, mesmo sem cliques novos.
			update_option( 'dmads_tag_settings', $st, false );
			return dmads_clicks_pending( (int) $r->get_param( 'limit' ) ? (int) $r->get_param( 'limit' ) : 500 );
		},
	) );
	register_rest_route( 'dmarts-ads/v1', '/clicks/ack', array(
		'methods'             => 'POST',
		'permission_callback' => 'dmads_tag_token_ok',
		'callback'            => function ( WP_REST_Request $r ) {
			$p = (array) $r->get_json_params();
			return dmads_clicks_mark_synced( isset( $p['ids'] ) ? $p['ids'] : array(), isset( $p['error'] ) ? $p['error'] : '' );
		},
	) );

	// Painel (administrador).
	register_rest_route( 'dmarts-ads/v1', '/tag-sites', array(
		array(
			'methods'             => 'GET',
			'permission_callback' => $admin,
			'callback'            => function () {
				return dmads_tag_sites_view();
			},
		),
		array(
			'methods'             => 'POST',
			'permission_callback' => $admin,
			'callback'            => function ( WP_REST_Request $r ) {
				return dmads_tag_site_save( (array) $r->get_json_params() );
			},
		),
	) );
	register_rest_route( 'dmarts-ads/v1', '/tag-token', array(
		'methods'             => 'POST',
		'permission_callback' => $admin,
		'callback'            => function () {
			$s          = dmads_tag_settings();
			$s['token'] = wp_generate_password( 40, false, false );
			update_option( 'dmads_tag_settings', $s, false );
			return array( 'bridgeCode' => dmads_clicks_bridge_code() );
		},
	) );
} );

// CORS só para os domínios cadastrados, e só na rota /hit.
add_filter( 'rest_pre_serve_request', function ( $served, $result, $request ) {
	if ( '/dmarts-ads/v1/hit' !== $request->get_route() ) {
		return $served;
	}
	$origin = (string) $request->get_header( 'origin' );
	$site   = null;
	$body   = json_decode( (string) $request->get_body(), true );
	if ( is_array( $body ) && ! empty( $body['site'] ) ) {
		$site = dmads_tag_site( sanitize_key( $body['site'] ) );
	}
	if ( $origin && $site && dmads_host_allowed( $origin, $site ) ) {
		header( 'Access-Control-Allow-Origin: ' . esc_url_raw( $origin ) );
		header( 'Vary: Origin' );
	}
	return $served;
}, 10, 3 );

/* ---------------------------------------------------------------------
 * Ability para o agente diário
 * ------------------------------------------------------------------ */

/** Apaga do painel os cliques de teste do Claude (número falso 5511000000000). A planilha é limpa à parte. */
function dmads_clicks_delete_tests() {
	global $wpdb;
	$t = dmads_clicks_table();
	$n = $wpdb->query( $wpdb->prepare( "DELETE FROM {$t} WHERE target = %s", '5511000000000' ) ); // phpcs:ignore WordPress.DB
	return array( 'deleted' => (int) $n );
}

add_action( 'wp_abilities_api_init', function () {
	if ( ! function_exists( 'wp_register_ability' ) ) {
		return;
	}
	wp_register_ability( 'dmarts-ads/delete-test-clicks', array(
		'label'               => 'Apagar cliques de teste',
		'description'         => 'Apaga do painel os cliques de teste feitos pelo Claude com o número falso 5511000000000 (os testes de instalação da tag). Não apaga nenhum clique real. As linhas na planilha do cliente são apagadas à parte, pelo Google Sheets.',
		'category'            => 'dmarts-ads',
		'input_schema'        => array( 'type' => 'object', 'properties' => new stdClass(), 'additionalProperties' => false, 'default' => array() ),
		'execute_callback'    => function () {
			return dmads_clicks_delete_tests();
		},
		'permission_callback' => function () {
			return current_user_can( DMADS_CAP );
		},
		'meta'                => array(
			'show_in_rest' => true,
			'mcp'          => array( 'public' => true ),
			'annotations'  => array( 'readonly' => false, 'destructive' => true, 'idempotent' => true ),
		),
	) );

	wp_register_ability( 'dmarts-ads/get-site-clicks', array(
		'label'               => 'Cliques de contato nos sites',
		'description'         => 'Resumo dos cliques reais em WhatsApp, telefone, e-mail e formulário nos sites dos clientes que têm a tag DM Arts (só contagens; sem gclid nem IP): total, vindos do Google Ads, por dia, por número (rótulo), por campanha (ID · utm_campaign), por palavra (utm_term), por página, por dispositivo, IPs com muitos cliques no mesmo dia (possível clique inválido) e a última vez que a tag enviou algo. Compare "from_ads" com as conversões do Google Ads para medir quanto o rastreamento perde. Sem filtros devolve todos os sites. Os dados completos ficam na planilha de cada cliente (sheet_id).',
		'category'            => 'dmarts-ads',
		'input_schema'        => array(
			'type'                 => 'object',
			'properties'           => array( 'client' => array( 'type' => 'string' ), 'days' => array( 'type' => 'integer' ) ),
			'additionalProperties' => false,
			'default'              => array(),
		),
		'execute_callback'    => function ( $input ) {
			$input = (array) $input;
			$days  = ! empty( $input['days'] ) ? (int) $input['days'] : 30;
			$want  = '';
			if ( ! empty( $input['client'] ) ) {
				$c = dmads_resolve_client( $input['client'] );
				if ( is_wp_error( $c ) ) {
					return $c;
				}
				$want = $c;
			}
			$out = array();
			foreach ( dmads_tag_sites() as $slug => $s ) {
				if ( $want && $s['client'] !== $want ) {
					continue;
				}
				$sum             = dmads_clicks_summary( $slug, $days );
				$sum['domains']  = $s['domains'];
				$sum['sheet_id'] = $s['sheet_id'];
				$sum['installed'] = '' !== $sum['last_at'];
				$out[]           = $sum;
			}
			$st = dmads_tag_settings();
			return array( 'sites' => $out, 'bridge_last_run' => $st['bridge_at'], 'bridge_error' => $st['bridge_error'] );
		},
		'permission_callback' => function () {
			return current_user_can( DMADS_CAP );
		},
		'meta'                => array(
			'show_in_rest' => true,
			'mcp'          => array( 'public' => true ),
			'annotations'  => array( 'readonly' => true, 'destructive' => false, 'idempotent' => true ),
		),
	) );
} );
