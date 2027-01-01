<?php
/**
 * Alerta de saldo (contas pré-pagas).
 *
 * Com o script versão 3, o saldo vem do próprio Google (limite do orçamento da conta − valor veiculado) e as
 * recargas entram sozinhas. Sem essa leitura (script antigo ou conta pós-paga), o saldo é estimado assim:
 *   saldo informado (referência) + recargas registradas depois dela − custo desde a referência.
 * O custo vem do script "Alerta de saldo", que roda de hora em hora em cada conta e conversa com
 * os endpoints /balance/* abaixo usando um token. A decisão de alertar fica aqui no PHP, para poder
 * mudar as regras pelo GitHub sem mexer nos scripts das contas.
 *
 * @package dmarts-ads
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/* ---------------------------------------------------------------------
 * Armazenamento
 * ------------------------------------------------------------------ */

function dmads_cid( $id ) {
	return preg_replace( '/\D/', '', (string) $id );
}

function dmads_cid_display( $cid ) {
	$cid = dmads_cid( $cid );
	return 10 === strlen( $cid ) ? substr( $cid, 0, 3 ) . '-' . substr( $cid, 3, 3 ) . '-' . substr( $cid, 6 ) : $cid;
}

function dmads_now_local() {
	return wp_date( 'Y-m-d H:i' );
}

/** Configurações gerais: e-mail de alerta e token do script. */
function dmads_balance_settings() {
	$s = get_option( 'dmads_balance_settings', array() );
	if ( ! is_array( $s ) ) {
		$s = array();
	}
	$changed = false;
	if ( empty( $s['token'] ) ) {
		$s['token'] = wp_generate_password( 40, false, false );
		$changed    = true;
	}
	if ( empty( $s['email'] ) ) {
		$s['email'] = get_option( 'admin_email' );
		$changed    = true;
	}
	if ( $changed ) {
		update_option( 'dmads_balance_settings', $s, false );
	}
	return $s;
}

/** Contas monitoradas, indexadas pelo ID da conta (só números). Semeia com o último relatório. */
function dmads_balances_all() {
	$all = get_option( 'dmads_balances', null );
	if ( ! is_array( $all ) ) {
		$all    = array();
		$latest = function_exists( 'dmads_get_report' ) ? dmads_get_report( '' ) : null;
		if ( $latest && ! empty( $latest['clients'] ) ) {
			foreach ( $latest['clients'] as $c ) {
				$cid = dmads_cid( isset( $c['account'] ) ? $c['account'] : '' );
				if ( 10 === strlen( $cid ) ) {
					$all[ $cid ] = dmads_balance_defaults( $cid, isset( $c['name'] ) ? $c['name'] : '' );
				}
			}
		}
		update_option( 'dmads_balances', $all, false );
	}
	return $all;
}

function dmads_balance_defaults( $cid, $name ) {
	return array(
		'cid'           => dmads_cid( $cid ),
		'name'          => sanitize_text_field( $name ),
		'enabled'       => true,
		'min'           => 0,
		'min_days'      => 0,
		'email'         => '',
		'ref_balance'   => null,
		'ref_at'        => '',
		'topups'        => array(),
		'last'          => array(),
		'last_alert'    => array(),
		'google'        => array(),
		'gids_off'      => array(),
		'pay_method'    => '',
		'gio_connected' => false,
	);
}

function dmads_balances_save( $all ) {
	update_option( 'dmads_balances', $all, false );
}

function dmads_balance_get( $cid ) {
	$all = dmads_balances_all();
	$cid = dmads_cid( $cid );
	return isset( $all[ $cid ] ) ? array_merge( dmads_balance_defaults( $cid, '' ), $all[ $cid ] ) : null;
}

function dmads_balance_put( $acc ) {
	$all                = dmads_balances_all();
	$all[ $acc['cid'] ] = $acc;
	dmads_balances_save( $all );
	return $acc;
}

/** Soma das recargas feitas depois da referência. */
function dmads_balance_topups_since_ref( $acc ) {
	$sum = 0.0;
	foreach ( (array) $acc['topups'] as $t ) {
		if ( '' === $acc['ref_at'] || strcmp( (string) $t['at'], (string) $acc['ref_at'] ) >= 0 ) {
			$sum += (float) $t['amount'];
		}
	}
	return $sum;
}

