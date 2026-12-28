<?php
/**
 * Pausa por conta: pausar e reativar na hora, ou agendar pausa e retorno (data e hora).
 *
 * Enquanto a conta está pausada o painel não alerta (saldo, relatório, conexões) e mostra "Pausada até …".
 * Opcional por conta: "Pausar e reativar também no Google Ads". Ligado, o script de hora em hora
 * (o mesmo do alerta de saldo) pausa as campanhas ativas e põe nelas o rótulo "DMADS pausa"; no retorno,
 * reativa só as campanhas com esse rótulo e tira o rótulo.
 *
 * @package DMArtsAds
 */

defined( 'ABSPATH' ) || exit;

const DMADS_PAUSE_LABEL  = 'DMADS pausa';
const DMADS_PAUSE_SCRIPT = 2; // versão do script que já sabe pausar

function dmads_pauses_raw() {
	$v = get_option( 'dmads_pauses', array() );
	return is_array( $v ) ? $v : array();
}

function dmads_pause_now() {
	return wp_date( 'Y-m-d H:i' );
}

/** "2026-12-24 18:00" → "24/12 18:00" */
function dmads_pause_fmt( $dt ) {
	return $dt ? substr( $dt, 8, 2 ) . '/' . substr( $dt, 5, 2 ) . ' ' . substr( $dt, 11, 5 ) : '';
}

/** Aceita "2026-12-24T18:00", "2026-12-24 18:00" ou vazio. @return string|null null = inválido */
function dmads_pause_parse( $v ) {
	$v = trim( str_replace( 'T', ' ', (string) $v ) );
	if ( '' === $v ) {
		return '';
	}
	return preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', substr( $v, 0, 16 ) ) ? substr( $v, 0, 16 ) : null;
}

/**
 * Lista de pausas da conta (cada uma: id, inicio, fim, motivo), em ordem de início, sem as que já terminaram.
 * Converte o formato antigo (1.11.0/1.11.1: uma pausa só, em inicio/fim/motivo).
 */
function dmads_pause_list( $r ) {
	$list = isset( $r['pausas'] ) && is_array( $r['pausas'] ) ? $r['pausas'] : array();
	if ( ! isset( $r['pausas'] ) && ! empty( $r['inicio'] ) ) {
		$list[] = array(
			'id'     => 'p' . substr( md5( $r['inicio'] ), 0, 8 ),
			'inicio' => (string) $r['inicio'],
			'fim'    => isset( $r['fim'] ) ? (string) $r['fim'] : '',
			'motivo' => isset( $r['motivo'] ) ? (string) $r['motivo'] : '',
		);
	}
	$now = dmads_pause_now();
	$out = array();
	foreach ( $list as $p ) {
		if ( empty( $p['inicio'] ) || ( ! empty( $p['fim'] ) && $p['fim'] <= $now ) ) {
			continue; // já terminou
		}
		$out[] = array(
			'id'     => (string) $p['id'],
			'inicio' => (string) $p['inicio'],
			'fim'    => isset( $p['fim'] ) ? (string) $p['fim'] : '',
			'motivo' => isset( $p['motivo'] ) ? (string) $p['motivo'] : '',
		);
	}
	usort( $out, function ( $a, $b ) {
		return strcmp( $a['inicio'], $b['inicio'] );
	} );
	return $out;
}

