<?php
/**
 * Porta de leitura para IAs (GPT, Gemini…): consultas só de leitura, com chave própria por IA.
 *
 * Regras:
 * - A chave só lê. Nenhuma rota aqui altera dados.
 * - Nada de dado pessoal: sem nome, telefone, endereço, bairro de cliente, atendente, gclid ou código de clique.
 *   Só números por conta, campanha, grupo, termo e canal.
 * - O painel guarda só o hash da chave; a chave aparece uma vez, na hora em que é gerada.
 *
 * @package DMArtsAds
 */

defined( 'ABSPATH' ) || exit;

const DMADS_IA_LIMITE_HORA = 300; // consultas por hora, por chave

/* ---------------------------------------------------------------------
 * Chaves
 * ------------------------------------------------------------------ */

function dmads_ia_keys_raw() {
	$v = get_option( 'dmads_ia_keys', array() );
	return is_array( $v ) ? $v : array();
}

/** Lista para a tela (nunca devolve a chave nem o hash). */
function dmads_ia_keys_view() {
	$out = array();
	foreach ( dmads_ia_keys_raw() as $id => $k ) {
		$out[] = array(
			'id'         => (string) $id,
			'name'       => (string) $k['name'],
			'hint'       => (string) $k['hint'],
			'created_at' => (string) $k['created_at'],
			'last_used'  => isset( $k['last_used'] ) ? (string) $k['last_used'] : '',
			'uses'       => isset( $k['uses'] ) ? (int) $k['uses'] : 0,
			'active'     => ! empty( $k['active'] ),
		);
	}
	usort( $out, function ( $a, $b ) {
		return strcmp( $b['created_at'], $a['created_at'] );
	} );
	return $out;
}

/** Cria uma chave nova. A chave aparece só nesta resposta. */
function dmads_ia_key_create( $name ) {
	$name = sanitize_text_field( (string) $name );
	if ( '' === $name ) {
		return new WP_Error( 'dmads_ia_nome', 'Dê um nome para a chave (ex.: GPT ou Gemini).', array( 'status' => 400 ) );
	}
	$all = dmads_ia_keys_raw();
	if ( count( $all ) >= 20 ) {
		return new WP_Error( 'dmads_ia_max', 'Limite de 20 chaves. Apague uma revogada antes.', array( 'status' => 400 ) );
	}
	$key        = 'dmia_' . wp_generate_password( 40, false, false );
	$id         = substr( md5( $key . microtime() ), 0, 10 );
	$all[ $id ] = array(
		'name'       => mb_substr( $name, 0, 40 ),
		'hash'       => hash( 'sha256', $key ),
		'hint'       => substr( $key, -4 ),
		'created_at' => gmdate( 'Y-m-d H:i:s' ),
		'created_by' => wp_get_current_user()->user_login,
		'active'     => true,
		'uses'       => 0,
	);
	update_option( 'dmads_ia_keys', $all, false );
	return array( 'key' => $key, 'keys' => dmads_ia_keys_view() );
}

/** Liga, desliga ou apaga uma chave. */
function dmads_ia_key_update( $id, $action ) {
	$all = dmads_ia_keys_raw();
	if ( ! isset( $all[ $id ] ) ) {
		return new WP_Error( 'dmads_ia_id', 'Chave não encontrada.', array( 'status' => 404 ) );
	}
	if ( 'apagar' === $action ) {
		unset( $all[ $id ] );
	} elseif ( in_array( $action, array( 'ligar', 'desligar' ), true ) ) {
		$all[ $id ]['active'] = 'ligar' === $action;
	} else {
		return new WP_Error( 'dmads_ia_acao', 'Ação inválida.', array( 'status' => 400 ) );
	}
	update_option( 'dmads_ia_keys', $all, false );
	return dmads_ia_keys_view();
}