/** Visão calculada de uma conta, para a tela, a API e o agente. */
function dmads_balance_view( $acc ) {
	$acc       = array_merge( dmads_balance_defaults( $acc['cid'], '' ), $acc );
	$has_ref   = null !== $acc['ref_balance'] && '' !== $acc['ref_at'];
	$last      = (array) $acc['last'];
	$last_ok   = $has_ref && ! empty( $last['ref_at'] ) && $last['ref_at'] === $acc['ref_at'];
	$cost      = $last_ok ? (float) $last['cost_since_ref'] : 0.0;
	$topups    = $has_ref ? dmads_balance_topups_since_ref( $acc ) : 0.0;
	$estimated = $has_ref ? round( (float) $acc['ref_balance'] + $topups - $cost, 2 ) : null;
	$google    = dmads_balance_google_ok( $acc );
	if ( $google ) {
		$estimated = (float) $acc['google']['limit'] - (float) $acc['google']['served'];
		foreach ( (array) $acc['topups'] as $t ) { // recarga registrada à mão depois da última leitura
			if ( empty( $t['gid'] ) && strcmp( (string) $t['at'], (string) $acc['google']['at'] ) > 0 ) {
				$estimated += (float) $t['amount'];
			}
		}
		$estimated = round( $estimated, 2 );
	}
	$avg       = isset( $last['avg_daily'] ) ? (float) $last['avg_daily'] : 0.0;
	$days      = ( null !== $estimated && $avg > 0 ) ? round( max( 0, $estimated ) / $avg, 1 ) : null;

	if ( ! $acc['enabled'] ) {
		$status = array( 'level' => 'light', 'label' => 'Desligado' );
	} elseif ( function_exists( 'dmads_pause_is_paused' ) && dmads_pause_is_paused( $acc['cid'] ) ) {
		$status = array( 'level' => 'light', 'label' => 'Pausada' ); // conta pausada: não alerta saldo
	} elseif ( null === $estimated ) {
		$status = array( 'level' => 'info', 'label' => 'Informe o saldo' );
	} elseif ( $estimated <= 0 ) {
		$status = array( 'level' => 'danger', 'label' => 'Zerado' );
	} elseif ( $estimated < (float) $acc['min'] || ( $acc['min_days'] > 0 && null !== $days && $days < (float) $acc['min_days'] ) ) {
		$status = array( 'level' => 'warning', 'label' => 'Abaixo do mínimo' );
	} else {
		$status = array( 'level' => 'success', 'label' => 'OK' );
	}

	$stale = empty( $last['checked_at'] ) || ( time() - strtotime( $last['checked_at'] . ' ' . wp_timezone_string() ) ) > 3 * HOUR_IN_SECONDS;

	return array(
		'cid'            => $acc['cid'],
		'account'        => dmads_cid_display( $acc['cid'] ),
		'name'           => $acc['name'],
		'enabled'        => (bool) $acc['enabled'],
		'min'            => (float) $acc['min'],
		'min_days'       => (float) $acc['min_days'],
		'email'          => $acc['email'],
		'ref_balance'    => $has_ref ? (float) $acc['ref_balance'] : null,
		'ref_at'         => $acc['ref_at'],
		'topups'         => array_values( (array) $acc['topups'] ),
		'topups_since'   => $topups,
		'cost_since_ref' => $cost,
		'estimated'      => $estimated,
		'source'         => $google ? 'google' : 'estimado',
		'pay_method'     => $acc['pay_method'],
		'gio_connected'  => ! empty( $acc['gio_connected'] ),
		'google_at'      => $google && isset( $acc['google']['at'] ) ? (string) $acc['google']['at'] : '',
		'avg_daily'      => $avg,
		'cost_today'     => isset( $last['cost_today'] ) ? (float) $last['cost_today'] : null,
		'days_left'      => $days,
		'checked_at'     => isset( $last['checked_at'] ) ? $last['checked_at'] : '',
		'stale'          => $stale,
		'currency'       => isset( $last['currency'] ) ? $last['currency'] : 'BRL',
		'status'         => $status,
		'last_alert'     => (array) $acc['last_alert'],
	);
}

function dmads_balances_view_all() {
	$out = array();
	foreach ( dmads_balances_all() as $acc ) {
		$out[] = dmads_balance_view( $acc );
	}
	usort( $out, function ( $a, $b ) {
		return strcasecmp( $a['name'], $b['name'] );
	} );
	return $out;
}

/* ---------------------------------------------------------------------
 * Ações (usadas pela tela e pela API)
 * ------------------------------------------------------------------ */

function dmads_parse_money( $v ) {
	if ( is_numeric( $v ) ) {
		return (float) $v;
	}
	$v = preg_replace( '/[^\d,.\-]/', '', (string) $v );
	if ( false !== strpos( $v, ',' ) ) { // formato brasileiro: 1.234,56
		$v = str_replace( '.', '', $v );
		$v = str_replace( ',', '.', $v );
	}
	return is_numeric( $v ) ? (float) $v : null;
}

function dmads_parse_local_datetime( $v ) {
	$v = trim( (string) $v );
	if ( '' === $v ) {
		return dmads_now_local();
	}
	$v = str_replace( 'T', ' ', $v );
	return preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', substr( $v, 0, 16 ) ) ? substr( $v, 0, 16 ) : null;
}

function dmads_balance_require( $cid ) {
	$acc = dmads_balance_get( $cid );
	return $acc ? $acc : new WP_Error( 'dmads_balance_not_found', 'Conta não encontrada.', array( 'status' => 404 ) );
}

function dmads_balance_upsert( $f ) {
	$cid = dmads_cid( isset( $f['cid'] ) ? $f['cid'] : '' );
	if ( 10 !== strlen( $cid ) ) {
		return new WP_Error( 'dmads_balance_cid', 'Informe o ID da conta com 10 dígitos (ex.: 123-456-7890).', array( 'status' => 400 ) );
	}
	$acc = dmads_balance_get( $cid );
	if ( ! $acc ) {
		$acc = dmads_balance_defaults( $cid, isset( $f['name'] ) ? $f['name'] : '' );
	}
	if ( isset( $f['name'] ) && '' !== trim( $f['name'] ) ) {
		$acc['name'] = sanitize_text_field( $f['name'] );
	}
	if ( isset( $f['pay_method'] ) ) {
		$acc['pay_method'] = dmads_pay_method( $f['pay_method'] );
	}
	if ( isset( $f['enabled'] ) ) {
		$acc['enabled'] = (bool) $f['enabled'];
	}
	foreach ( array( 'min', 'min_days' ) as $k ) {
		if ( isset( $f[ $k ] ) ) {
			$n = dmads_parse_money( $f[ $k ] );
			if ( null === $n || $n < 0 ) {
				return new WP_Error( 'dmads_balance_num', 'Valor inválido.', array( 'status' => 400 ) );
			}
			$acc[ $k ] = $n;
		}
	}
	if ( isset( $f['email'] ) ) {
		$e = trim( (string) $f['email'] );
		if ( '' !== $e && ! is_email( $e ) ) {
			return new WP_Error( 'dmads_balance_email', 'Informe um e-mail válido.', array( 'status' => 400 ) );
		}
		$acc['email'] = '' === $e ? '' : sanitize_email( $e );
	}
	return dmads_balance_view( dmads_balance_put( $acc ) );
}

function dmads_balance_set_reference( $cid, $amount, $at ) {
	$acc = dmads_balance_require( $cid );
	if ( is_wp_error( $acc ) ) {
		return $acc;
	}
	$n  = dmads_parse_money( $amount );
	$at = dmads_parse_local_datetime( $at );
	if ( null === $n || null === $at ) {
		return new WP_Error( 'dmads_balance_ref', 'Informe o saldo e a data/hora corretamente.', array( 'status' => 400 ) );
	}
	$acc['ref_balance'] = $n;
	$acc['ref_at']      = $at;
	$acc['last_alert']  = array();
	// Recargas anteriores à referência já estão no saldo informado.
	$acc['topups'] = array_values( array_filter( (array) $acc['topups'], function ( $t ) use ( $at ) {
		return strcmp( (string) $t['at'], $at ) >= 0;
	} ) );
	return dmads_balance_view( dmads_balance_put( $acc ) );
}