/** Situação de uma conta agora. */
function dmads_pause_state( $cid ) {
	$cid   = dmads_cid( $cid );
	$all   = dmads_pauses_raw();
	$r     = isset( $all[ $cid ] ) ? $all[ $cid ] : array();
	$list  = dmads_pause_list( $r );
	$now   = dmads_pause_now();
	$seen  = get_option( 'dmads_pause_seen', array() );
	$seen  = is_array( $seen ) && isset( $seen[ $cid ] ) ? $seen[ $cid ] : array();
	$cur   = null;
	$next  = null;
	foreach ( $list as $p ) {
		if ( $p['inicio'] <= $now ) {
			$cur = $cur ? $cur : $p;
		} elseif ( ! $next ) {
			$next = $p;
		}
	}
	$later = max( 0, count( $list ) - ( $cur ? 1 : 0 ) - ( $next ? 1 : 0 ) );
	$more  = $later ? ' (+' . $later . ')' : '';
	if ( $cur ) {
		$status = 'pausada';
		$label  = 'Pausada' . ( $cur['fim'] ? ' até ' . dmads_pause_fmt( $cur['fim'] ) : '' );
		$main   = $cur;
	} elseif ( $next ) {
		$status = 'agendada';
		$label  = 'Pausa agendada: ' . dmads_pause_fmt( $next['inicio'] ) . ( $next['fim'] ? ' a ' . dmads_pause_fmt( $next['fim'] ) : '' ) . $more;
		$main   = $next;
	} else {
		$status = 'ativa';
		$label  = 'Ativa';
		$main   = array( 'id' => '', 'inicio' => '', 'fim' => '', 'motivo' => '' );
	}
	return array(
		'cid'      => $cid,
		'status'   => $status,
		'label'    => $label,
		'atual'    => $main['id'],
		'inicio'   => $main['inicio'],
		'fim'      => $main['fim'],
		'motivo'   => $main['motivo'],
		'agenda'   => $list,
		'ads_sync' => ! empty( $r['ads_sync'] ),
		'ads'      => isset( $r['ads'] ) && is_array( $r['ads'] ) ? $r['ads'] : array(),
		'script'   => array(
			'visto'  => isset( $seen['at'] ) ? $seen['at'] : '',
			'versao' => isset( $seen['v'] ) ? (int) $seen['v'] : 0,
			'pausa'  => isset( $seen['v'] ) && (int) $seen['v'] >= DMADS_PAUSE_SCRIPT,
		),
		'log'      => isset( $r['log'] ) ? array_slice( array_reverse( (array) $r['log'] ), 0, 10 ) : array(),
	);
}

function dmads_pause_is_paused( $cid ) {
	$cid = dmads_cid( $cid );
	if ( 10 !== strlen( $cid ) ) {
		return false;
	}
	$st = dmads_pause_state( $cid );
	return 'pausada' === $st['status'];
}

/** Todas as contas conhecidas, com a situação. */
function dmads_pauses_view() {
	$out = array();
	foreach ( dmads_ia_accounts() as $cid => $name ) {
		$out[] = array( 'client' => $name, 'account' => dmads_cid_display( $cid ) ) + dmads_pause_state( $cid );
	}
	usort( $out, function ( $a, $b ) {
		return strcasecmp( $a['client'], $b['client'] );
	} );
	return $out;
}

/** Mapa cid => {status, label, fim} para as telas. */
function dmads_pauses_map() {
	$out = array();
	foreach ( array_keys( dmads_pauses_raw() ) as $cid ) {
		$st = dmads_pause_state( $cid );
		if ( 'ativa' !== $st['status'] ) {
			$out[ (string) $cid ] = array( 'status' => $st['status'], 'label' => $st['label'], 'fim' => $st['fim'] );
		}
	}
	return $out;
}

function dmads_pause_log( &$r, $what ) {
	$r['log'][] = array( 'at' => dmads_pause_now(), 'user' => wp_get_current_user()->user_login, 'what' => $what );
	$r['log']   = array_slice( $r['log'], -30 );
}

/** Registra no Histórico da conta (para o agente e as IAs ligarem a pausa aos números). */
function dmads_pause_event( $cid, $title, $desc, $source = 'manual' ) {
	if ( ! function_exists( 'dmads_event_add' ) ) {
		return;
	}
	$all = dmads_ia_accounts();
	dmads_event_add( array(
		'title'       => $title,
		'description' => $desc,
		'client'      => isset( $all[ $cid ] ) ? $all[ $cid ] : '',
		'cid'         => $cid,
		'type'        => 'outro',
		'source'      => $source,
		'important'   => true,
		'key'         => 'pausa:' . $cid . ':' . md5( $title . dmads_pause_now() ),
	) );
}