/** Confere a chave do pedido. @return string|WP_Error id da chave */
function dmads_ia_auth( WP_REST_Request $req ) {
	$key = trim( (string) $req->get_header( 'x_dmads_ia' ) );
	if ( '' === $key ) {
		$auth = (string) $req->get_header( 'authorization' );
		// Alguns servidores (Apache/CGI) escondem o Authorization do WordPress e deixam só nestas variáveis.
		foreach ( array( 'HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION' ) as $sv ) {
			if ( '' === $auth && ! empty( $_SERVER[ $sv ] ) ) {
				$auth = sanitize_text_field( wp_unslash( $_SERVER[ $sv ] ) );
			}
		}
		if ( preg_match( '/^Bearer\s+(\S+)$/i', $auth, $m ) ) {
			$key = $m[1];
		}
	}
	if ( strlen( $key ) < 20 ) {
		return new WP_Error( 'dmads_ia_chave', 'Envie a chave da IA no cabeçalho X-DMADS-IA ou em Authorization: Bearer.', array( 'status' => 401 ) );
	}
	$h   = hash( 'sha256', $key );
	$all = dmads_ia_keys_raw();
	foreach ( $all as $id => $k ) {
		if ( hash_equals( (string) $k['hash'], $h ) ) {
			if ( empty( $k['active'] ) ) {
				return new WP_Error( 'dmads_ia_off', 'Esta chave está desligada no painel.', array( 'status' => 403 ) );
			}
			$bucket = 'dmads_ia_rate_' . $id . '_' . gmdate( 'YmdH' );
			$n      = (int) get_transient( $bucket );
			if ( $n >= DMADS_IA_LIMITE_HORA ) {
				return new WP_Error( 'dmads_ia_limite', 'Limite de consultas por hora atingido. Tente na próxima hora.', array( 'status' => 429 ) );
			}
			set_transient( $bucket, $n + 1, HOUR_IN_SECONDS + 60 );
			// Grava o último uso no máximo a cada 5 minutos.
			$now = gmdate( 'Y-m-d H:i:s' );
			if ( empty( $k['last_used'] ) || strtotime( $now ) - strtotime( $k['last_used'] ) > 300 ) {
				$all[ $id ]['last_used'] = $now;
				$all[ $id ]['uses']      = (int) ( isset( $k['uses'] ) ? $k['uses'] : 0 ) + 1;
				update_option( 'dmads_ia_keys', $all, false );
			}
			return (string) $id;
		}
	}
	return new WP_Error( 'dmads_ia_chave', 'Chave inválida.', array( 'status' => 401 ) );
}

/* ---------------------------------------------------------------------
 * Ajudantes
 * ------------------------------------------------------------------ */

/** Contas conhecidas: cid => nome (relatório mais recente, saldos e Visitas). */
function dmads_ia_accounts() {
	$out = array();
	$rep = dmads_get_report( '' );
	if ( $rep && ! empty( $rep['clients'] ) ) {
		foreach ( $rep['clients'] as $c ) {
			$cid = dmads_cid( isset( $c['account'] ) ? $c['account'] : '' );
			if ( 10 === strlen( $cid ) ) {
				$out[ $cid ] = (string) $c['name'];
			}
		}
	}
	foreach ( dmads_balances_all() as $b ) {
		if ( ! empty( $b['cid'] ) && ! isset( $out[ $b['cid'] ] ) ) {
			$out[ $b['cid'] ] = (string) $b['name'];
		}
	}
	foreach ( dmads_visit_clients_raw() as $cid => $r ) {
		if ( ! isset( $out[ $cid ] ) && ! empty( $r['client'] ) ) {
			$out[ (string) $cid ] = (string) $r['client'];
		}
	}
	return $out;
}

/** Acha a conta pelo número (com ou sem traços) ou por parte do nome. @return string|WP_Error cid */
function dmads_ia_find_account( $q ) {
	$q   = trim( (string) $q );
	$all = dmads_ia_accounts();
	$cid = dmads_cid( $q );
	if ( 10 === strlen( $cid ) && isset( $all[ $cid ] ) ) {
		return $cid;
	}
	$norm = function ( $s ) {
		$s = remove_accents( mb_strtolower( (string) $s ) );
		return trim( preg_replace( '/[^a-z0-9]+/', ' ', $s ) );
	};
	$n    = $norm( $q );
	$hits = array();
	if ( '' !== $n ) {
		foreach ( $all as $c => $name ) {
			if ( $norm( $name ) === $n ) {
				return (string) $c;
			}
			if ( false !== strpos( $norm( $name ), $n ) ) {
				$hits[] = (string) $c;
			}
		}
	}
	if ( 1 === count( $hits ) ) {
		return $hits[0];
	}
	$names = implode( ', ', array_values( $all ) );
	return new WP_Error( 'dmads_ia_conta', ( $hits ? 'Mais de uma conta com esse nome. ' : 'Conta não encontrada. ' ) . 'Contas: ' . $names . '.', array( 'status' => 404 ) );
}

/** Período de/ate (AAAA-MM-DD). Padrão: últimos 30 dias até hoje. */
function dmads_ia_period( WP_REST_Request $req, $days = 30 ) {
	$today = wp_date( 'Y-m-d' );
	$to    = (string) $req->get_param( 'ate' );
	$from  = (string) $req->get_param( 'de' );
	if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $to ) ) {
		$to = $today;
	}
	if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $from ) ) {
		$from = wp_date( 'Y-m-d', strtotime( $to . ' 12:00 ' . wp_timezone_string() ) - ( $days - 1 ) * DAY_IN_SECONDS );
	}
	if ( $from > $to ) {
		return new WP_Error( 'dmads_ia_periodo', '"de" precisa ser antes de "ate".', array( 'status' => 400 ) );
	}
	if ( ( strtotime( $to ) - strtotime( $from ) ) / DAY_IN_SECONDS > 400 ) {
		return new WP_Error( 'dmads_ia_periodo', 'Período máximo: 400 dias.', array( 'status' => 400 ) );
	}
	return array( $from, $to );
}

