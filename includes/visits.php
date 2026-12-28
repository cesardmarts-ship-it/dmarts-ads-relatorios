<?php
/**
 * Inteligência de Visitas: um registro por visita, do clique no anúncio ao pagamento,
 * com o histórico de cada etapa. Recebe as etapas do n8n (e, depois, do ULC) pela rota
 * POST /wp-json/dmarts-ads/v1/visitas/eventos, autenticada pela chave de cada conta.
 *
 * Horários gravados em UTC; a tela mostra em America/Sao_Paulo.
 *
 * @package DMArtsAds
 */

defined( 'ABSPATH' ) || exit;

define( 'DMADS_VISITS_DB', '1' );
define( 'DMADS_VISITS_MAX_BATCH', 1000 );

function dmads_visits_table() {
	global $wpdb;
	return $wpdb->prefix . 'dmads_visits';
}

function dmads_visit_steps_table() {
	global $wpdb;
	return $wpdb->prefix . 'dmads_visit_steps';
}

function dmads_visits_install() {
	global $wpdb;
	$c = $wpdb->get_charset_collate();
	$t = dmads_visits_table();
	$s = dmads_visit_steps_table();
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	dbDelta(
		"CREATE TABLE {$t} (
		id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
		vkey varchar(80) NOT NULL,
		cid varchar(10) NOT NULL DEFAULT '',
		ref varchar(64) NOT NULL DEFAULT '',
		stage varchar(16) NOT NULL DEFAULT 'clique',
		is_test tinyint(1) NOT NULL DEFAULT 0,
		channel varchar(16) NOT NULL DEFAULT '',
		gclid varchar(255) NOT NULL DEFAULT '',
		campaign varchar(191) NOT NULL DEFAULT '',
		adgroup varchar(191) NOT NULL DEFAULT '',
		keyword varchar(191) NOT NULL DEFAULT '',
		ad_id varchar(32) NOT NULL DEFAULT '',
		customer varchar(100) NOT NULL DEFAULT '',
		district varchar(100) NOT NULL DEFAULT '',
		attendant varchar(60) NOT NULL DEFAULT '',
		click_at datetime NULL,
		first_msg_at datetime NULL,
		first_reply_at datetime NULL,
		reply_count int unsigned NOT NULL DEFAULT 0,
		reply_wait_sum int unsigned NOT NULL DEFAULT 0,
		reply_wait_n int unsigned NOT NULL DEFAULT 0,
		scheduled_at datetime NULL,
		done_at datetime NULL,
		paid_at datetime NULL,
		value_total decimal(12,2) NULL,
		value_service decimal(12,2) NULL,
		budget varchar(12) NOT NULL DEFAULT '',
		gads_status varchar(12) NOT NULL DEFAULT '',
		gads_note varchar(191) NOT NULL DEFAULT '',
		note varchar(191) NOT NULL DEFAULT '',
		created_at datetime NOT NULL,
		updated_at datetime NOT NULL,
		PRIMARY KEY  (id),
		UNIQUE KEY vkey (vkey),
		KEY cid_click (cid,click_at),
		KEY scheduled_at (scheduled_at),
		KEY updated_at (updated_at)
		) {$c};"
	);
	dbDelta(
		"CREATE TABLE {$s} (
		id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
		vkey varchar(80) NOT NULL,
		kind varchar(16) NOT NULL,
		at datetime NOT NULL,
		source varchar(20) NOT NULL DEFAULT '',
		fp char(32) NOT NULL,
		data text NULL,
		received_at datetime NOT NULL,
		PRIMARY KEY  (id),
		UNIQUE KEY fp (fp),
		KEY vkey (vkey)
		) {$c};"
	);
	update_option( 'dmads_visits_db', DMADS_VISITS_DB, false );
}

add_action( 'init', function () {
	if ( get_option( 'dmads_visits_db' ) !== DMADS_VISITS_DB ) {
		dmads_visits_install();
	}
} );

/* ---------------------------------------------------------------------
 * Etapas
 * ------------------------------------------------------------------ */

/** Etapas da visita: chave => [rótulo, posição]. A etapa só avança (posição maior ou igual). */
function dmads_visit_stages() {
	return array(
		'clique'        => array( 'Clique registrado', 1 ),
		'conversa'      => array( 'Em conversa', 2 ),
		'agendada'      => array( 'Agendada', 3 ),
		'sem_clique'    => array( 'Sem clique rastreado', 3 ),
		'concluida'     => array( 'Concluída', 4 ),
		'nao_realizada' => array( 'Não realizada', 4 ),
		'atualizada'    => array( 'Atualizada', 5 ),
	);
}