/** Dois períodos se cruzam? (fim vazio = sem data de retorno) */
function dmads_pause_overlap( $a, $b ) {
	$a_end = '' === $a['fim'] ? '9999-12-31 23:59' : $a['fim'];
	$b_end = '' === $b['fim'] ? '9999-12-31 23:59' : $b['fim'];
	return $a['inicio'] < $b_end && $b['inicio'] < $a_end;
}

/**
 * Ações da tela:
 *  pausar   — pausa agora (retorno opcional);
 *  agendar  — cria uma pausa nova, ou altera a de "id";
 *  reativar — encerra agora a pausa que está valendo;
 *  cancelar — apaga a pausa "id" (ou a próxima);
 *  sync     — liga/desliga pausar também no Google Ads.
 */
function dmads_pause_action( $p ) {
	$cid = dmads_cid( isset( $p['account'] ) ? $p['account'] : '' );
	$acc = dmads_ia_accounts();
	if ( 10 !== strlen( $cid ) || ! isset( $acc[ $cid ] ) ) {
		return new WP_Error( 'dmads_pause_cid', 'Conta não encontrada.', array( 'status' => 404 ) );
	}
	$acao   = isset( $p['acao'] ) ? sanitize_key( $p['acao'] ) : '';
	$id     = isset( $p['id'] ) ? sanitize_key( $p['id'] ) : '';
	$all    = dmads_pauses_raw();
	$r      = isset( $all[ $cid ] ) ? $all[ $cid ] : array();
	$list   = dmads_pause_list( $r );
	$now    = dmads_pause_now();
	$motivo = isset( $p['motivo'] ) ? mb_substr( sanitize_text_field( $p['motivo'] ), 0, 120 ) : '';
	$ini    = dmads_pause_parse( isset( $p['inicio'] ) ? $p['inicio'] : '' );
	$fim    = dmads_pause_parse( isset( $p['fim'] ) ? $p['fim'] : '' );
	if ( null === $ini || null === $fim ) {
		return new WP_Error( 'dmads_pause_data', 'Data ou hora inválida.', array( 'status' => 400 ) );
	}
	$name = $acc[ $cid ];
	$was  = dmads_pause_state( $cid );

	if ( 'pausar' === $acao || 'agendar' === $acao ) {
		if ( 'pausar' === $acao ) {
			$ini = $now;
			$id  = '' !== $was['atual'] && 'pausada' === $was['status'] ? $was['atual'] : '';
		} elseif ( '' === $ini ) {
			return new WP_Error( 'dmads_pause_inicio', 'Informe quando a pausa começa.', array( 'status' => 400 ) );
		}
		if ( '' !== $fim && $fim <= $ini ) {
			return new WP_Error( 'dmads_pause_fim', 'O retorno precisa ser depois do início da pausa.', array( 'status' => 400 ) );
		}
		if ( '' !== $fim && $fim <= $now ) {
			return new WP_Error( 'dmads_pause_fim', 'O retorno já passou. Escolha uma data futura ou deixe em branco.', array( 'status' => 400 ) );
		}
		$new  = array( 'id' => '' !== $id ? $id : 'p' . substr( md5( $cid . $ini . microtime() ), 0, 8 ), 'inicio' => $ini, 'fim' => $fim, 'motivo' => $motivo );
		$keep = array();
		foreach ( $list as $q ) {
			if ( $q['id'] === $new['id'] ) {
				continue; // é a que está sendo alterada
			}
			if ( dmads_pause_overlap( $q, $new ) ) {
				return new WP_Error( 'dmads_pause_overlap', 'Este período cruza com outra pausa (' . dmads_pause_fmt( $q['inicio'] ) . ( $q['fim'] ? ' a ' . dmads_pause_fmt( $q['fim'] ) : ', sem retorno' ) . '). Altere ou cancele aquela primeiro.', array( 'status' => 400 ) );
			}
			$keep[] = $q;
		}
		$keep[]      = $new;
		$r['pausas'] = $keep;
		$editing     = '' !== $id;
		$txt         = ( 'pausar' === $acao ? 'pausou agora' : ( $editing ? 'alterou pausa para ' : 'agendou pausa para ' ) . dmads_pause_fmt( $ini ) ) . ( $fim ? ', retorno ' . dmads_pause_fmt( $fim ) : ', sem data de retorno' ) . ( $motivo ? ' (' . $motivo . ')' : '' );
		dmads_pause_log( $r, $txt );
		dmads_pause_event( $cid, ( 'pausar' === $acao ? 'Conta pausada' : ( $editing ? 'Pausa alterada' : 'Pausa agendada' ) ) . ( 'pausar' === $acao ? '' : ' ' . dmads_pause_fmt( $ini ) ) . ( $fim ? ' até ' . dmads_pause_fmt( $fim ) : '' ), ucfirst( $txt ) . '.' );
	} elseif ( 'reativar' === $acao ) {
		if ( 'pausada' !== $was['status'] ) {
			return new WP_Error( 'dmads_pause_ativa', 'A conta não está pausada agora.', array( 'status' => 400 ) );
		}
		$r['pausas'] = array_values( array_filter( $list, function ( $q ) use ( $was ) {
			return $q['id'] !== $was['atual'];
		} ) );
		dmads_pause_log( $r, 'reativou agora' );
		dmads_pause_event( $cid, 'Conta reativada', 'Pausa encerrada pelo painel.' );
	} elseif ( 'cancelar' === $acao ) {
		$id = '' !== $id ? $id : $was['atual'];
		$gone = null;
		foreach ( $list as $q ) {
			if ( $q['id'] === $id ) {
				$gone = $q;
			}
		}
		if ( ! $gone ) {
			return new WP_Error( 'dmads_pause_404', 'Pausa não encontrada.', array( 'status' => 404 ) );
		}
		$r['pausas'] = array_values( array_filter( $list, function ( $q ) use ( $id ) {
			return $q['id'] !== $id;
		} ) );
		dmads_pause_log( $r, 'cancelou a pausa de ' . dmads_pause_fmt( $gone['inicio'] ) );
		if ( $gone['inicio'] <= $now ) {
			dmads_pause_event( $cid, 'Conta reativada', 'Pausa encerrada pelo painel.' );
		}
	} elseif ( 'sync' === $acao ) {
		$r['pausas']   = $list;
		$r['ads_sync'] = ! empty( $p['ads_sync'] );
		dmads_pause_log( $r, $r['ads_sync'] ? 'ligou pausar também no Google Ads' : 'desligou pausar no Google Ads' );
	} else {
		return new WP_Error( 'dmads_pause_acao', 'Ação inválida.', array( 'status' => 400 ) );
	}
	unset( $r['inicio'], $r['fim'], $r['motivo'] ); // formato antigo
	$all[ $cid ] = $r;
	update_option( 'dmads_pauses', $all, false );
	return array( 'client' => $name, 'account' => dmads_cid_display( $cid ) ) + dmads_pause_state( $cid );
}