/** Data local (AAAA-MM-DD) de um horário UTC do banco. */
function dmads_ia_day( $utc ) {
	return $utc ? get_date_from_gmt( $utc, 'Y-m-d' ) : '';
}

function dmads_ia_in( $utc, $p ) {
	$d = dmads_ia_day( $utc );
	return '' !== $d && $d >= $p[0] && $d <= $p[1];
}

function dmads_ia_median( $list ) {
	$a = array_values( array_filter( $list, function ( $x ) {
		return null !== $x;
	} ) );
	if ( ! $a ) {
		return null;
	}
	sort( $a );
	$m = (int) floor( count( $a ) / 2 );
	return count( $a ) % 2 ? $a[ $m ] : ( $a[ $m - 1 ] + $a[ $m ] ) / 2;
}

function dmads_ia_div( $a, $b, $dec = 2 ) {
	return $b ? round( $a / $b, $dec ) : null;
}

/** Custo e conversões do Google Ads por dia, no período (do relatório diário). */
function dmads_ia_google( $cid, $p ) {
	$cost  = 0.0;
	$conv  = 0.0;
	$days  = 0;
	$costs = dmads_visit_daily_costs();
	foreach ( isset( $costs[ $cid ] ) ? $costs[ $cid ] : array() as $d => $v ) {
		if ( $d >= $p[0] && $d <= $p[1] ) {
			$cost += (float) $v;
			$days++;
		}
	}
	foreach ( dmads_ia_daily_conversions( $cid ) as $d => $v ) {
		if ( $d >= $p[0] && $d <= $p[1] ) {
			$conv += (float) $v;
		}
	}
	return array(
		'custo'            => $days ? round( $cost, 2 ) : null,
		'conversoes'       => $days ? round( $conv, 1 ) : null,
		'custo_por_conversao' => $days ? dmads_ia_div( $cost, $conv ) : null,
		'dias_com_dados'   => $days,
	);
}

/** Conversões do Google Ads por dia (mesma regra do custo: o relatório mais novo vale). */
function dmads_ia_daily_conversions( $cid ) {
	static $cache = null;
	if ( null === $cache ) {
		$cache = array();
		foreach ( array_reverse( dmads_list_reports( 365 ) ) as $item ) {
			$r = dmads_get_report( $item['date'] );
			if ( ! $r || empty( $r['clients'] ) ) {
				continue;
			}
			foreach ( $r['clients'] as $c ) {
				$id = dmads_cid( isset( $c['account'] ) ? $c['account'] : '' );
				foreach ( (array) ( isset( $c['daily'] ) ? $c['daily'] : array() ) as $d ) {
					if ( $id && ! empty( $d['date'] ) && isset( $d['conversions'] ) ) {
						$cache[ $id ][ (string) $d['date'] ] = (float) $d['conversions'];
					}
				}
			}
		}
	}
	return isset( $cache[ $cid ] ) ? $cache[ $cid ] : array();
}

/** Linhas de visitas sem dado pessoal (só o que a análise usa). */
function dmads_ia_rows( $p, $cid ) {
	$rows = dmads_visits_query( $p[0], $p[1], $cid, false );
	if ( is_wp_error( $rows ) ) {
		return $rows;
	}
	$out = array();
	foreach ( $rows as $r ) {
		$c   = $r['click_at'] ? strtotime( $r['click_at'] . ' UTC' ) : null;
		$s   = $r['scheduled_at'] ? strtotime( $r['scheduled_at'] . ' UTC' ) : null;
		$m   = $r['first_msg_at'] ? strtotime( $r['first_msg_at'] . ' UTC' ) : null;
		$f   = $r['first_reply_at'] ? strtotime( $r['first_reply_at'] . ' UTC' ) : null;
		$out[] = array(
			'cid'       => $r['cid'],
			'stage'     => $r['stage'],
			'channel'   => $r['channel'],
			'campaign'  => $r['campaign'],
			'adgroup'   => $r['adgroup'],
			'keyword'   => $r['keyword'],
			'click_at'  => $r['click_at'],
			'msg_at'    => $r['first_msg_at'],
			'sched_at'  => $r['scheduled_at'],
			'done_at'   => $r['done_at'],
			'paid_at'   => $r['paid_at'],
			'value'     => $r['value_total'],
			'service'   => $r['value_service'],
			'gads'      => $r['gads_status'],
			'tracked'   => '' !== (string) $r['gclid'] || 'sem_clique' !== $r['stage'] && ( '' !== (string) $r['campaign'] || '' !== (string) $r['keyword'] ),
			'resp1'     => ( $m && $f && $f >= $m ) ? $f - $m : null,
			'to_sched'  => ( $c && $s && $s >= $c ) ? $s - $c : null,
		);
	}
	return $out;
}