/** Eventos que não mudam a etapa: mensagem do cliente, resposta do atendente, dados soltos e status no Google Ads. */
function dmads_visit_kinds() {
	return array_merge( array_keys( dmads_visit_stages() ), array( 'mensagem', 'resposta', 'dados', 'google' ) );
}

/* ---------------------------------------------------------------------
 * Contas conectadas (chave por conta + recursos liga/desliga)
 * ------------------------------------------------------------------ */

/** Recursos por conta: chave => [rótulo, padrão, fase em que começa a valer]. */
function dmads_visit_features() {
	return array(
		'receber'   => array( 'Receber visitas', true, 1 ),
		'teste'     => array( 'Modo teste (marca tudo como teste)', false, 1 ),
		'email'     => array( 'Aviso por e-mail', true, 2 ),
		'whatsapp'  => array( 'Aviso por WhatsApp', false, 3 ),
		'valor_ads' => array( 'Valor no Google Ads (Visita Concluída)', false, 4 ),
		'pendencia' => array( 'Alerta de pendência', true, 2 ),
	);
}

function dmads_visit_clients_raw() {
	$v = get_option( 'dmads_visit_clients', array() );
	return is_array( $v ) ? $v : array();
}

/** Lista para a tela: contas cadastradas + contas conhecidas dos relatórios ainda sem cadastro. Nunca devolve a chave. */
function dmads_visit_clients_view() {
	$raw   = dmads_visit_clients_raw();
	$known = array();
	$rep   = dmads_get_report( '' );
	if ( $rep && ! empty( $rep['clients'] ) ) {
		foreach ( $rep['clients'] as $c ) {
			$cid = dmads_cid( isset( $c['account'] ) ? $c['account'] : '' );
			if ( 10 === strlen( $cid ) ) {
				$known[ $cid ] = (string) $c['name'];
			}
		}
	}
	foreach ( dmads_balances_all() as $b ) {
		if ( ! empty( $b['cid'] ) && ! isset( $known[ $b['cid'] ] ) ) {
			$known[ $b['cid'] ] = (string) $b['name'];
		}
	}
	$feat = dmads_visit_features();
	$out  = array();
	foreach ( $raw as $cid => $r ) {
		$f = array();
		foreach ( $feat as $k => $d ) {
			$f[ $k ] = isset( $r['features'][ $k ] ) ? (bool) $r['features'][ $k ] : $d[1];
		}
		$out[] = array(
			'cid'        => (string) $cid,
			'account'    => dmads_cid_display( $cid ),
			'client'     => isset( $r['client'] ) ? $r['client'] : ( isset( $known[ $cid ] ) ? $known[ $cid ] : '' ),
			'registered' => true,
			'has_key'    => ! empty( $r['key_hash'] ),
			'key_hint'   => isset( $r['key_hint'] ) ? $r['key_hint'] : '',
			'key_at'     => isset( $r['key_at'] ) ? $r['key_at'] : '',
			'last_seen'  => isset( $r['last_seen'] ) ? $r['last_seen'] : '',
			'last_error' => isset( $r['last_error'] ) ? $r['last_error'] : '',
			'pend_hours' => isset( $r['pend_hours'] ) ? (int) $r['pend_hours'] : 48,
			// Visitas agendadas antes desta data não viram pendência (o Pós-Visita ainda não existia).
			'pend_desde' => ! empty( $r['pend_desde'] ) ? $r['pend_desde'] : ( ! empty( $r['created_at'] ) ? get_date_from_gmt( $r['created_at'], 'Y-m-d' ) : '' ),
			'features'   => $f,
		);
	}
	foreach ( $known as $cid => $name ) {
		if ( ! isset( $raw[ $cid ] ) ) {
			$out[] = array(
				'cid'        => (string) $cid,
				'account'    => dmads_cid_display( $cid ),
				'client'     => $name,
				'registered' => false,
				'has_key'    => false,
				'key_hint'   => '',
				'key_at'     => '',
				'last_seen'  => '',
				'last_error' => '',
				'pend_hours' => 48,
				'pend_desde' => '',
				'features'   => array_map( function ( $d ) {
					return $d[1];
				}, $feat ),
			);
		}
	}
	usort( $out, function ( $a, $b ) {
		if ( $a['registered'] !== $b['registered'] ) {
			return $a['registered'] ? -1 : 1;
		}
		return strcasecmp( $a['client'], $b['client'] );
	} );
	return $out;
}