/* ---------------------------------------------------------------------
 * Conversa com o script de hora em hora (Google Ads)
 * ------------------------------------------------------------------ */

/** Marca que o script desta conta falou com o painel (e a versão dele). */
function dmads_pause_seen( $cid, $version ) {
	$seen = get_option( 'dmads_pause_seen', array() );
	$seen = is_array( $seen ) ? $seen : array();
	$prev = isset( $seen[ $cid ] ) ? $seen[ $cid ] : array();
	$now  = dmads_pause_now();
	if ( empty( $prev['at'] ) || (int) ( isset( $prev['v'] ) ? $prev['v'] : 0 ) !== (int) $version || strtotime( $now ) - strtotime( $prev['at'] ) >= 1800 ) {
		$seen[ $cid ] = array( 'at' => $now, 'v' => (int) $version );
		update_option( 'dmads_pause_seen', $seen, false );
	}
}

/** O que o script deve fazer agora: null = nada (Google Ads desligado para esta conta). */
function dmads_pause_for_script( $cid ) {
	$st = dmads_pause_state( $cid );
	if ( ! $st['ads_sync'] ) {
		// Desligou com campanhas ainda pausadas pelo painel: o script devolve as campanhas e para.
		if ( isset( $st['ads']['estado'] ) && 'pausadas' === $st['ads']['estado'] ) {
			return array( 'pausar' => false, 'rotulo' => DMADS_PAUSE_LABEL );
		}
		return null;
	}
	return array(
		'pausar' => 'pausada' === $st['status'],
		'rotulo' => DMADS_PAUSE_LABEL,
	);
}