/** Funil de visitas do período (mesmas regras da tela Visitas). */
function dmads_ia_funnel( $rows, $p ) {
	$M = array( 'cliques' => 0, 'conversas' => 0, 'agendadas' => 0, 'agendadas_sem_clique' => 0, 'sem_retorno' => 0, 'concluidas' => 0, 'nao_realizadas' => 0, 'faturamento' => 0.0, 'servico' => 0.0, 'com_valor' => 0, 'enviadas_google' => 0 );
	$resp = array();
	$to   = array();
	foreach ( $rows as $r ) {
		$done  = in_array( $r['stage'], array( 'concluida', 'atualizada' ), true );
		$open  = in_array( $r['stage'], array( 'agendada', 'sem_clique' ), true );
		if ( dmads_ia_in( $r['click_at'], $p ) ) {
			$M['cliques']++;
		}
		if ( dmads_ia_in( $r['msg_at'], $p ) ) {
			$M['conversas']++;
			$resp[] = $r['resp1'];
		}
		if ( $r['sched_at'] && dmads_ia_in( $r['sched_at'], $p ) ) {
			$M['agendadas']++;
			if ( ! $r['tracked'] ) { // origem no anúncio desconhecida (sem código de clique)
				$M['agendadas_sem_clique']++;
			}
			if ( $open ) {
				$M['sem_retorno']++;
			}
			if ( 'enviada' === $r['gads'] ) {
				$M['enviadas_google']++;
			}
			$to[] = $r['to_sched'];
		}
		if ( $done && dmads_ia_in( $r['done_at'], $p ) ) {
			$M['concluidas']++;
		}
		if ( 'nao_realizada' === $r['stage'] && dmads_ia_in( $r['done_at'], $p ) ) {
			$M['nao_realizadas']++;
		}
		if ( $done && null !== $r['value'] && dmads_ia_in( $r['paid_at'] ? $r['paid_at'] : $r['done_at'], $p ) ) {
			$M['faturamento'] += (float) $r['value'];
			$M['servico']     += (float) $r['service'];
			$M['com_valor']++;
		}
	}
	$M['faturamento']                 = round( $M['faturamento'], 2 );
	$M['servico']                     = round( $M['servico'], 2 );
	$M['ticket_medio']                = dmads_ia_div( $M['faturamento'], $M['com_valor'] );
	$M['comparecimento_pct']          = dmads_ia_div( 100 * $M['concluidas'], $M['concluidas'] + $M['nao_realizadas'], 1 );
	$M['primeira_resposta_mediana_seg'] = dmads_ia_median( $resp );
	$M['clique_ate_agendar_mediana_seg'] = dmads_ia_median( $to );
	return $M;
}

/** Bloco do cliente no relatório diário mais recente. */
function dmads_ia_report_client( $cid ) {
	$rep = dmads_get_report( '' );
	if ( ! $rep || empty( $rep['clients'] ) ) {
		return null;
	}
	foreach ( $rep['clients'] as $c ) {
		if ( dmads_cid( isset( $c['account'] ) ? $c['account'] : '' ) !== $cid ) {
			continue;
		}
		$name   = (string) $c['name'];
		$short  = preg_replace( '/^(Aquecedores|Assistência|Assistencia)\s+/iu', '', $name ); // "Aquecedores Fijitech" → "Fijitech"
		$alerts = array();
		foreach ( (array) ( isset( $rep['alerts'] ) ? $rep['alerts'] : array() ) as $al ) {
			$txt = (string) ( isset( $al['title'] ) ? $al['title'] : '' ) . ' ' . (string) ( isset( $al['body'] ) ? $al['body'] : '' );
			if ( isset( $al['client'] ) ? (string) $al['client'] === $name : ( false !== mb_stripos( $txt, $name ) || ( '' !== $short && false !== mb_stripos( $txt, $short ) ) ) ) {
				$alerts[] = array_intersect_key( (array) $al, array_flip( array( 'level', 'title', 'body' ) ) );
			}
		}
		$sug = array();
		foreach ( (array) ( isset( $c['suggestions'] ) ? $c['suggestions'] : array() ) as $s ) {
			$sug[] = array_intersect_key( (array) $s, array_flip( array( 'priority', 'title', 'body' ) ) );
		}
		return array(
			'data'       => (string) $rep['date'],
			'periodo'    => isset( $rep['period'] ) ? $rep['period'] : null,
			'status'     => isset( $c['status'] ) ? $c['status'] : null,
			'resumo'     => isset( $c['lead'] ) ? (string) $c['lead'] : '',
			'totais'     => isset( $c['totals'] ) ? $c['totals'] : null,
			'campanhas'  => isset( $c['campaigns'] ) ? array_values( (array) $c['campaigns'] ) : array(),
			'sugestoes'  => $sug,
			'alertas'    => $alerts,
		);
	}
	return null;
}