/** Salva nome, recursos e prazo de pendência de uma conta (cria o cadastro se não existir). */
function dmads_visit_client_save( $p ) {
	$cid = dmads_cid( isset( $p['account'] ) ? $p['account'] : ( isset( $p['cid'] ) ? $p['cid'] : '' ) );
	if ( 10 !== strlen( $cid ) ) {
		return new WP_Error( 'dmads_vc_cid', 'Informe o número da conta Google Ads (000-000-0000).', array( 'status' => 400 ) );
	}
	$all = dmads_visit_clients_raw();
	$r   = isset( $all[ $cid ] ) ? $all[ $cid ] : array( 'created_at' => gmdate( 'Y-m-d H:i:s' ) );
	if ( isset( $p['client'] ) ) {
		$name = sanitize_text_field( $p['client'] );
		if ( '' === $name ) {
			return new WP_Error( 'dmads_vc_name', 'Informe o nome do cliente.', array( 'status' => 400 ) );
		}
		$r['client'] = $name;
	}
	if ( empty( $r['client'] ) ) {
		return new WP_Error( 'dmads_vc_name', 'Informe o nome do cliente.', array( 'status' => 400 ) );
	}
	if ( isset( $p['features'] ) && is_array( $p['features'] ) ) {
		foreach ( dmads_visit_features() as $k => $d ) {
			if ( array_key_exists( $k, $p['features'] ) ) {
				$r['features'][ $k ] = (bool) $p['features'][ $k ];
			}
		}
	}
	if ( isset( $p['pend_hours'] ) ) {
		$r['pend_hours'] = max( 1, min( 720, (int) $p['pend_hours'] ) );
	}
	if ( isset( $p['pend_desde'] ) ) {
		$d = (string) $p['pend_desde'];
		if ( '' !== $d && ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $d ) ) {
			return new WP_Error( 'dmads_vc_data', 'Data inválida em "Cobrar Pós-Visita a partir de".', array( 'status' => 400 ) );
		}
		$r['pend_desde'] = $d;
	}
	$r['updated_at'] = gmdate( 'Y-m-d H:i:s' );
	$r['log'][]      = array(
		'at'   => gmdate( 'Y-m-d H:i:s' ),
		'user' => wp_get_current_user()->user_login,
		'what' => 'cadastro salvo',
	);
	$r['log']        = array_slice( $r['log'], -50 );
	$all[ $cid ]     = $r;
	update_option( 'dmads_visit_clients', $all, false );
	return dmads_visit_client_view( $cid );
}

function dmads_visit_client_view( $cid ) {
	foreach ( dmads_visit_clients_view() as $c ) {
		if ( $c['cid'] === $cid ) {
			return $c;
		}
	}
	return null;
}

/** Gera uma chave nova para a conta. A chave aparece só nesta resposta; o painel guarda só o hash. */
function dmads_visit_client_new_key( $account ) {
	$cid = dmads_cid( $account );
	$all = dmads_visit_clients_raw();
	if ( ! $cid || ! isset( $all[ $cid ] ) ) {
		return new WP_Error( 'dmads_vc_cid', 'Salve a conta antes de gerar a chave.', array( 'status' => 400 ) );
	}
	$key                     = 'dmv_' . wp_generate_password( 40, false, false );
	$all[ $cid ]['key_hash'] = hash( 'sha256', $key );
	$all[ $cid ]['key_hint'] = substr( $key, -4 );
	$all[ $cid ]['key_at']   = gmdate( 'Y-m-d H:i:s' );
	$all[ $cid ]['log'][]    = array(
		'at'   => gmdate( 'Y-m-d H:i:s' ),
		'user' => wp_get_current_user()->user_login,
		'what' => 'chave nova gerada',
	);
	update_option( 'dmads_visit_clients', $all, false );
	return array(
		'key'    => $key,
		'client' => dmads_visit_client_view( $cid ),
	);
}

/** Acha a conta pela chave enviada no cabeçalho. @return string cid ou '' */
function dmads_visit_cid_by_key( $key ) {
	$key = trim( (string) $key );
	if ( strlen( $key ) < 20 ) {
		return '';
	}
	$h = hash( 'sha256', $key );
	foreach ( dmads_visit_clients_raw() as $cid => $r ) {
		if ( ! empty( $r['key_hash'] ) && hash_equals( (string) $r['key_hash'], $h ) ) {
			return (string) $cid;
		}
	}
	return '';
}