function dmads_balance_add_topup( $cid, $amount, $at, $note = '', $method = '' ) {
	$acc = dmads_balance_require( $cid );
	if ( is_wp_error( $acc ) ) {
		return $acc;
	}
	$n  = dmads_parse_money( $amount );
	$at = dmads_parse_local_datetime( $at );
	if ( null === $n || $n <= 0 || null === $at ) {
		return new WP_Error( 'dmads_balance_topup', 'Informe o valor da recarga e a data/hora.', array( 'status' => 400 ) );
	}
	if ( dmads_balance_google_ok( $acc ) ) {
		$i = dmads_balance_find_topup( $acc, $n, $at, true );
		if ( null !== $i ) {
			return new WP_Error( 'dmads_balance_topup_dup', 'Este crédito já entrou sozinho pelo Google em ' . dmads_fmt_datetime( $acc['topups'][ $i ]['at'] ) . '. Se for outro, ele também vai entrar sozinho na próxima leitura.', array( 'status' => 409 ) );
		}
	}
	$topup             = array(
		'amount' => $n,
		'at'     => $at,
		'note'   => sanitize_text_field( $note ),
		'method' => dmads_pay_method( $method ),
	);
	$acc['topups'][]   = $topup;
	$acc['last_alert'] = array();
	$view              = dmads_balance_view( dmads_balance_put( $acc ) );
	do_action( 'dmads_balance_topup', $view, $topup );
	return $view;
}

function dmads_balance_remove_topup( $cid, $index ) {
	$acc = dmads_balance_require( $cid );
	if ( is_wp_error( $acc ) ) {
		return $acc;
	}
	$index = (int) $index;
	if ( ! isset( $acc['topups'][ $index ] ) ) {
		return new WP_Error( 'dmads_balance_topup_404', 'Recarga não encontrada.', array( 'status' => 404 ) );
	}
	if ( ! empty( $acc['topups'][ $index ]['gid'] ) ) {
		$acc['gids_off'][] = (string) $acc['topups'][ $index ]['gid']; // para não voltar na próxima leitura
	}
	array_splice( $acc['topups'], $index, 1 );
	return dmads_balance_view( dmads_balance_put( $acc ) );
}

/* ---------------------------------------------------------------------
 * Saldo e créditos informados pelo Google (script versão 3)
 * ------------------------------------------------------------------ */

function dmads_pay_methods() {
	return array( 'PIX', 'Boleto', 'Cartão', 'Transferência', 'Outro' );
}

function dmads_pay_method( $v ) {
	$v = sanitize_text_field( (string) $v );
	return in_array( $v, dmads_pay_methods(), true ) ? $v : '';
}

/** O saldo do Google só vale se foi lido depois do último saldo informado à mão. */
function dmads_balance_google_ok( $acc ) {
	$g = isset( $acc['google'] ) ? (array) $acc['google'] : array();
	return isset( $g['limit'], $g['served'], $g['at'] ) && strcmp( (string) $g['at'], (string) $acc['ref_at'] ) >= 0;
}

/** Procura uma recarga de mesmo valor com até 4 dias de diferença. $auto: já ligada (ou não) a um crédito do Google. */
function dmads_balance_find_topup( $acc, $amount, $at, $auto, $days = 4 ) {
	$best = null;
	$near = $days * DAY_IN_SECONDS + 1;
	foreach ( (array) $acc['topups'] as $i => $t ) {
		if ( empty( $t['gid'] ) === $auto || abs( (float) $t['amount'] - $amount ) > 0.009 ) {
			continue;
		}
		$d = abs( strtotime( $t['at'] ) - strtotime( $at ) );
		if ( $d < $near ) {
			$near = $d;
			$best = $i;
		}
	}
	return $best;
}

/**
 * Guarda o saldo lido no Google e registra os créditos novos. Não grava: devolve a conta e as recargas criadas.
 *
 * @return array {0: conta, 1: recargas novas}
 */
function dmads_balance_apply_google( $acc, $g ) {
	$new = array();
	if ( ! is_array( $g ) || ! isset( $g['limite'], $g['gasto'] ) || ! is_numeric( $g['limite'] ) || ! is_numeric( $g['gasto'] ) ) {
		// Script antigo (v2) ou erro de leitura: normalmente limpa acc['google'] e volta ao cálculo estimado.
		// Mas se a conta é sincronizada pela GIO (gio_connected=true), preserva o campo google para o sync da GIO
		// continuar valendo até a próxima sincronização horária.
		if ( empty( $acc['gio_connected'] ) ) {
			$acc['google'] = array();
		}
		return array( $acc, $new );
	}
	$acc['google'] = array(
		'limit'  => round( (float) $g['limite'], 2 ),
		'served' => round( (float) $g['gasto'], 2 ),
		'at'     => dmads_now_local(),
	);
	try {
		$tz = new DateTimeZone( isset( $g['tz'] ) && is_string( $g['tz'] ) && '' !== $g['tz'] ? $g['tz'] : wp_timezone_string() );
	} catch ( Exception $e ) {
		$tz = wp_timezone();
	}
	$todo = array();
	foreach ( array_slice( isset( $g['creditos'] ) ? (array) $g['creditos'] : array(), -200 ) as $c ) {
		$gid    = preg_replace( '/\D/', '', isset( $c['id'] ) ? (string) $c['id'] : '' );
		$amount = isset( $c['valor'] ) ? round( (float) $c['valor'], 2 ) : 0;
		$dt     = isset( $c['em'] ) ? date_create_immutable( (string) $c['em'], $tz ) : false;
		if ( '' === $gid || $amount <= 0 || ! $dt ) {
			continue;
		}
		$at    = $dt->setTimezone( wp_timezone() )->format( 'Y-m-d H:i' );
		$known = in_array( $gid, array_map( 'strval', (array) $acc['gids_off'] ), true )
			|| in_array( $gid, array_map( 'strval', array_column( (array) $acc['topups'], 'gid' ) ), true );
		if ( $known || ( '' !== $acc['ref_at'] && strcmp( $at, $acc['ref_at'] ) < 0 ) ) {
			continue; // já registrado, removido à mão ou anterior ao saldo informado
		}
		$todo[ $gid ] = array( $amount, $at );
	}
	// Liga primeiro os pares mais próximos: já registrado à mão só é confirmado, sem contar duas vezes.
	foreach ( array( 0.25, 1, 2, 4 ) as $days ) {
		foreach ( $todo as $gid => $c ) {
			$i = dmads_balance_find_topup( $acc, $c[0], $c[1], false, $days );
			if ( null !== $i ) {
				$acc['topups'][ $i ]['gid'] = (string) $gid;
				unset( $todo[ $gid ] );
			}
		}
	}
	foreach ( $todo as $gid => $c ) {
		$topup             = array(
			'amount' => $c[0],
			'at'     => $c[1],
			'note'   => '',
			'method' => $acc['pay_method'],
			'gid'    => (string) $gid,
		);
		$acc['topups'][]   = $topup;
		$acc['last_alert'] = array();
		$new[]             = $topup;
	}
	usort( $acc['topups'], function ( $a, $b ) {
		return strcmp( (string) $a['at'], (string) $b['at'] );
	} );
	return array( $acc, $new );
}