/** O script conta o que fez: pausou, reativou ou erro. */
function dmads_pause_script_report( $data ) {
	$cid = dmads_cid( isset( $data['customer_id'] ) ? $data['customer_id'] : '' );
	$all = dmads_pauses_raw();
	if ( ! isset( $all[ $cid ] ) ) {
		return new WP_Error( 'dmads_pause_cid', 'Conta sem pausa configurada.', array( 'status' => 404 ) );
	}
	$acao = isset( $data['acao'] ) ? sanitize_key( $data['acao'] ) : '';
	$n    = isset( $data['campanhas'] ) ? (int) $data['campanhas'] : 0;
	$r    = $all[ $cid ];
	if ( 'pausou' === $acao ) {
		$r['ads'] = array( 'estado' => 'pausadas', 'at' => dmads_pause_now(), 'n' => $n, 'erro' => '' );
		dmads_pause_event( $cid, 'Google Ads: ' . $n . ' campanha(s) pausada(s) pelo painel', 'O script de hora em hora pausou as campanhas ativas e marcou com o rótulo "' . DMADS_PAUSE_LABEL . '".', 'google_ads' );
	} elseif ( 'reativou' === $acao ) {
		$r['ads'] = array( 'estado' => 'ativas', 'at' => dmads_pause_now(), 'n' => $n, 'erro' => '' );
		dmads_pause_event( $cid, 'Google Ads: ' . $n . ' campanha(s) reativada(s) pelo painel', 'O script de hora em hora reativou as campanhas com o rótulo "' . DMADS_PAUSE_LABEL . '".', 'google_ads' );
	} elseif ( 'erro' === $acao ) {
		$r['ads']         = isset( $r['ads'] ) && is_array( $r['ads'] ) ? $r['ads'] : array();
		$r['ads']['erro'] = mb_substr( sanitize_text_field( isset( $data['erro'] ) ? $data['erro'] : '' ), 0, 300 );
		$r['ads']['erro_at'] = dmads_pause_now();
	} else {
		return new WP_Error( 'dmads_pause_acao', 'Ação inválida.', array( 'status' => 400 ) );
	}
	$all[ $cid ] = $r;
	update_option( 'dmads_pauses', $all, false );
	return array( 'ok' => true );
}

/* ---------------------------------------------------------------------
 * REST
 * ------------------------------------------------------------------ */

add_action( 'rest_api_init', function () {
	$admin = function () {
		return current_user_can( DMADS_CAP );
	};
	register_rest_route( 'dmarts-ads/v1', '/pausas', array(
		array(
			'methods'             => WP_REST_Server::READABLE,
			'permission_callback' => $admin,
			'callback'            => function () {
				return rest_ensure_response( dmads_pauses_view() );
			},
		),
		array(
			'methods'             => WP_REST_Server::CREATABLE,
			'permission_callback' => $admin,
			'callback'            => function ( WP_REST_Request $req ) {
				$res = dmads_pause_action( (array) $req->get_json_params() );
				return is_wp_error( $res ) ? $res : rest_ensure_response( $res );
			},
		),
	) );
	register_rest_route( 'dmarts-ads/v1', '/balance/pausa', array(
		'methods'             => WP_REST_Server::CREATABLE,
		'permission_callback' => 'dmads_balance_token_ok',
		'callback'            => function ( WP_REST_Request $req ) {
			$res = dmads_pause_script_report( (array) $req->get_json_params() );
			return is_wp_error( $res ) ? $res : rest_ensure_response( $res );
		},
	) );
} );

/** Dados da tela Pausas. */
function dmads_pause_screen_config() {
	return array(
		'pauseAccounts' => dmads_pauses_view(),
		'pauseLabel'    => DMADS_PAUSE_LABEL,
		'saldosUrl'     => dmads_app_url( array( 'tela' => 'saldos' ) ),
	);
}