function dmads_visit_client_touch( $cid, $error = '' ) {
	$all = dmads_visit_clients_raw();
	if ( ! isset( $all[ $cid ] ) ) {
		return;
	}
	$now = gmdate( 'Y-m-d H:i:s' );
	// Grava no máximo uma vez por minuto, para não reescrever a opção a cada evento de um lote.
	if ( '' === $error && empty( $all[ $cid ]['last_error'] ) && ! empty( $all[ $cid ]['last_seen'] ) && strtotime( $now ) - strtotime( $all[ $cid ]['last_seen'] ) < 60 ) {
		return;
	}
	$all[ $cid ]['last_seen']  = $now;
	$all[ $cid ]['last_error'] = $error;
	update_option( 'dmads_visit_clients', $all, false );
}

function dmads_visit_feature_on( $cid, $feature ) {
	$all = dmads_visit_clients_raw();
	$def = dmads_visit_features();
	if ( isset( $all[ $cid ]['features'][ $feature ] ) ) {
		return (bool) $all[ $cid ]['features'][ $feature ];
	}
	return isset( $def[ $feature ] ) ? $def[ $feature ][1] : false;
}

/* ---------------------------------------------------------------------
 * Gravação de eventos
 * ------------------------------------------------------------------ */

/** Converte "2026-12-18T14:32:00-03:00", "2026-12-18 14:32:00-0300" ou "2026-12-18 14:32" (horário de Brasília) para UTC. */
function dmads_visit_utc( $v ) {
	$v = trim( (string) $v );
	if ( '' === $v ) {
		return gmdate( 'Y-m-d H:i:s' );
	}
	if ( is_numeric( $v ) ) {
		$n = (float) $v;
		return gmdate( 'Y-m-d H:i:s', (int) ( $n > 1e11 ? $n / 1000 : $n ) );
	}
	try {
		$has_tz = (bool) preg_match( '/(Z|[+-]\d{2}:?\d{2})$/i', $v );
		$dt     = $has_tz ? new DateTime( $v ) : new DateTime( $v, wp_timezone() );
	} catch ( Exception $e ) {
		return null;
	}
	$dt->setTimezone( new DateTimeZone( 'UTC' ) );
	$y = (int) $dt->format( 'Y' );
	if ( $y < 2020 || $y > 2100 ) {
		return null;
	}
	return $dt->format( 'Y-m-d H:i:s' );
}

/** Campos aceitos em "dados": chave do evento => [coluna, tamanho máximo]. */
function dmads_visit_text_fields() {
	return array(
		'canal'     => array( 'channel', 16 ),
		'gclid'     => array( 'gclid', 255 ),
		'campanha'  => array( 'campaign', 191 ),
		'grupo'     => array( 'adgroup', 191 ),
		'termo'     => array( 'keyword', 191 ),
		'anuncio'   => array( 'ad_id', 32 ),
		'cliente'   => array( 'customer', 100 ),
		'bairro'    => array( 'district', 100 ),
		'atendente' => array( 'attendant', 60 ),
		'obs'       => array( 'note', 191 ),
	);
}

/**
 * Grava um evento. Reenvios iguais (mesmo id, tipo, horário e dados) são ignorados.
 *
 * @param string $cid    Conta (10 dígitos).
 * @param array  $ev     {id, tipo, em, dados{...}}
 * @param string $source Origem (n8n, ulc, importacao, painel).
 * @return array|WP_Error
 */