function dmads_balance_set_topup_method( $cid, $index, $method ) {
	$acc = dmads_balance_require( $cid );
	if ( is_wp_error( $acc ) ) {
		return $acc;
	}
	$index = (int) $index;
	if ( ! isset( $acc['topups'][ $index ] ) ) {
		return new WP_Error( 'dmads_balance_topup_404', 'Recarga não encontrada.', array( 'status' => 404 ) );
	}
	$acc['topups'][ $index ]['method'] = dmads_pay_method( $method );
	$view                              = dmads_balance_view( dmads_balance_put( $acc ) );
	do_action( 'dmads_balance_topup_changed', $view, $acc['topups'][ $index ] );
	return $view;
}

function dmads_balance_delete( $cid ) {
	$all = dmads_balances_all();
	unset( $all[ dmads_cid( $cid ) ] );
	dmads_balances_save( $all );
	return array( 'deleted' => true );
}

/* ---------------------------------------------------------------------
 * Conversa com o script das contas
 * ------------------------------------------------------------------ */

function dmads_balance_token_ok( WP_REST_Request $r ) {
	$given = (string) $r->get_header( 'x-dmads-token' );
	if ( '' === $given ) {
		$given = (string) $r->get_param( 'token' );
	}
	$s = dmads_balance_settings();
	return '' !== $given && hash_equals( (string) $s['token'], $given );
}

/** Configuração que o script precisa. Cadastra a conta automaticamente na primeira vez. */
function dmads_balance_script_config( $cid, $name ) {
	$cid = dmads_cid( $cid );
	if ( 10 !== strlen( $cid ) ) {
		return new WP_Error( 'dmads_balance_cid', 'ID de conta inválido.', array( 'status' => 400 ) );
	}
	$acc = dmads_balance_get( $cid );
	if ( ! $acc ) {
		$acc = dmads_balance_put( dmads_balance_defaults( $cid, $name ) );
	} elseif ( '' === $acc['name'] && '' !== $name ) {
		$acc['name'] = sanitize_text_field( $name );
		dmads_balance_put( $acc );
	}
	$ref_iso = '';
	if ( '' !== $acc['ref_at'] ) {
		$dt      = date_create_immutable( $acc['ref_at'], wp_timezone() );
		$ref_iso = $dt ? $dt->format( DATE_ATOM ) : '';
	}
	return array(
		'enabled' => (bool) $acc['enabled'] && null !== $acc['ref_balance'] && '' !== $ref_iso,
		'ref_iso' => $ref_iso,
		'ref_at'  => $acc['ref_at'],
		'google'  => (bool) $acc['enabled'],
	);
}

/** Recebe o custo medido pelo script, recalcula e decide se precisa alertar. */
function dmads_balance_script_report( $data ) {
	$cid = dmads_cid( isset( $data['customer_id'] ) ? $data['customer_id'] : '' );
	$acc = dmads_balance_get( $cid );
	if ( ! $acc ) {
		return new WP_Error( 'dmads_balance_not_found', 'Conta não encontrada.', array( 'status' => 404 ) );
	}
	$acc['last'] = array(
		'ref_at'         => isset( $data['ref_at'] ) ? sanitize_text_field( $data['ref_at'] ) : '',
		'cost_since_ref' => round( (float) ( isset( $data['cost_since_ref'] ) ? $data['cost_since_ref'] : 0 ), 2 ),
		'avg_daily'      => round( (float) ( isset( $data['avg_daily'] ) ? $data['avg_daily'] : 0 ), 2 ),
		'cost_today'     => round( (float) ( isset( $data['cost_today'] ) ? $data['cost_today'] : 0 ), 2 ),
		'currency'       => isset( $data['currency'] ) ? sanitize_text_field( $data['currency'] ) : 'BRL',
		'checked_at'     => dmads_now_local(),
	);
	list( $acc, $new ) = dmads_balance_apply_google( $acc, isset( $data['google'] ) ? $data['google'] : null );
	$view  = dmads_balance_view( $acc );
	$alert = null;

	if ( in_array( $view['status']['label'], array( 'Zerado', 'Abaixo do mínimo' ), true ) ) {
		$level = 'Zerado' === $view['status']['label'] ? 'empty' : 'low';
		$prev  = (array) $acc['last_alert'];
		$again = empty( $prev['at'] )
			|| ( 'empty' === $level && ( isset( $prev['level'] ) ? $prev['level'] : '' ) !== 'empty' )
			|| ( time() - strtotime( $prev['at'] . ' ' . wp_timezone_string() ) ) >= DAY_IN_SECONDS;
		if ( $again ) {
			$alert             = dmads_balance_alert_message( $view, $level );
			$alert['whatsapp'] = dmads_whatsapp_send( dmads_balance_alert_text( $view, $level ) );
			$acc['last_alert'] = array(
				'level' => $level,
				'at'    => dmads_now_local(),
			);
		}
	} else {
		$acc['last_alert'] = array();
	}
	dmads_balance_put( $acc );
	foreach ( $new as $t ) {
		do_action( 'dmads_balance_topup', $view, $t );
	}

	return array(
		'source'    => $view['source'],
		'creditos'  => count( $new ),
		'status'    => $view['status'],
		'estimated' => $view['estimated'],
		'days_left' => $view['days_left'],
		'alert'     => $alert,
	);
}