/** Perfil do cliente (ramo, área, metas), sem o contato pessoal. */
function dmads_ia_profile( $name ) {
	if ( ! function_exists( 'dmads_profile_get' ) || '' === $name ) {
		return null;
	}
	$p = dmads_profile_get( $name );
	unset( $p['fields']['contato'] );
	$f = array_filter( (array) $p['fields'], function ( $v ) {
		return '' !== $v && null !== $v;
	} );
	return array(
		'campos'     => (object) $f,
		'campanhas'  => $p['campaigns'],
		'atualizado' => $p['updated_at'],
	);
}

function dmads_ia_balance( $cid ) {
	foreach ( dmads_balances_view_all() as $b ) {
		if ( $b['cid'] === $cid ) {
			return array(
				'status'        => $b['status']['label'],
				'saldo_estimado' => $b['estimated'],
				'gasto_medio_dia' => $b['avg_daily'],
				'dias_restantes' => $b['days_left'],
				'lido_em'       => $b['checked_at'],
			);
		}
	}
	return null;
}

/* ---------------------------------------------------------------------
 * Consultas
 * ------------------------------------------------------------------ */

function dmads_ia_contas() {
	$rep = dmads_get_report( '' );
	$st  = array();
	if ( $rep && ! empty( $rep['clients'] ) ) {
		foreach ( $rep['clients'] as $c ) {
			$st[ dmads_cid( isset( $c['account'] ) ? $c['account'] : '' ) ] = isset( $c['status'] ) ? $c['status'] : null;
		}
	}
	$vis = dmads_visit_clients_raw();
	$out = array();
	foreach ( dmads_ia_accounts() as $cid => $name ) {
		$out[] = array(
			'conta'             => dmads_cid_display( $cid ),
			'cliente'           => $name,
			'status_relatorio'  => isset( $st[ $cid ] ) ? $st[ $cid ] : null,
			'saldo'             => dmads_ia_balance( $cid ),
			'pausa'             => function_exists( 'dmads_pause_state' ) ? dmads_pause_state( $cid )['label'] : 'Ativa',
			'visitas_conectadas' => isset( $vis[ $cid ] ) && ! empty( $vis[ $cid ]['key_hash'] ),
		);
	}
	return array(
		'hoje'              => wp_date( 'Y-m-d' ),
		'relatorio_mais_recente' => $rep ? (string) $rep['date'] : null,
		'contas'            => $out,
	);
}

function dmads_ia_resumo( $cid, $p ) {
	$all  = dmads_ia_accounts();
	$name = isset( $all[ $cid ] ) ? $all[ $cid ] : '';
	$rows = dmads_ia_rows( $p, $cid );
	if ( is_wp_error( $rows ) ) {
		return $rows;
	}
	$g = dmads_ia_google( $cid, $p );
	$v = dmads_ia_funnel( $rows, $p );
	$ok_valor = $v['com_valor'] >= 5; // abaixo disso custo por serviço e ROAS enganam
	return array(
		'conta'     => dmads_cid_display( $cid ),
		'cliente'   => $name,
		'periodo'   => array( 'de' => $p[0], 'ate' => $p[1] ),
		'google_ads' => $g,
		'visitas'   => $v,
		'custo_por' => array(
			'agendada'          => null !== $g['custo'] ? dmads_ia_div( $g['custo'], $v['agendadas'] ) : null,
			'servico_realizado' => null !== $g['custo'] && $ok_valor ? dmads_ia_div( $g['custo'], $v['concluidas'] ) : null,
			'roas'              => null !== $g['custo'] && $ok_valor ? dmads_ia_div( $v['faturamento'], $g['custo'] ) : null,
			'obs'               => $ok_valor ? '' : 'Custo por serviço e ROAS só aparecem com 5 ou mais visitas com valor informado.',
		),
		'saldo'     => dmads_ia_balance( $cid ),
		'pausa'     => function_exists( 'dmads_pause_state' ) ? dmads_pause_state( $cid )['label'] : 'Ativa',
		'perfil'    => dmads_ia_profile( $name ),
		'relatorio_diario' => dmads_ia_report_client( $cid ),
	);
}