function dmads_visit_apply( $cid, $ev, $source = 'n8n' ) {
	global $wpdb;
	$ev   = is_array( $ev ) ? $ev : array();
	$id   = isset( $ev['id'] ) ? trim( (string) $ev['id'] ) : '';
	$kind = isset( $ev['tipo'] ) ? sanitize_key( $ev['tipo'] ) : '';
	$data = isset( $ev['dados'] ) && is_array( $ev['dados'] ) ? $ev['dados'] : array();

	if ( ! preg_match( '/^[A-Za-z0-9_.:@+\-]{1,64}$/', $id ) ) {
		return new WP_Error( 'dmads_v_id', 'Campo "id" ausente ou inválido (use o event_id do clique; até 64 letras, números, - _ . : @ +).', array( 'status' => 400 ) );
	}
	if ( ! in_array( $kind, dmads_visit_kinds(), true ) ) {
		return new WP_Error( 'dmads_v_tipo', 'Campo "tipo" inválido. Use: ' . implode( ', ', dmads_visit_kinds() ) . '.', array( 'status' => 400 ) );
	}
	$at = dmads_visit_utc( isset( $ev['em'] ) ? $ev['em'] : '' );
	if ( null === $at ) {
		return new WP_Error( 'dmads_v_em', 'Campo "em" com data inválida. Use 2026-12-18T14:32:00-03:00.', array( 'status' => 400 ) );
	}

	$vkey = $cid . '-' . strtolower( $id );
	$st   = dmads_visit_steps_table();
	$vt   = dmads_visits_table();
	$now  = gmdate( 'Y-m-d H:i:s' );
	$json = wp_json_encode( $data, JSON_UNESCAPED_UNICODE );
	$fp   = md5( $vkey . '|' . $kind . '|' . $at . '|' . $json );

	$ins = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$st} (vkey, kind, at, source, fp, data, received_at) VALUES (%s, %s, %s, %s, %s, %s, %s)", $vkey, $kind, $at, substr( sanitize_key( $source ), 0, 20 ), $fp, substr( (string) $json, 0, 4000 ), $now ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	if ( false === $ins ) {
		return new WP_Error( 'dmads_v_db', 'Erro ao gravar: ' . $wpdb->last_error, array( 'status' => 500 ) );
	}
	if ( 0 === (int) $ins ) {
		return array( 'id' => $id, 'ok' => true, 'repetido' => true );
	}

	$row     = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$vt} WHERE vkey = %s", $vkey ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$created = ! $row;
	$set     = array();
	if ( $created ) {
		$row = array(
			'stage'          => '',
			'click_at'       => null,
			'first_msg_at'   => null,
			'first_reply_at' => null,
			'scheduled_at'   => null,
			'done_at'        => null,
			'reply_count'    => 0,
			'reply_wait_sum' => 0,
			'reply_wait_n'   => 0,
		);
		$set = array(
			'vkey'       => $vkey,
			'cid'        => $cid,
			'ref'        => $id,
			'stage'      => 'clique',
			'created_at' => $now,
		);
	}

	foreach ( dmads_visit_text_fields() as $k => $d ) {
		if ( isset( $data[ $k ] ) && '' !== trim( (string) $data[ $k ] ) && 'Não informado' !== trim( (string) $data[ $k ] ) ) {
			$set[ $d[0] ] = mb_substr( sanitize_text_field( (string) $data[ $k ] ), 0, $d[1] );
		}
	}
	foreach ( array( 'valor_total' => 'value_total', 'valor_servico' => 'value_service' ) as $k => $col ) {
		if ( isset( $data[ $k ] ) && '' !== (string) $data[ $k ] ) {
			$n = dmads_parse_number( $data[ $k ] );
			if ( '' !== $n && $n >= 0 && $n < 10000000 ) {
				$set[ $col ] = round( (float) $n, 2 );
			}
		}
	}
	if ( isset( $data['orcamento'] ) ) {
		$b = sanitize_key( $data['orcamento'] );
		if ( in_array( $b, array( 'aprovado', 'recusado', 'pendente' ), true ) ) {
			$set['budget'] = $b;
		}
	}
	if ( isset( $data['google'] ) ) {
		$g = sanitize_key( $data['google'] );
		if ( in_array( $g, array( 'pendente', 'enviada', 'erro', 'ignorada' ), true ) ) {
			$set['gads_status'] = $g;
		}
		if ( isset( $data['google_obs'] ) ) {
			$set['gads_note'] = mb_substr( sanitize_text_field( (string) $data['google_obs'] ), 0, 191 );
		}
	}
	if ( ! empty( $data['teste'] ) && 'false' !== (string) $data['teste'] && '0' !== (string) $data['teste'] ) {
		$set['is_test'] = 1;
	}
	if ( dmads_visit_feature_on( $cid, 'teste' ) ) {
		$set['is_test'] = 1;
	}

	// Horários de cada marco: o primeiro vale (o pagamento, o último).
	$first = function ( $col ) use ( &$set, $row, $at ) {
		if ( empty( $row[ $col ] ) || $at < $row[ $col ] ) {
			$set[ $col ] = $at;
		}
	};
	switch ( $kind ) {
		case 'clique':
			$first( 'click_at' );
			break;
		case 'mensagem':
			$first( 'first_msg_at' );
			break;
		case 'resposta':
			$first( 'first_reply_at' );
			$set['reply_count'] = (int) $row['reply_count'] + 1;
			if ( isset( $data['espera_seg'] ) && is_numeric( $data['espera_seg'] ) && $data['espera_seg'] >= 0 && $data['espera_seg'] < 30 * DAY_IN_SECONDS ) {
				$set['reply_wait_sum'] = (int) $row['reply_wait_sum'] + (int) $data['espera_seg'];
				$set['reply_wait_n']   = (int) $row['reply_wait_n'] + 1;
			}
			break;
		case 'conversa':
			$first( 'first_msg_at' );
			break;
		case 'agendada':
		case 'sem_clique':
			$first( 'scheduled_at' );
			break;
		case 'concluida':
		case 'nao_realizada':
			$first( 'done_at' );
			break;
		case 'atualizada':
			$set['paid_at'] = $at;
			if ( empty( $row['done_at'] ) ) {
				$set['done_at'] = $at;
			}
			break;
	}

	$stages = dmads_visit_stages();
	if ( isset( $stages[ $kind ] ) ) {
		$cur = isset( $stages[ $row['stage'] ] ) ? $stages[ $row['stage'] ][1] : 0;
		if ( $stages[ $kind ][1] >= $cur ) {
			$set['stage'] = $kind;
		}
	}
	$set['updated_at'] = $now;

	if ( $created ) {
		$ok = $wpdb->insert( $vt, $set );
	} else {
		$ok = $wpdb->update( $vt, $set, array( 'vkey' => $vkey ) );
	}
	if ( false === $ok ) {
		return new WP_Error( 'dmads_v_db', 'Erro ao gravar a visita: ' . $wpdb->last_error, array( 'status' => 500 ) );
	}

	/**
	 * A visita mudou. Os avisos por e-mail e WhatsApp (fases 2 e 3) se ligam aqui.
	 *
	 * @param string $vkey    Chave da visita.
	 * @param string $kind    Tipo do evento.
	 * @param bool   $created Visita nova.
	 */
	do_action( 'dmads_visit_changed', $vkey, $kind, $created );

	return array(
		'id'    => $id,
		'ok'    => true,
		'novo'  => $created,
		'etapa' => isset( $set['stage'] ) ? $set['stage'] : $row['stage'],
	);
}