function dmads_money_br( $v ) {
	return 'R$ ' . number_format( (float) $v, 2, ',', '.' );
}

function dmads_balance_alert_message( $v, $level ) {
	$s  = dmads_balance_settings();
	$to = '' !== $v['email'] ? $v['email'] : $s['email'];
	if ( 'empty' === $level ) {
		$subject = '[Saldo zerado] ' . $v['name'] . ' — Google Ads';
		$head    = 'O saldo estimado da conta acabou. Os anúncios podem parar a qualquer momento.';
	} else {
		$subject = '[Saldo baixo] ' . $v['name'] . ' — ' . dmads_money_br( $v['estimated'] );
		$head    = 'O saldo estimado ficou abaixo do mínimo configurado.';
	}
	$google = 'google' === $v['source'];
	$rows = array(
		'Cliente'                => $v['name'],
		'Conta'                  => $v['account'],
		( $google ? 'Saldo no Google' : 'Saldo estimado' ) => dmads_money_br( $v['estimated'] ),
		'Mínimo configurado'     => dmads_money_br( $v['min'] ),
		'Gasto médio por dia'    => dmads_money_br( $v['avg_daily'] ),
		'Dura aproximadamente'   => null === $v['days_left'] ? '—' : number_format( $v['days_left'], 1, ',', '.' ) . ' dia(s)',
	);
	if ( ! $google ) {
		$rows['Saldo informado em'] = dmads_fmt_datetime( $v['ref_at'] ) . ' (' . dmads_money_br( $v['ref_balance'] ) . ')';
	}
	if ( $google ) {
		$head = str_replace( 'O saldo estimado', 'O saldo', $head );
	}
	$todo = $google ? 'Quando o crédito entrar no Google Ads, o painel registra sozinho em até 1 hora.' : 'Depois de pagar, registre a recarga no painel para o cálculo continuar certo:';
	$foot = $google ? 'Saldo lido no próprio Google Ads na última hora.' : 'Valor estimado: saldo informado + recargas registradas − custo desde então. Confira em Faturamento → Resumo.';
	$html = '<div style="font-family:Arial,sans-serif;font-size:14px;color:#161616">'
		. '<p style="margin:0 0 12px"><strong>' . esc_html( $head ) . '</strong></p>'
		. '<table cellpadding="6" style="border-collapse:collapse;border:1px solid #e9e9e9">';
	foreach ( $rows as $k => $val ) {
		$html .= '<tr><td style="border:1px solid #e9e9e9;color:#4b4b4b">' . esc_html( $k ) . '</td><td style="border:1px solid #e9e9e9"><strong>' . esc_html( $val ) . '</strong></td></tr>';
	}
	$html .= '</table>'
		. '<p style="margin:14px 0 6px">' . esc_html( $todo ) . '</p>'
		. '<p style="margin:0 0 14px"><a href="' . esc_url( dmads_app_url( array( 'tela' => 'saldos' ) ) ) . '">Abrir Saldos no painel DM Arts</a></p>'
		. '<p style="margin:0;color:#8b8b8b;font-size:12px">' . esc_html( $foot ) . '</p></div>';
	return array(
		'to'      => $to,
		'subject' => $subject,
		'html'    => $html,
		'level'   => $level,
	);
}

function dmads_fmt_datetime( $s ) {
	if ( ! preg_match( '/^(\d{4})-(\d{2})-(\d{2}) (\d{2}:\d{2})/', (string) $s, $m ) ) {
		return (string) $s;
	}
	return $m[3] . '/' . $m[2] . '/' . $m[1] . ' ' . $m[4];
}

/* ---------------------------------------------------------------------
 * WhatsApp (Evolution API ou webhook, por exemplo do n8n)
 * ------------------------------------------------------------------ */

function dmads_balance_alert_text( $v, $level ) {
	$head = 'empty' === $level ? '🔴 *Saldo zerado* — ' . $v['name'] : '🟡 *Saldo baixo* — ' . $v['name'];
	$days = null === $v['days_left'] ? '—' : number_format( $v['days_left'], 1, ',', '.' ) . ' dia(s)';
	return $head . "\n"
		. 'Conta: ' . $v['account'] . "\n"
		. ( 'google' === $v['source'] ? 'Saldo no Google: *' : 'Saldo estimado: *' ) . dmads_money_br( $v['estimated'] ) . '*' . "\n"
		. 'Mínimo: ' . dmads_money_br( $v['min'] ) . "\n"
		. 'Gasto médio/dia: ' . dmads_money_br( $v['avg_daily'] ) . ' · dura ~' . $days . "\n"
		. ( 'google' === $v['source'] ? 'A recarga entra sozinha no painel em até 1 hora: ' : 'Depois de pagar, registre a recarga: ' ) . dmads_app_url( array( 'tela' => 'saldos' ) );
}

/** Configuração pública do WhatsApp (sem a chave). */
function dmads_whatsapp_public() {
	$s = dmads_balance_settings();
	$w = isset( $s['whatsapp'] ) && is_array( $s['whatsapp'] ) ? $s['whatsapp'] : array();
	return array(
		'mode'     => isset( $w['mode'] ) ? $w['mode'] : 'off',
		'url'      => isset( $w['url'] ) ? $w['url'] : '',
		'instance' => isset( $w['instance'] ) ? $w['instance'] : '',
		'number'   => isset( $w['number'] ) ? $w['number'] : '',
		'webhook'  => isset( $w['webhook'] ) ? $w['webhook'] : '',
		'has_key'  => ! empty( $w['key'] ),
	);
}