function dmads_ia_ranking( $cid, $p, $nivel ) {
	$cols = array( 'campanha' => 'campaign', 'grupo' => 'adgroup', 'termo' => 'keyword', 'canal' => 'channel' );
	if ( ! isset( $cols[ $nivel ] ) ) {
		return new WP_Error( 'dmads_ia_nivel', 'Use nivel = campanha, grupo, termo ou canal.', array( 'status' => 400 ) );
	}
	$rows = dmads_ia_rows( $p, $cid );
	if ( is_wp_error( $rows ) ) {
		return $rows;
	}
	$groups = array();
	foreach ( $rows as $r ) {
		$k = '' !== (string) $r[ $cols[ $nivel ] ] ? (string) $r[ $cols[ $nivel ] ] : '(sem ' . $nivel . ')';
		$groups[ $k ][] = $r;
	}
	$custos = array();
	if ( 'campanha' === $nivel ) {
		$rc = dmads_ia_report_client( $cid );
		foreach ( $rc ? $rc['campanhas'] : array() as $c ) {
			$custos[ (string) ( isset( $c['name'] ) ? $c['name'] : '' ) ] = isset( $c['current'] ) ? $c['current'] : null;
		}
	}
	$out = array();
	foreach ( $groups as $k => $list ) {
		$f    = dmads_ia_funnel( $list, $p );
		$item = array(
			'nome'           => $k,
			'cliques'        => $f['cliques'],
			'conversas'      => $f['conversas'],
			'agendadas'      => $f['agendadas'],
			'concluidas'     => $f['concluidas'],
			'nao_realizadas' => $f['nao_realizadas'],
			'faturamento'    => $f['faturamento'],
			'ticket_medio'   => $f['ticket_medio'],
			'taxa_clique_agendada_pct' => dmads_ia_div( 100 * $f['agendadas'], $f['cliques'], 1 ),
			'primeira_resposta_mediana_seg' => $f['primeira_resposta_mediana_seg'],
		);
		if ( 'campanha' === $nivel ) {
			$item['google_ads_ultimo_relatorio'] = isset( $custos[ $k ] ) ? $custos[ $k ] : null;
		}
		$out[] = $item;
	}
	usort( $out, function ( $a, $b ) {
		return array( $b['faturamento'], $b['agendadas'], $b['cliques'] ) <=> array( $a['faturamento'], $a['agendadas'], $a['cliques'] );
	} );
	return array(
		'conta'   => dmads_cid_display( $cid ),
		'periodo' => array( 'de' => $p[0], 'ate' => $p[1] ),
		'nivel'   => $nivel,
		'obs'     => 'Números do rastreamento de visitas (cliques que chegaram ao site/WhatsApp). Custo por grupo e termo ainda não existe no painel; por campanha, "google_ads_ultimo_relatorio" traz o período do último relatório diário.',
		'itens'   => array_slice( $out, 0, 200 ),
	);
}

function dmads_ia_semanas( $cid, $n ) {
	$n     = max( 2, min( 52, (int) $n ) );
	$today = wp_date( 'Y-m-d' );
	$tz    = wp_timezone_string();
	$dow   = (int) wp_date( 'N' ); // 1 = segunda
	$start = wp_date( 'Y-m-d', strtotime( $today . ' 12:00 ' . $tz ) - ( $dow - 1 + 7 * ( $n - 1 ) ) * DAY_IN_SECONDS );
	$rows  = dmads_ia_rows( array( $start, $today ), $cid );
	if ( is_wp_error( $rows ) ) {
		return $rows;
	}
	$out = array();
	for ( $i = 0; $i < $n; $i++ ) {
		$a = wp_date( 'Y-m-d', strtotime( $start . ' 12:00 ' . $tz ) + 7 * $i * DAY_IN_SECONDS );
		$b = wp_date( 'Y-m-d', strtotime( $a . ' 12:00 ' . $tz ) + 6 * DAY_IN_SECONDS );
		$b = $b > $today ? $today : $b;
		$p = array( $a, $b );
		$g = dmads_ia_google( $cid, $p );
		$f = dmads_ia_funnel( $rows, $p );
		$out[] = array(
			'semana'       => $a . ' a ' . $b,
			'custo'        => $g['custo'],
			'conversoes_google' => $g['conversoes'],
			'cliques_rastreados' => $f['cliques'],
			'conversas'    => $f['conversas'],
			'agendadas'    => $f['agendadas'],
			'concluidas'   => $f['concluidas'],
			'faturamento'  => $f['faturamento'],
			'custo_por_agendada' => null !== $g['custo'] ? dmads_ia_div( $g['custo'], $f['agendadas'] ) : null,
		);
	}
	return array( 'conta' => dmads_cid_display( $cid ), 'semanas' => $out );
}