/**
 * Recebe um evento ou um lote ({"eventos": [...]}).
 *
 * @return array|WP_Error
 */
function dmads_visit_ingest( $cid, $body, $source ) {
	$list = isset( $body['eventos'] ) && is_array( $body['eventos'] ) ? $body['eventos'] : array( $body );
	if ( count( $list ) > DMADS_VISITS_MAX_BATCH ) {
		return new WP_Error( 'dmads_v_batch', 'Envie no máximo ' . DMADS_VISITS_MAX_BATCH . ' eventos por vez.', array( 'status' => 413 ) );
	}
	if ( ! dmads_visit_feature_on( $cid, 'receber' ) ) {
		dmads_visit_client_touch( $cid, 'Recebimento desligado no painel.' );
		return new WP_Error( 'dmads_v_off', 'O recebimento de visitas está desligado para esta conta no painel.', array( 'status' => 409 ) );
	}
	$res = array(
		'ok'        => 0,
		'repetidos' => 0,
		'erros'     => array(),
	);
	foreach ( array_values( $list ) as $i => $ev ) {
		$r = dmads_visit_apply( $cid, $ev, $source );
		if ( is_wp_error( $r ) ) {
			$res['erros'][] = array(
				'posicao' => $i,
				'id'      => is_array( $ev ) && isset( $ev['id'] ) ? (string) $ev['id'] : '',
				'erro'    => $r->get_error_message(),
			);
		} elseif ( ! empty( $r['repetido'] ) ) {
			++$res['repetidos'];
		} else {
			++$res['ok'];
		}
	}
	dmads_visit_client_touch( $cid, $res['erros'] ? $res['erros'][0]['erro'] : '' );
	return $res;
}

/* ---------------------------------------------------------------------
 * Leitura para a tela
 * ------------------------------------------------------------------ */

/** Início do dia local (AAAA-MM-DD) em UTC. */
function dmads_visit_local_day_utc( $day ) {
	$d = DateTime::createFromFormat( '!Y-m-d', $day, wp_timezone() );
	if ( ! $d ) {
		return null;
	}
	$d->setTimezone( new DateTimeZone( 'UTC' ) );
	return $d->format( 'Y-m-d H:i:s' );
}

/**
 * Visitas com algum marco (clique, mensagem, agendamento, conclusão ou pagamento) entre $from e $to (datas locais, inclusive).
 */