function dmads_whatsapp_save( $p ) {
	$s = dmads_balance_settings();
	$w = isset( $s['whatsapp'] ) && is_array( $s['whatsapp'] ) ? $s['whatsapp'] : array();
	$mode = isset( $p['mode'] ) && in_array( $p['mode'], array( 'off', 'evolution', 'webhook' ), true ) ? $p['mode'] : 'off';
	$w['mode'] = $mode;
	foreach ( array( 'url', 'webhook' ) as $k ) {
		if ( isset( $p[ $k ] ) ) {
			$u = trim( (string) $p[ $k ] );
			if ( '' !== $u && ( ! filter_var( $u, FILTER_VALIDATE_URL ) || ! preg_match( '#^https?://#i', $u ) ) ) {
				return new WP_Error( 'dmads_wa_url', 'Endereço inválido: use a URL completa, começando com https://', array( 'status' => 400 ) );
			}
			$w[ $k ] = esc_url_raw( untrailingslashit( $u ) );
		}
	}
	if ( isset( $p['instance'] ) ) {
		$w['instance'] = sanitize_text_field( $p['instance'] );
	}
	if ( isset( $p['number'] ) ) {
		$w['number'] = preg_replace( '/\D/', '', (string) $p['number'] );
	}
	if ( isset( $p['key'] ) && '' !== trim( (string) $p['key'] ) ) {
		$w['key'] = sanitize_text_field( $p['key'] );
	}
	if ( 'evolution' === $mode && ( empty( $w['url'] ) || empty( $w['instance'] ) || empty( $w['key'] ) || empty( $w['number'] ) ) ) {
		return new WP_Error( 'dmads_wa_missing', 'Para a Evolution API, preencha URL, instância, chave (apikey) e número.', array( 'status' => 400 ) );
	}
	if ( 'webhook' === $mode && empty( $w['webhook'] ) ) {
		return new WP_Error( 'dmads_wa_missing', 'Informe a URL do webhook.', array( 'status' => 400 ) );
	}
	$s['whatsapp'] = $w;
	update_option( 'dmads_balance_settings', $s, false );
	return dmads_whatsapp_public();
}

/**
 * Envia a mensagem pelo WhatsApp configurado. Não interrompe o alerta por e-mail se falhar.
 *
 * @return array {sent: bool, error?: string}
 */
function dmads_whatsapp_send( $text ) {
	$s = dmads_balance_settings();
	$w = isset( $s['whatsapp'] ) && is_array( $s['whatsapp'] ) ? $s['whatsapp'] : array();
	$mode = isset( $w['mode'] ) ? $w['mode'] : 'off';
	if ( 'evolution' === $mode ) {
		$res = wp_remote_post(
			$w['url'] . '/message/sendText/' . rawurlencode( $w['instance'] ),
			array(
				'timeout' => 15,
				'headers' => array( 'Content-Type' => 'application/json', 'apikey' => $w['key'] ),
				'body'    => wp_json_encode( array( 'number' => $w['number'], 'text' => $text ) ),
			)
		);
	} elseif ( 'webhook' === $mode ) {
		$res = wp_remote_post(
			$w['webhook'],
			array(
				'timeout' => 15,
				'headers' => array( 'Content-Type' => 'application/json' ),
				'body'    => wp_json_encode( array( 'source' => 'dmarts-ads', 'type' => 'saldo', 'number' => isset( $w['number'] ) ? $w['number'] : '', 'text' => $text ) ),
			)
		);
	} else {
		return array( 'sent' => false, 'error' => 'WhatsApp desligado.' );
	}
	if ( is_wp_error( $res ) ) {
		return array( 'sent' => false, 'error' => $res->get_error_message() );
	}
	$code = (int) wp_remote_retrieve_response_code( $res );
	if ( $code < 200 || $code >= 300 ) {
		return array( 'sent' => false, 'error' => 'Resposta ' . $code . ': ' . substr( wp_strip_all_tags( wp_remote_retrieve_body( $res ) ), 0, 200 ) );
	}
	return array( 'sent' => true );
}

/* ---------------------------------------------------------------------
 * Script das contas (gerado com o endereço do site e o token)
 * ------------------------------------------------------------------ */