function dmads_ia_historico( $cid, $since ) {
	$all  = dmads_ia_accounts();
	$args = array( 'since' => $since, 'limit' => 300 );
	$list = array_merge(
		dmads_events_list( $args + array( 'cid' => $cid ) ),
		isset( $all[ $cid ] ) ? dmads_events_list( $args + array( 'client' => $all[ $cid ] ) ) : array()
	);
	$seen = array();
	$out  = array();
	foreach ( $list as $e ) {
		if ( isset( $seen[ $e['id'] ] ) || 'retrato' === $e['source'] ) {
			continue;
		}
		$seen[ $e['id'] ] = 1;
		$out[]            = array(
			'quando'     => $e['at'],
			'tipo'       => $e['type'],
			'origem'     => $e['source'],
			'titulo'     => $e['title'],
			'descricao'  => mb_substr( wp_strip_all_tags( $e['description'] ), 0, 600 ),
			'esperado'   => $e['expected'],
			'efeito'     => $e['effect'],
			'importante' => $e['important'],
		);
	}
	usort( $out, function ( $a, $b ) {
		return strcmp( $b['quando'], $a['quando'] );
	} );
	return array( 'conta' => dmads_cid_display( $cid ), 'desde' => $since, 'eventos' => array_slice( $out, 0, 200 ) );
}

/* ---------------------------------------------------------------------
 * Esquema OpenAPI (para o GPT personalizado importar)
 * ------------------------------------------------------------------ */

function dmads_ia_openapi() {
	$conta = array( 'name' => 'conta', 'in' => 'query', 'required' => true, 'description' => 'Número da conta (000-000-0000) ou parte do nome do cliente, ex.: Fijitech.', 'schema' => array( 'type' => 'string' ) );
	$de    = array( 'name' => 'de', 'in' => 'query', 'required' => false, 'description' => 'Início do período, AAAA-MM-DD. Padrão: 30 dias atrás.', 'schema' => array( 'type' => 'string', 'format' => 'date' ) );
	$ate   = array( 'name' => 'ate', 'in' => 'query', 'required' => false, 'description' => 'Fim do período, AAAA-MM-DD. Padrão: hoje.', 'schema' => array( 'type' => 'string', 'format' => 'date' ) );
	$ok    = array( '200' => array( 'description' => 'OK', 'content' => array( 'application/json' => array( 'schema' => array( 'type' => 'object', 'additionalProperties' => true ) ) ) ) );
	$op    = function ( $id, $summary, $params ) use ( $ok ) {
		return array( 'get' => array( 'operationId' => $id, 'summary' => $summary, 'parameters' => $params, 'responses' => $ok ) );
	};
	return array(
		'openapi'    => '3.1.0',
		'info'       => array( 'title' => 'DM Arts Ads — leitura para IA', 'version' => DMADS_VERSION, 'description' => 'Dados das contas de Google Ads e das visitas geradas, só leitura e sem dados pessoais.' ),
		'servers'    => array( array( 'url' => untrailingslashit( rest_url( 'dmarts-ads/v1/ia' ) ) ) ),
		'paths'      => array(
			'/contas'    => $op( 'listarContas', 'Lista as contas, com status do relatório diário e saldo. Comece por aqui.', array() ),
			'/resumo'    => $op( 'resumoConta', 'Resumo de uma conta no período: custo e conversões do Google Ads, funil de visitas (cliques, conversas, agendadas, concluídas, faturamento), custo por agendada e por serviço, saldo, perfil do cliente e o último relatório diário com campanhas, sugestões e alertas.', array( $conta, $de, $ate ) ),
			'/ranking'   => $op( 'rankingConta', 'Ranking por campanha, grupo, termo pesquisado ou canal: cliques, conversas, agendadas, concluídas, faturamento e taxa clique→agendada.', array( $conta, array( 'name' => 'nivel', 'in' => 'query', 'required' => true, 'schema' => array( 'type' => 'string', 'enum' => array( 'campanha', 'grupo', 'termo', 'canal' ) ) ), $de, $ate ) ),
			'/semanas'   => $op( 'semanasConta', 'Evolução semana a semana (segunda a domingo): custo, conversões do Google, cliques, agendadas, concluídas, faturamento e custo por agendada.', array( $conta, array( 'name' => 'semanas', 'in' => 'query', 'required' => false, 'description' => 'Quantas semanas (2 a 52). Padrão 12.', 'schema' => array( 'type' => 'integer' ) ) ) ),
			'/historico' => $op( 'historicoConta', 'Alterações e intervenções registradas na conta (o que foi mudado, quando, efeito esperado e medido). Use para relacionar mudanças com resultados.', array( $conta, array( 'name' => 'desde', 'in' => 'query', 'required' => false, 'description' => 'AAAA-MM-DD. Padrão: 90 dias atrás.', 'schema' => array( 'type' => 'string', 'format' => 'date' ) ) ) ),
		),
		'components' => array(
			'schemas'         => (object) array(),
			'securitySchemes' => array( 'chave' => array( 'type' => 'apiKey', 'in' => 'header', 'name' => 'X-DMADS-IA' ) ),
		),
		'security'   => array( array( 'chave' => array() ) ),
	);
}