function dmads_visits_query( $from, $to, $cid = '', $with_test = false ) {
	global $wpdb;
	$a = dmads_visit_local_day_utc( $from );
	$b = dmads_visit_local_day_utc( $to );
	if ( ! $a || ! $b ) {
		return new WP_Error( 'dmads_v_period', 'Período inválido.', array( 'status' => 400 ) );
	}
	$b    = gmdate( 'Y-m-d H:i:s', strtotime( $b . ' UTC' ) + DAY_IN_SECONDS );
	$vt   = dmads_visits_table();
	$cols = 'vkey, cid, ref, stage, is_test, channel, gclid, campaign, adgroup, keyword, ad_id, customer, district, attendant, click_at, first_msg_at, first_reply_at, reply_count, reply_wait_sum, reply_wait_n, scheduled_at, done_at, paid_at, value_total, value_service, budget, gads_status, gads_note, note, updated_at';
	$w    = array();
	$p    = array();
	foreach ( array( 'click_at', 'first_msg_at', 'scheduled_at', 'done_at', 'paid_at' ) as $c ) {
		$w[] = "({$c} >= %s AND {$c} < %s)";
		$p[] = $a;
		$p[] = $b;
	}
	$sql = "SELECT {$cols} FROM {$vt} WHERE (" . implode( ' OR ', $w ) . ')';
	if ( $cid ) {
		$sql .= ' AND cid = %s';
		$p[]  = $cid;
	}
	if ( ! $with_test ) {
		$sql .= ' AND is_test = 0';
	}
	$sql .= ' ORDER BY COALESCE(scheduled_at, first_msg_at, click_at, updated_at) DESC LIMIT 20000';
	$rows = $wpdb->get_results( $wpdb->prepare( $sql, $p ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	if ( $wpdb->last_error ) {
		return new WP_Error( 'dmads_v_db', $wpdb->last_error, array( 'status' => 500 ) );
	}
	foreach ( $rows as &$r ) {
		foreach ( array( 'reply_count', 'reply_wait_sum', 'reply_wait_n', 'is_test' ) as $k ) {
			$r[ $k ] = (int) $r[ $k ];
		}
		foreach ( array( 'value_total', 'value_service' ) as $k ) {
			$r[ $k ] = null === $r[ $k ] ? null : (float) $r[ $k ];
		}
	}
	return $rows;
}

/** Histórico de etapas de uma visita. */
function dmads_visit_steps( $vkey ) {
	global $wpdb;
	$st = dmads_visit_steps_table();
	return $wpdb->get_results( $wpdb->prepare( "SELECT kind, at, source, data FROM {$st} WHERE vkey = %s ORDER BY at ASC, id ASC LIMIT 300", $vkey ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
}

/**
 * Custo diário por conta, juntando todos os relatórios salvos (o mais recente vale para cada dia).
 *
 * @return array [cid => [AAAA-MM-DD => custo]]
 */
function dmads_visit_daily_costs() {
	$list  = dmads_list_reports( 365 );
	$stamp = $list ? $list[0]['date'] . '|' . count( $list ) : 'none';
	$cache = get_transient( 'dmads_visit_costs' );
	if ( is_array( $cache ) && isset( $cache['stamp'] ) && $cache['stamp'] === $stamp ) {
		return $cache['costs'];
	}
	$costs = array();
	foreach ( array_reverse( $list ) as $item ) { // Do mais antigo para o mais novo: o mais novo sobrescreve.
		$r = dmads_get_report( $item['date'] );
		if ( ! $r || empty( $r['clients'] ) ) {
			continue;
		}
		foreach ( $r['clients'] as $c ) {
			$cid = dmads_cid( isset( $c['account'] ) ? $c['account'] : '' );
			if ( ! $cid || empty( $c['daily'] ) ) {
				continue;
			}
			foreach ( (array) $c['daily'] as $d ) {
				if ( ! empty( $d['date'] ) && isset( $d['cost'] ) ) {
					$costs[ $cid ][ (string) $d['date'] ] = (float) $d['cost'];
				}
			}
		}
	}
	set_transient( 'dmads_visit_costs', array( 'stamp' => $stamp, 'costs' => $costs ), DAY_IN_SECONDS );
	return $costs;
}

/* ---------------------------------------------------------------------
 * REST
 * ------------------------------------------------------------------ */

add_action( 'rest_api_init', function () {
	$admin = function () {
		return current_user_can( DMADS_CAP );
	};

	// Recebe etapas: chave da conta no cabeçalho X-DMADS-Chave, ou administrador com "conta" no corpo (importação).
	register_rest_route( 'dmarts-ads/v1', '/visitas/eventos', array(
		'methods'             => WP_REST_Server::CREATABLE,
		'permission_callback' => '__return_true',
		'callback'            => function ( WP_REST_Request $req ) {
			nocache_headers();
			$body = $req->get_json_params();
			if ( ! is_array( $body ) ) {
				return new WP_Error( 'dmads_v_json', 'Envie JSON.', array( 'status' => 400 ) );
			}
			$key = (string) $req->get_header( 'x_dmads_chave' );
			if ( '' !== $key ) {
				$cid = dmads_visit_cid_by_key( $key );
				if ( ! $cid ) {
					return new WP_Error( 'dmads_v_key', 'Chave inválida.', array( 'status' => 401 ) );
				}
				$source = isset( $body['origem'] ) ? sanitize_key( $body['origem'] ) : 'n8n';
			} elseif ( current_user_can( DMADS_CAP ) ) {
				$cid = dmads_cid( isset( $body['conta'] ) ? $body['conta'] : '' );
				if ( ! $cid || ! array_key_exists( $cid, dmads_visit_clients_raw() ) ) {
					return new WP_Error( 'dmads_v_conta', 'Informe "conta" de uma conta cadastrada em Visitas > Conexões.', array( 'status' => 400 ) );
				}
				$source = isset( $body['origem'] ) ? sanitize_key( $body['origem'] ) : 'importacao';
			} else {
				return new WP_Error( 'dmads_v_key', 'Envie a chave da conta no cabeçalho X-DMADS-Chave.', array( 'status' => 401 ) );
			}
			return rest_ensure_response( dmads_visit_ingest( $cid, $body, $source ) );
		},
	) );

	register_rest_route( 'dmarts-ads/v1', '/visitas', array(
		'methods'             => WP_REST_Server::READABLE,
		'permission_callback' => $admin,
		'callback'            => function ( WP_REST_Request $req ) {
			$from = (string) $req->get_param( 'de' );
			$to   = (string) $req->get_param( 'ate' );
			$cid  = dmads_cid( (string) $req->get_param( 'conta' ) );
			$rows = dmads_visits_query( $from, $to, $cid, (bool) $req->get_param( 'teste' ) );
			if ( is_wp_error( $rows ) ) {
				return $rows;
			}
			$costs = array();
			foreach ( dmads_visit_daily_costs() as $c => $days ) {
				foreach ( $days as $d => $v ) {
					if ( $d >= $from && $d <= $to ) {
						$costs[ $c ][ $d ] = $v;
					}
				}
			}
			return rest_ensure_response( array(
				'rows'  => $rows,
				'costs' => (object) $costs,
			) );
		},
	) );

	register_rest_route( 'dmarts-ads/v1', '/visitas/etapas', array(
		'methods'             => WP_REST_Server::READABLE,
		'permission_callback' => $admin,
		'callback'            => function ( WP_REST_Request $req ) {
			return rest_ensure_response( dmads_visit_steps( substr( sanitize_text_field( (string) $req->get_param( 'v' ) ), 0, 80 ) ) );
		},
	) );

	register_rest_route( 'dmarts-ads/v1', '/visitas/contas', array(
		array(
			'methods'             => WP_REST_Server::READABLE,
			'permission_callback' => $admin,
			'callback'            => function () {
				return rest_ensure_response( dmads_visit_clients_view() );
			},
		),
		array(
			'methods'             => WP_REST_Server::CREATABLE,
			'permission_callback' => $admin,
			'callback'            => function ( WP_REST_Request $req ) {
				return dmads_visit_client_save( (array) $req->get_json_params() );
			},
		),
	) );

	register_rest_route( 'dmarts-ads/v1', '/visitas/contas/chave', array(
		'methods'             => WP_REST_Server::CREATABLE,
		'permission_callback' => $admin,
		'callback'            => function ( WP_REST_Request $req ) {
			$p = (array) $req->get_json_params();
			return dmads_visit_client_new_key( isset( $p['account'] ) ? $p['account'] : '' );
		},
	) );
} );

/** Dados que a tela Visitas recebe ao abrir. */
function dmads_visit_screen_config() {
	$tz = wp_timezone_string();
	if ( false === strpos( $tz, '/' ) && 'UTC' !== $tz ) {
		$tz = 'America/Sao_Paulo'; // Fuso salvo como "-03:00": o navegador precisa do nome.
	}
	return array(
		'tz'            => $tz,
		'visitStages'   => dmads_visit_stages(),
		'visitClients'  => dmads_visit_clients_view(),
		'visitFeatures' => dmads_visit_features(),
		'visitEndpoint' => esc_url_raw( rest_url( 'dmarts-ads/v1/visitas/eventos' ) ),
		'today'         => wp_date( 'Y-m-d' ),
	);
}