function dmads_balance_script_code() {
	$s    = dmads_balance_settings();
	$base = esc_url_raw( rest_url( 'dmarts-ads/v1/balance/' ) );
	$code = file_get_contents( __DIR__ . '/../assets/alerta-saldo.js' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
	return str_replace(
		array( '__DMADS_ENDPOINT__', '__DMADS_TOKEN__' ),
		array( $base, $s['token'] ),
		(string) $code
	);
}

/** Ponte em Google Apps Script para contas sem o script de saldo (lê a aba Saldo_Custos da planilha). */
function dmads_balance_bridge_code() {
	$s    = dmads_balance_settings();
	$code = file_get_contents( __DIR__ . '/../assets/ponte-saldo.js' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
	return str_replace(
		array( '__DMADS_ENDPOINT__', '__DMADS_TOKEN__' ),
		array( esc_url_raw( rest_url( 'dmarts-ads/v1/balance/' ) ), $s['token'] ),
		(string) $code
	);
}

/* ---------------------------------------------------------------------
 * API REST
 * ------------------------------------------------------------------ */

add_action( 'rest_api_init', function () {
	$admin = function () {
		return current_user_can( DMADS_CAP );
	};
	$wrap  = function ( $res ) {
		return is_wp_error( $res ) ? $res : rest_ensure_response( $res );
	};

	// Script das contas (token).
	register_rest_route( 'dmarts-ads/v1', '/balance/config', array(
		'methods'             => WP_REST_Server::READABLE,
		'permission_callback' => 'dmads_balance_token_ok',
		'callback'            => function ( WP_REST_Request $r ) use ( $wrap ) {
			$res = dmads_balance_script_config( $r->get_param( 'customer_id' ), (string) $r->get_param( 'name' ) );
			if ( ! is_wp_error( $res ) && function_exists( 'dmads_pause_for_script' ) ) {
				$cid = dmads_cid( $r->get_param( 'customer_id' ) );
				dmads_pause_seen( $cid, (int) $r->get_param( 'v' ) );
				$res['pausa'] = dmads_pause_for_script( $cid );
			}
			return $wrap( $res );
		},
	) );
	register_rest_route( 'dmarts-ads/v1', '/balance/report', array(
		'methods'             => WP_REST_Server::CREATABLE,
		'permission_callback' => 'dmads_balance_token_ok',
		'callback'            => function ( WP_REST_Request $r ) use ( $wrap ) {
			return $wrap( dmads_balance_script_report( (array) $r->get_json_params() ) );
		},
	) );

	// Tela do painel (administrador logado).
	register_rest_route( 'dmarts-ads/v1', '/balances', array(
		array(
			'methods'             => WP_REST_Server::READABLE,
			'permission_callback' => $admin,
			'callback'            => function () {
				return rest_ensure_response( dmads_balances_view_all() );
			},
		),
		array(
			'methods'             => WP_REST_Server::CREATABLE,
			'permission_callback' => $admin,
			'callback'            => function ( WP_REST_Request $r ) use ( $wrap ) {
				return $wrap( dmads_balance_upsert( (array) $r->get_json_params() ) );
			},
		),
	) );
	register_rest_route( 'dmarts-ads/v1', '/balances/(?P<cid>\d{10})', array(
		'methods'             => WP_REST_Server::DELETABLE,
		'permission_callback' => $admin,
		'callback'            => function ( WP_REST_Request $r ) {
			return rest_ensure_response( dmads_balance_delete( $r['cid'] ) );
		},
	) );
	register_rest_route( 'dmarts-ads/v1', '/balances/(?P<cid>\d{10})/reference', array(
		'methods'             => WP_REST_Server::CREATABLE,
		'permission_callback' => $admin,
		'callback'            => function ( WP_REST_Request $r ) use ( $wrap ) {
			$p = (array) $r->get_json_params();
			return $wrap( dmads_balance_set_reference( $r['cid'], isset( $p['amount'] ) ? $p['amount'] : null, isset( $p['at'] ) ? $p['at'] : '' ) );
		},
	) );
	register_rest_route( 'dmarts-ads/v1', '/balances/(?P<cid>\d{10})/topups', array(
		'methods'             => WP_REST_Server::CREATABLE,
		'permission_callback' => $admin,
		'callback'            => function ( WP_REST_Request $r ) use ( $wrap ) {
			$p = (array) $r->get_json_params();
			return $wrap( dmads_balance_add_topup( $r['cid'], isset( $p['amount'] ) ? $p['amount'] : null, isset( $p['at'] ) ? $p['at'] : '', isset( $p['note'] ) ? $p['note'] : '', isset( $p['method'] ) ? $p['method'] : '' ) );
		},
	) );
	register_rest_route( 'dmarts-ads/v1', '/balances/(?P<cid>\d{10})/topups/(?P<i>\d+)/forma', array(
		'methods'             => WP_REST_Server::CREATABLE,
		'permission_callback' => $admin,
		'callback'            => function ( WP_REST_Request $r ) use ( $wrap ) {
			$p = (array) $r->get_json_params();
			return $wrap( dmads_balance_set_topup_method( $r['cid'], $r['i'], isset( $p['method'] ) ? $p['method'] : '' ) );
		},
	) );
	register_rest_route( 'dmarts-ads/v1', '/balances/(?P<cid>\d{10})/topups/(?P<i>\d+)', array(
		'methods'             => WP_REST_Server::DELETABLE,
		'permission_callback' => $admin,
		'callback'            => function ( WP_REST_Request $r ) use ( $wrap ) {
			return $wrap( dmads_balance_remove_topup( $r['cid'], $r['i'] ) );
		},
	) );
	register_rest_route( 'dmarts-ads/v1', '/whatsapp', array(
		'methods'             => WP_REST_Server::CREATABLE,
		'permission_callback' => $admin,
		'callback'            => function ( WP_REST_Request $r ) use ( $wrap ) {
			return $wrap( dmads_whatsapp_save( (array) $r->get_json_params() ) );
		},
	) );
	register_rest_route( 'dmarts-ads/v1', '/whatsapp/test', array(
		'methods'             => WP_REST_Server::CREATABLE,
		'permission_callback' => $admin,
		'callback'            => function () {
			$res = dmads_whatsapp_send( '✅ Teste do painel DM Arts Ads: os alertas de saldo vão chegar por aqui.' );
			return $res['sent'] ? rest_ensure_response( $res ) : new WP_Error( 'dmads_wa_fail', 'Não foi possível enviar: ' . $res['error'], array( 'status' => 502 ) );
		},
	) );
	register_rest_route( 'dmarts-ads/v1', '/balance-settings', array(
		'methods'             => WP_REST_Server::CREATABLE,
		'permission_callback' => $admin,
		'callback'            => function ( WP_REST_Request $r ) {
			$p = (array) $r->get_json_params();
			$s = dmads_balance_settings();
			if ( isset( $p['email'] ) ) {
				if ( ! is_email( $p['email'] ) ) {
					return new WP_Error( 'dmads_balance_email', 'Informe um e-mail válido.', array( 'status' => 400 ) );
				}
				$s['email'] = sanitize_email( $p['email'] );
			}
			if ( ! empty( $p['regenerate_token'] ) ) {
				$s['token'] = wp_generate_password( 40, false, false );
			}
			update_option( 'dmads_balance_settings', $s, false );
			return rest_ensure_response( array(
				'email'  => $s['email'],
				'script' => dmads_balance_script_code(),
				'bridge' => dmads_balance_bridge_code(),
			) );
		},
	) );
} );

/* ---------------------------------------------------------------------
 * Ability para o agente do relatório diário
 * ------------------------------------------------------------------ */

add_action( 'wp_abilities_api_init', function () {
	if ( ! function_exists( 'wp_register_ability' ) ) {
		return;
	}
	wp_register_ability(
		'dmarts-ads/list-balances',
		array(
			'label'               => 'Listar saldos das contas',
			'description'         => 'Lista o saldo de cada conta pré-paga (source google = lido no Google Ads; estimado = saldo informado + recargas − custo), o mínimo configurado, o gasto médio por dia, quantos dias ainda dura, a hora da última leitura e o status (OK, Abaixo do mínimo, Zerado, Informe o saldo, Desligado).',
			'category'            => 'dmarts-ads',
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => array(
					'confirm' => array(
						'type'        => 'boolean',
						'description' => 'Opcional. Pode ficar vazio.',
					),
				),
				'additionalProperties' => false,
				'default'              => array(),
			),
			'execute_callback'    => function () {
				$list = array_map( function ( $v ) {
					unset( $v['topups'], $v['email'] );
					return $v;
				}, dmads_balances_view_all() );
				return array( 'balances' => $list );
			},
			'permission_callback' => function () {
				return current_user_can( DMADS_CAP );
			},
			'meta'                => array(
				'show_in_rest' => true,
				'mcp'          => array( 'public' => true ),
				'annotations'  => array( 'readonly' => true, 'destructive' => false, 'idempotent' => true ),
			),
		)
	);

	wp_register_ability(
		'dmarts-ads/set-balance-google',
		array(
			'label'               => 'Sincronizar saldo lido no Google Ads',
			'description'         => 'Grava o saldo real lido de fora (via GIO Brain ou equivalente): o painel passa a mostrar source "google" para a conta e calcula o saldo como limite − servido. Use quando o script v3 do Google Ads não roda nessa conta. Parâmetros: cid (10 dígitos sem traço), limite (número em R$), gasto (número em R$), tz (opcional, IANA; padrão America/Sao_Paulo), creditos (opcional, lista de {id, valor, em (AAAA-MM-DD HH:MM)} — recargas detectadas no Google Ads que viram topups automáticas).',
			'category'            => 'dmarts-ads',
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => array(
					'cid'      => array( 'type' => 'string', 'pattern' => '^\\d{10}$' ),
					'limite'   => array( 'type' => 'number' ),
					'gasto'    => array( 'type' => 'number' ),
					'tz'       => array( 'type' => 'string' ),
					'creditos' => array(
						'type'  => 'array',
						'items' => array(
							'type'       => 'object',
							'properties' => array(
								'id'    => array( 'type' => 'string' ),
								'valor' => array( 'type' => 'number' ),
								'em'    => array( 'type' => 'string' ),
							),
						),
					),
				),
				'required'             => array( 'cid', 'limite', 'gasto' ),
				'additionalProperties' => false,
			),
			'execute_callback'    => function ( $input ) {
				$input = (array) $input;
				$cid   = dmads_cid( isset( $input['cid'] ) ? (string) $input['cid'] : '' );
				$acc   = dmads_balance_get( $cid );
				if ( ! $acc ) {
					return new WP_Error( 'dmads_balance_not_found', 'Conta não encontrada.', array( 'status' => 404 ) );
				}
				$g = array(
					'limite'   => $input['limite'],
					'gasto'    => $input['gasto'],
					'tz'       => isset( $input['tz'] ) && '' !== $input['tz'] ? (string) $input['tz'] : 'America/Sao_Paulo',
					'creditos' => isset( $input['creditos'] ) ? (array) $input['creditos'] : array(),
				);
				list( $acc, $new_topups ) = dmads_balance_apply_google( $acc, $g );
				$view = dmads_balance_view( dmads_balance_put( $acc ) );
				unset( $view['topups'], $view['email'] );
				return array(
					'balance'     => $view,
					'new_topups'  => $new_topups,
					'source'      => $view['source'],
				);
			},
			'permission_callback' => function () {
				return current_user_can( DMADS_CAP );
			},
			'meta'                => array(
				'show_in_rest' => true,
				'mcp'          => array( 'public' => true ),
				'annotations'  => array( 'readonly' => false, 'destructive' => false, 'idempotent' => false ),
			),
		)
	);

	wp_register_ability(
		'dmarts-ads/set-gio-connected',
		array(
			'label'               => 'Marcar conta como conectada à GIO',
			'description'         => 'Liga ou desliga a flag gio_connected. Quando true, a tela Saldos mostra o badge "GIO" na linha da conta e a rotina horária do agente a sincroniza pela GIO Brain. Parâmetros: cid (10 dígitos), connected (boolean).',
			'category'            => 'dmarts-ads',
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => array(
					'cid'       => array( 'type' => 'string', 'pattern' => '^\\d{10}$' ),
					'connected' => array( 'type' => 'boolean' ),
				),
				'required'             => array( 'cid', 'connected' ),
				'additionalProperties' => false,
			),
			'execute_callback'    => function ( $input ) {
				$input = (array) $input;
				$cid   = dmads_cid( isset( $input['cid'] ) ? (string) $input['cid'] : '' );
				$acc   = dmads_balance_get( $cid );
				if ( ! $acc ) {
					return new WP_Error( 'dmads_balance_not_found', 'Conta não encontrada.', array( 'status' => 404 ) );
				}
				$acc['gio_connected'] = ! empty( $input['connected'] );
				$view = dmads_balance_view( dmads_balance_put( $acc ) );
				unset( $view['topups'], $view['email'] );
				return array( 'balance' => $view );
			},
			'permission_callback' => function () {
				return current_user_can( DMADS_CAP );
			},
			'meta'                => array(
				'show_in_rest' => true,
				'mcp'          => array( 'public' => true ),
				'annotations'  => array( 'readonly' => false, 'destructive' => false, 'idempotent' => true ),
			),
		)
	);

	wp_register_ability(
		'dmarts-ads/add-balance-topup',
		array(
			'label'               => 'Registrar recarga de saldo',
			'description'         => 'Registra uma recarga manual (boleto/PIX/cartão) no saldo estimado da conta. Dispara o hook dmads_balance_topup, que grava um evento no histórico com source "recarga". Use quando o usuário informar um depósito que o script ou a GIO ainda não detectou. Parâmetros: cid (10 dígitos), amount (número em R$), at (opcional, AAAA-MM-DD HH:MM; padrão agora), note (opcional, ex.: "PIX", "Cartão", "Boleto").',
			'category'            => 'dmarts-ads',
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => array(
					'cid'    => array( 'type' => 'string', 'pattern' => '^\\d{10}$' ),
					'amount' => array( 'type' => 'number' ),
					'at'     => array( 'type' => 'string' ),
					'note'   => array( 'type' => 'string' ),
				),
				'required'             => array( 'cid', 'amount' ),
				'additionalProperties' => false,
			),
			'execute_callback'    => function ( $input ) {
				$input = (array) $input;
				$cid   = dmads_cid( isset( $input['cid'] ) ? (string) $input['cid'] : '' );
				$amt   = isset( $input['amount'] ) ? $input['amount'] : null;
				$at    = isset( $input['at'] ) ? (string) $input['at'] : '';
				$note  = isset( $input['note'] ) ? (string) $input['note'] : '';
				$res   = dmads_balance_add_topup( $cid, $amt, $at, $note );
				if ( is_wp_error( $res ) ) {
					return $res;
				}
				unset( $res['topups'], $res['email'] );
				return array( 'balance' => $res );
			},
			'permission_callback' => function () {
				return current_user_can( DMADS_CAP );
			},
			'meta'                => array(
				'show_in_rest' => true,
				'mcp'          => array( 'public' => true ),
				'annotations'  => array( 'readonly' => false, 'destructive' => false, 'idempotent' => false ),
			),
		)
	);
} );