/* ---------------------------------------------------------------------
 * REST
 * ------------------------------------------------------------------ */

add_action( 'rest_api_init', function () {
	$admin = function () {
		return current_user_can( DMADS_CAP );
	};
	// Rotas da IA: a chave é conferida dentro de cada uma (a IA não tem login no WordPress).
	$ia = function ( $fn ) {
		return function ( WP_REST_Request $req ) use ( $fn ) {
			nocache_headers();
			$id = dmads_ia_auth( $req );
			if ( is_wp_error( $id ) ) {
				return $id;
			}
			$res = $fn( $req );
			return is_wp_error( $res ) ? $res : rest_ensure_response( $res );
		};
	};
	$with_account = function ( $fn ) {
		return function ( WP_REST_Request $req ) use ( $fn ) {
			$cid = dmads_ia_find_account( (string) $req->get_param( 'conta' ) );
			return is_wp_error( $cid ) ? $cid : $fn( $req, $cid );
		};
	};
	$routes = array(
		'contas'    => function () {
			return dmads_ia_contas();
		},
		'resumo'    => $with_account( function ( $req, $cid ) {
			$p = dmads_ia_period( $req );
			return is_wp_error( $p ) ? $p : dmads_ia_resumo( $cid, $p );
		} ),
		'ranking'   => $with_account( function ( $req, $cid ) {
			$p = dmads_ia_period( $req );
			return is_wp_error( $p ) ? $p : dmads_ia_ranking( $cid, $p, sanitize_key( (string) $req->get_param( 'nivel' ) ) );
		} ),
		'semanas'   => $with_account( function ( $req, $cid ) {
			$n = $req->get_param( 'semanas' );
			return dmads_ia_semanas( $cid, $n ? (int) $n : 12 );
		} ),
		'historico' => $with_account( function ( $req, $cid ) {
			$d = (string) $req->get_param( 'desde' );
			return dmads_ia_historico( $cid, preg_match( '/^\d{4}-\d{2}-\d{2}$/', $d ) ? $d : wp_date( 'Y-m-d', time() - 90 * DAY_IN_SECONDS ) );
		} ),
	);
	foreach ( $routes as $path => $fn ) {
		register_rest_route( 'dmarts-ads/v1', '/ia/' . $path, array(
			'methods'             => WP_REST_Server::READABLE,
			'permission_callback' => '__return_true',
			'callback'            => $ia( $fn ),
		) );
	}

	// Esquema para importar no GPT: público, não tem dado nenhum.
	register_rest_route( 'dmarts-ads/v1', '/ia/openapi', array(
		'methods'             => WP_REST_Server::READABLE,
		'permission_callback' => '__return_true',
		'callback'            => function () {
			return rest_ensure_response( dmads_ia_openapi() );
		},
	) );

	// Tela de chaves (só administrador).
	register_rest_route( 'dmarts-ads/v1', '/ia/chaves', array(
		array(
			'methods'             => WP_REST_Server::READABLE,
			'permission_callback' => $admin,
			'callback'            => function () {
				return rest_ensure_response( dmads_ia_keys_view() );
			},
		),
		array(
			'methods'             => WP_REST_Server::CREATABLE,
			'permission_callback' => $admin,
			'callback'            => function ( WP_REST_Request $req ) {
				$p = (array) $req->get_json_params();
				if ( ! empty( $p['id'] ) ) {
					return dmads_ia_key_update( sanitize_key( $p['id'] ), sanitize_key( isset( $p['acao'] ) ? $p['acao'] : '' ) );
				}
				return dmads_ia_key_create( isset( $p['nome'] ) ? $p['nome'] : '' );
			},
		),
	) );
} );

/** Dados que a tela IAs recebe ao abrir. */
function dmads_ia_screen_config() {
	return array(
		'iaKeys'    => dmads_ia_keys_view(),
		'iaBase'    => untrailingslashit( esc_url_raw( rest_url( 'dmarts-ads/v1/ia' ) ) ),
		'iaOpenapi' => esc_url_raw( rest_url( 'dmarts-ads/v1/ia/openapi' ) ),
		'iaLimit'   => DMADS_IA_LIMITE_HORA,
	);
}
