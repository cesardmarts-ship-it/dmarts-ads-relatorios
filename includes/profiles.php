<?php
/**
 * Ficha da conta: contexto fixo de cada cliente (ramo, área atendida, horário, metas, restrições)
 * e notas fixas. O agente lê a ficha antes de analisar; o César edita no painel ou pelo chat.
 *
 * Também registra as abilities para uso no chat do Claude: registrar intervenção e atualizar a ficha.
 *
 * @package DMArtsAds
 */

defined( 'ABSPATH' ) || exit;

/** Campos da ficha: chave => [rótulo, tipo (text|textarea|number), ajuda]. */
function dmads_profile_fields() {
	return array(
		'segmento'     => array( 'Ramo e o que vende', 'text', 'Ex.: assistência técnica de aquecedores a gás' ),
		'servicos'     => array( 'Serviços ou produtos prioritários', 'textarea', 'O que mais interessa vender agora' ),
		'meta'         => array( 'Objetivo das campanhas', 'text', 'Ex.: ligações e WhatsApp' ),
		'area'         => array( 'Área atendida', 'textarea', 'Cidades, bairros ou raio' ),
		'fora_area'    => array( 'Não atende', 'textarea', 'Cidades ou regiões fora da área' ),
		'horario'      => array( 'Horário de atendimento', 'text', 'Ex.: seg a sex 8h–18h, sáb 8h–12h' ),
		'cpa_alvo'     => array( 'CPA aceitável (R$)', 'number', 'Custo por conversão que ainda dá lucro' ),
		'ticket'       => array( 'Ticket médio (R$)', 'number', '' ),
		'verba'        => array( 'Verba mensal combinada (R$)', 'number', '' ),
		'sazonalidade' => array( 'Sazonalidade', 'textarea', 'Meses fortes e fracos, datas especiais' ),
		'diferenciais' => array( 'Diferenciais', 'textarea', 'O que destacar nos anúncios' ),
		'concorrentes' => array( 'Concorrentes', 'textarea', '' ),
		'restricoes'   => array( 'Não anunciar', 'textarea', 'Serviços, marcas ou termos proibidos' ),
		'contato'      => array( 'Contato do cliente', 'text', 'Quem decide e como falar' ),
		'site'         => array( 'Site', 'text', '' ),
		'observacoes'  => array( 'Observações', 'textarea', '' ),
	);
}

/** "R$ 1.200,50" → 1200.5; "1200.5" → 1200.5; "" → "". */
function dmads_parse_number( $v ) {
	if ( is_int( $v ) || is_float( $v ) ) {
		return $v + 0;
	}
	$v = trim( str_replace( array( 'R$', ' ', "\xc2\xa0" ), '', (string) $v ) );
	if ( '' === $v ) {
		return '';
	}
	if ( false !== strpos( $v, ',' ) ) {
		$v = str_replace( array( '.', ',' ), array( '', '.' ), $v );
	} elseif ( preg_match( '/^\d{1,3}(\.\d{3})+$/', $v ) ) {
		$v = str_replace( '.', '', $v );
	}
	return is_numeric( $v ) ? $v + 0 : '';
}

/** Intenção por campanha: chave => [rótulo, tipo (text|textarea|number|bool), ajuda]. */
function dmads_campaign_fields() {
	return array(
		'papel'       => array( 'Papel da campanha', 'text', 'Ex.: cobre o horário comercial; só fim de semana; urgências à noite' ),
		'cpa_alvo'    => array( 'CPA aceitável desta campanha (R$)', 'number', 'Deixe vazio para usar o da conta' ),
		'programacao' => array( 'Programação: intenção', 'textarea', 'Ex.: só sáb e dom porque o cliente atende plantão' ),
		'prog_fixa'   => array( 'Horário proposital (não sugerir mudar)', 'bool', '' ),
		'geo'         => array( 'Locais: intenção', 'textarea', 'Ex.: foco em Moema e Vila Mariana; Osasco excluído de propósito' ),
		'geo_fixo'    => array( 'Locais propositais (não sugerir mudar)', 'bool', '' ),
		'travas'      => array( 'Não mexer em', 'textarea', 'Ex.: não sugerir aumento de orçamento; manter CPC manual' ),
		'observacoes' => array( 'Observações', 'textarea', '' ),
	);
}

/** Nomes de campanha conhecidos de um cliente: retrato atual, relatório mais recente e intenções já gravadas. */
function dmads_client_campaigns( $client, $profile = null ) {
	$names = array();
	$cid   = dmads_client_cid( $client );
	$snap  = $cid ? dmads_snapshot_get( $cid ) : null;
	if ( $snap && ! empty( $snap['campaigns'] ) ) {
		foreach ( $snap['campaigns'] as $c ) {
			$names[] = (string) $c['name'];
		}
	}
	$rep = $names ? null : dmads_get_report( '' ); // Nomes curtos do relatório só quando ainda não há retrato.
	if ( $rep && ! empty( $rep['clients'] ) ) {
		foreach ( $rep['clients'] as $rc ) {
			if ( (string) $rc['name'] === $client && ! empty( $rc['campaigns'] ) ) {
				foreach ( $rc['campaigns'] as $c ) {
					$names[] = (string) $c['name'];
				}
			}
		}
	}
	$raw = dmads_profiles_all();
	$sl  = dmads_profile_slug( $client );
	if ( isset( $raw[ $sl ]['campaigns'] ) ) {
		foreach ( $raw[ $sl ]['campaigns'] as $c ) {
			$names[] = (string) $c['name'];
		}
	}
	return array_values( array_unique( array_filter( $names ) ) );
}

/** Acha a campanha pelo nome digitado ("noite", "07-12"). @return string|WP_Error */
function dmads_resolve_campaign( $client, $name ) {
	$all = dmads_client_campaigns( $client );
	$n   = trim( dmads_norm_name( $name ) );
	if ( '' === $n ) {
		return new WP_Error( 'dmads_campaign', 'Informe a campanha.', array( 'status' => 400 ) );
	}
	foreach ( $all as $c ) {
		if ( trim( dmads_norm_name( $c ) ) === $n ) {
			return $c;
		}
	}
	$hits = array();
	foreach ( $all as $c ) {
		if ( false !== strpos( ' ' . trim( dmads_norm_name( $c ) ) . ' ', ' ' . $n . ' ' ) ) {
			$hits[] = $c;
		}
	}
	if ( ! $hits ) {
		foreach ( $all as $c ) {
			if ( false !== strpos( dmads_norm_name( $c ), $n ) ) {
				$hits[] = $c;
			}
		}
	}
	if ( 1 === count( $hits ) ) {
		return $hits[0];
	}
	if ( ! $all ) {
		return sanitize_text_field( $name ); // Ainda sem retrato: aceita o nome como veio.
	}
	return new WP_Error(
		'dmads_campaign',
		( $hits ? 'Mais de uma campanha combina com "' . $name . '": ' : 'Campanha "' . $name . '" não encontrada em ' . $client . '. Campanhas: ' ) . implode( ' | ', $hits ? $hits : $all ),
		array( 'status' => 400 )
	);
}

function dmads_clean_campaign_intent( $in, $old = array() ) {
	$out = is_array( $old ) ? $old : array();
	foreach ( dmads_campaign_fields() as $k => $d ) {
		if ( ! array_key_exists( $k, $in ) ) {
			continue;
		}
		$v = $in[ $k ];
		if ( 'bool' === $d[1] ) {
			$v = ! empty( $v ) && 'false' !== $v && '0' !== (string) $v;
		} elseif ( 'number' === $d[1] ) {
			$v = dmads_parse_number( $v );
		} elseif ( 'textarea' === $d[1] ) {
			$v = sanitize_textarea_field( $v );
		} else {
			$v = sanitize_text_field( $v );
		}
		$out[ $k ] = $v;
	}
	return $out;
}

function dmads_profile_slug( $client ) {
	return sanitize_title( remove_accents( (string) $client ) );
}

function dmads_profiles_all() {
	$p = get_option( 'dmads_profiles', array() );
	return is_array( $p ) ? $p : array();
}

/** Normaliza para comparar nomes: sem acento, minúsculo, só letras e números. */
function dmads_norm_name( $s ) {
	return preg_replace( '/[^a-z0-9]+/', ' ', strtolower( remove_accents( (string) $s ) ) );
}

/** Todos os clientes conhecidos (relatório, Kanban, saldos e fichas). */
function dmads_all_clients() {
	$names = function_exists( 'dmads_known_clients' ) ? dmads_known_clients() : array();
	foreach ( dmads_profiles_all() as $p ) {
		if ( ! empty( $p['client'] ) ) {
			$names[] = $p['client'];
		}
	}
	$names = array_values( array_unique( array_filter( array_map( 'strval', $names ) ) ) );
	sort( $names );
	return $names;
}

/**
 * Acha o cliente pelo nome digitado no chat ("mega", "Cgtec", "chama quente").
 *
 * @return string|WP_Error Nome exato.
 */
function dmads_resolve_client( $name ) {
	$name = trim( (string) $name );
	if ( '' === $name ) {
		return new WP_Error( 'dmads_client', 'Informe o cliente.', array( 'status' => 400 ) );
	}
	if ( in_array( dmads_norm_name( $name ), array( 'geral', 'todos', 'todas', 'carteira' ), true ) ) {
		return 'Geral';
	}
	$all = dmads_all_clients();
	$n   = trim( dmads_norm_name( $name ) );
	foreach ( $all as $c ) {
		if ( trim( dmads_norm_name( $c ) ) === $n ) {
			return $c;
		}
	}
	$hits = array();
	foreach ( $all as $c ) {
		$cn = ' ' . trim( dmads_norm_name( $c ) ) . ' ';
		if ( false !== strpos( $cn, ' ' . $n . ' ' ) || false !== strpos( $cn, $n ) ) {
			$hits[] = $c;
		}
	}
	if ( 1 === count( $hits ) ) {
		return $hits[0];
	}
	return new WP_Error(
		'dmads_client',
		( $hits ? 'Mais de um cliente combina com "' . $name . '": ' : 'Cliente "' . $name . '" não encontrado. Clientes: ' ) . implode( ', ', $hits ? $hits : $all ),
		array( 'status' => 400, 'clients' => $hits ? $hits : $all )
	);
}

function dmads_profile_get( $client ) {
	$all  = dmads_profiles_all();
	$slug = dmads_profile_slug( $client );
	$p    = isset( $all[ $slug ] ) ? $all[ $slug ] : array();
	$out  = array(
		'client'     => (string) $client,
		'account'    => isset( $p['account'] ) ? $p['account'] : '',
		'fields'     => array(),
		'notes'      => isset( $p['notes'] ) && is_array( $p['notes'] ) ? array_values( $p['notes'] ) : array(),
		'campaigns'  => isset( $p['campaigns'] ) && is_array( $p['campaigns'] ) ? array_values( $p['campaigns'] ) : array(),
		'updated_at' => isset( $p['updated_at'] ) ? $p['updated_at'] : '',
	);
	foreach ( dmads_profile_fields() as $k => $def ) {
		$out['fields'][ $k ] = isset( $p['fields'][ $k ] ) ? $p['fields'][ $k ] : '';
	}
	if ( '' === $out['account'] && function_exists( 'dmads_client_cid' ) ) {
		$cid = dmads_client_cid( $client );
		if ( $cid ) {
			$out['account'] = substr( $cid, 0, 3 ) . '-' . substr( $cid, 3, 3 ) . '-' . substr( $cid, 6 );
		}
	}
	return $out;
}

/** Só os campos preenchidos, com rótulo — formato prático para o agente. */
function dmads_profile_for_agent( $client ) {
	$p      = dmads_profile_get( $client );
	$defs   = dmads_profile_fields();
	$filled = array();
	foreach ( $p['fields'] as $k => $v ) {
		if ( '' !== (string) $v ) {
			$filled[ $k ] = array( 'label' => $defs[ $k ][0], 'value' => $v );
		}
	}
	$cdefs = dmads_campaign_fields();
	$camps = array();
	foreach ( $p['campaigns'] as $c ) {
		$intent = array();
		foreach ( $cdefs as $k => $d ) {
			if ( isset( $c[ $k ] ) && '' !== $c[ $k ] && false !== $c[ $k ] ) {
				$intent[ $k ] = array( 'label' => $d[0], 'value' => $c[ $k ] );
			}
		}
		if ( $intent ) {
			$camps[] = array( 'campaign' => $c['name'], 'intent' => $intent, 'updated_at' => isset( $c['updated_at'] ) ? $c['updated_at'] : '' );
		}
	}
	$pausa = null;
	if ( function_exists( 'dmads_pause_state' ) && '' !== dmads_cid( $p['account'] ) ) {
		$ps = dmads_pause_state( $p['account'] );
		if ( 'ativa' !== $ps['status'] ) {
			$pausa = array( 'situacao' => $ps['label'], 'inicio' => $ps['inicio'], 'fim' => $ps['fim'], 'motivo' => $ps['motivo'], 'aviso' => 'Conta pausada de propósito pelo César: queda de custo, cliques e conversões no período é esperada. Não trate como problema nem gere alerta.' );
		}
	}
	return array(
		'client'     => $p['client'],
		'account'    => $p['account'],
		'pausa'      => $pausa,
		'context'    => $filled,
		'notes'      => $p['notes'],
		'campaigns'  => $camps,
		'updated_at' => $p['updated_at'],
		'empty'      => ! $filled && ! $p['notes'] && ! $camps,
	);
}

/**
 * Atualiza campos e notas. $ch = ['fields' => [...], 'add_note' => '', 'remove_note' => id, 'pin' => bool].
 */
function dmads_profile_update( $client, $ch, $via = 'painel' ) {
	$client = sanitize_text_field( $client );
	if ( '' === $client || 'Geral' === $client ) {
		return new WP_Error( 'dmads_client', 'Escolha um cliente.', array( 'status' => 400 ) );
	}
	$ch   = (array) $ch;
	$all  = dmads_profiles_all();
	$slug = dmads_profile_slug( $client );
	$p    = isset( $all[ $slug ] ) ? $all[ $slug ] : array( 'client' => $client, 'fields' => array(), 'notes' => array() );
	$p['client'] = $client;
	$defs        = dmads_profile_fields();
	$changed     = array();

	if ( ! empty( $ch['fields'] ) && is_array( $ch['fields'] ) ) {
		foreach ( $ch['fields'] as $k => $v ) {
			if ( ! isset( $defs[ $k ] ) ) {
				continue;
			}
			if ( 'number' === $defs[ $k ][1] ) {
				$v = dmads_parse_number( $v );
			} else {
				$v = 'textarea' === $defs[ $k ][1] ? sanitize_textarea_field( $v ) : sanitize_text_field( $v );
			}
			$old = isset( $p['fields'][ $k ] ) ? $p['fields'][ $k ] : '';
			if ( (string) $old !== (string) $v ) {
				$p['fields'][ $k ] = $v;
				$changed[]         = $defs[ $k ][0];
			}
		}
	}
	if ( isset( $ch['account'] ) && '' !== trim( (string) $ch['account'] ) ) {
		$p['account'] = sanitize_text_field( $ch['account'] );
	}
	if ( ! empty( $ch['campaigns'] ) && is_array( $ch['campaigns'] ) ) {
		$p['campaigns'] = isset( $p['campaigns'] ) && is_array( $p['campaigns'] ) ? $p['campaigns'] : array();
		foreach ( $ch['campaigns'] as $ci ) {
			$ci = (array) $ci;
			if ( empty( $ci['name'] ) ) {
				continue;
			}
			$cname = 'chat' === $via ? dmads_resolve_campaign( $client, $ci['name'] ) : sanitize_text_field( $ci['name'] );
			if ( is_wp_error( $cname ) ) {
				return $cname;
			}
			$ck  = dmads_profile_slug( $cname );
			$old = isset( $p['campaigns'][ $ck ] ) ? $p['campaigns'][ $ck ] : array();
			if ( ! empty( $ci['remove'] ) ) {
				unset( $p['campaigns'][ $ck ] );
				$changed[] = 'intenção removida: ' . $cname;
				continue;
			}
			$new         = dmads_clean_campaign_intent( $ci, $old );
			$new['name'] = $cname;
			$cmp_old     = $old;
			unset( $cmp_old['updated_at'], $cmp_old['via'] );
			$cmp_new = $new;
			unset( $cmp_new['updated_at'], $cmp_new['via'] );
			if ( $cmp_old != $cmp_new ) { // phpcs:ignore Universal.Operators.StrictComparisons -- comparação de arrays.
				$new['updated_at']        = wp_date( 'Y-m-d H:i' );
				$new['via']               = 'chat' === $via ? 'chat' : 'painel';
				$p['campaigns'][ $ck ] = $new;
				$changed[]                = 'campanha: ' . $cname;
			}
		}
	}
	$note = null;
	if ( isset( $ch['add_note'] ) && '' !== trim( (string) $ch['add_note'] ) ) {
		$note         = array(
			'id'   => substr( md5( uniqid( '', true ) ), 0, 8 ),
			'text' => sanitize_textarea_field( $ch['add_note'] ),
			'at'   => wp_date( 'Y-m-d H:i' ),
			'via'  => 'chat' === $via ? 'chat' : 'painel',
		);
		$p['notes']   = isset( $p['notes'] ) && is_array( $p['notes'] ) ? $p['notes'] : array();
		array_unshift( $p['notes'], $note );
		$changed[] = 'nova nota';
	}
	if ( ! empty( $ch['remove_note'] ) && ! empty( $p['notes'] ) ) {
		$before     = count( $p['notes'] );
		$p['notes'] = array_values( array_filter( $p['notes'], function ( $n ) use ( $ch ) {
			return (string) $n['id'] !== (string) $ch['remove_note'];
		} ) );
		if ( count( $p['notes'] ) !== $before ) {
			$changed[] = 'nota removida';
		}
	}
	$p['updated_at'] = wp_date( 'Y-m-d H:i' );
	$all[ $slug ]    = $p;
	update_option( 'dmads_profiles', $all, false );

	$out            = dmads_profile_get( $client );
	$out['changed'] = $changed;
	if ( $note ) {
		$out['note'] = $note;
	}
	return $out;
}

/** Resumo de cada conta para a tela Contas. */
function dmads_accounts_overview() {
	$report = dmads_get_report( '' );
	$rc     = array();
	if ( $report && ! empty( $report['clients'] ) ) {
		foreach ( $report['clients'] as $c ) {
			$rc[ (string) $c['name'] ] = $c;
		}
	}
	$bal = array();
	if ( function_exists( 'dmads_balances_view_all' ) ) {
		foreach ( dmads_balances_view_all() as $b ) {
			$bal[ (string) $b['cid'] ] = $b;
		}
	}
	$open = array();
	foreach ( dmads_list_tasks() as $t ) {
		if ( 'done' !== $t['status'] ) {
			$open[ $t['client'] ] = isset( $open[ $t['client'] ] ) ? $open[ $t['client'] ] + 1 : 1;
		}
	}
	$out = array();
	foreach ( dmads_all_clients() as $name ) {
		$prof  = dmads_profile_get( $name );
		$last  = dmads_events_list( array( 'client' => $name, 'limit' => 1 ) );
		$c     = isset( $rc[ $name ] ) ? $rc[ $name ] : null;
		$acct  = $c && ! empty( $c['account'] ) ? $c['account'] : $prof['account'];
		$cid   = preg_replace( '/\D/', '', (string) $acct );
		$filled = count( array_filter( $prof['fields'], function ( $v ) {
			return '' !== (string) $v;
		} ) );
		$out[] = array(
			'client'       => $name,
			'account'      => $acct,
			'status'       => $c && ! empty( $c['status'] ) ? $c['status'] : null,
			'lead'         => $c && ! empty( $c['lead'] ) ? $c['lead'] : '',
			'totals'       => $c && ! empty( $c['totals'] ) ? $c['totals'] : null,
			'balance'      => $cid && isset( $bal[ $cid ] ) ? $bal[ $cid ] : null,
			'open_tasks'   => isset( $open[ $name ] ) ? $open[ $name ] : 0,
			'last_event'   => $last ? $last[0] : null,
			'profile_fill' => array( $filled, count( $prof['fields'] ) ),
			'notes'        => count( $prof['notes'] ),
			'segmento'     => $prof['fields']['segmento'],
			'pause'        => function_exists( 'dmads_pause_state' ) && 10 === strlen( $cid ) ? dmads_pause_state( $cid )['label'] : 'Ativa',
		);
	}
	return $out;
}

// ---------- REST (painel) ----------
add_action( 'rest_api_init', function () {
	$admin = function () {
		return current_user_can( DMADS_CAP );
	};
	register_rest_route( 'dmarts-ads/v1', '/profiles', array(
		'methods'             => 'GET',
		'callback'            => function () {
			$out = array();
			foreach ( dmads_all_clients() as $c ) {
				$out[] = dmads_profile_get( $c );
			}
			return $out;
		},
		'permission_callback' => $admin,
	) );
	register_rest_route( 'dmarts-ads/v1', '/profile', array(
		'methods'             => 'POST',
		'callback'            => function ( WP_REST_Request $r ) {
			$p = $r->get_json_params();
			return dmads_profile_update( isset( $p['client'] ) ? $p['client'] : '', $p, 'painel' );
		},
		'permission_callback' => $admin,
	) );
} );

// ---------- abilities (agente e chat) ----------
add_action( 'wp_abilities_api_init', function () {
	if ( ! function_exists( 'wp_register_ability' ) ) {
		return;
	}
	$can  = function () {
		return current_user_can( DMADS_CAP );
	};
	$meta = function ( $readonly, $idempotent = true ) {
		return array(
			'show_in_rest' => true,
			'mcp'          => array( 'public' => true ),
			'annotations'  => array( 'readonly' => $readonly, 'destructive' => false, 'idempotent' => $idempotent ),
		);
	};
	$defs   = dmads_profile_fields();
	$fprops = array();
	$flist  = array();
	foreach ( $defs as $k => $d ) {
		$fprops[ $k ] = array( 'type' => 'number' === $d[1] ? array( 'number', 'string' ) : 'string', 'description' => $d[0] );
		$flist[]      = $k . ' (' . $d[0] . ')';
	}
	$cprops = array( 'name' => array( 'type' => 'string', 'description' => 'Nome ou parte do nome da campanha' ), 'remove' => array( 'type' => 'boolean' ) );
	$clist  = array();
	foreach ( dmads_campaign_fields() as $k => $d ) {
		$cprops[ $k ] = array( 'type' => 'bool' === $d[1] ? 'boolean' : ( 'number' === $d[1] ? array( 'number', 'string' ) : 'string' ), 'description' => $d[0] );
		$clist[]      = $k . ' (' . $d[0] . ')';
	}
	$types = dmads_event_types();
	unset( $types['alerta'] );

	wp_register_ability( 'dmarts-ads/get-profiles', array(
		'label'               => 'Ler a ficha das contas',
		'description'         => 'Devolve a ficha de contexto de cada cliente (ramo, área atendida, horário de atendimento, objetivo, CPA aceitável, ticket, verba, sazonalidade, restrições...) e as notas fixas. Sem "client", devolve todas e a lista de clientes. Use como contexto antes de analisar ou sugerir; respeite área atendida, horário e restrições.',
		'category'            => 'dmarts-ads',
		'input_schema'        => array(
			'type'                 => 'object',
			'properties'           => array( 'client' => array( 'type' => 'string', 'description' => 'Nome (ou parte do nome) do cliente' ) ),
			'additionalProperties' => false,
			'default'              => array(),
		),
		'execute_callback'    => function ( $input ) {
			$input = (array) $input;
			if ( ! empty( $input['client'] ) ) {
				$c = dmads_resolve_client( $input['client'] );
				return is_wp_error( $c ) ? $c : array( 'profile' => dmads_profile_for_agent( $c ) );
			}
			$out = array();
			foreach ( dmads_all_clients() as $c ) {
				$out[] = dmads_profile_for_agent( $c );
			}
			return array( 'clients' => dmads_all_clients(), 'profiles' => $out );
		},
		'permission_callback' => $can,
		'meta'                => $meta( true ),
	) );

	wp_register_ability( 'dmarts-ads/update-profile', array(
		'label'               => 'Atualizar a ficha da conta',
		'description'         => 'Atualiza a ficha de contexto de um cliente pelo chat. "client" aceita parte do nome ("mega", "cgtec"). Em "fields" mande só o que mudou; campos: ' . implode( ', ', $flist ) . '. "add_note" cria uma nota fixa (contexto que vale por tempo indeterminado, ex.: "cliente não atende sábado à tarde"); "remove_note" apaga uma nota pelo id. "campaigns" grava a intenção de cada campanha (o porquê da configuração): [{name (parte do nome serve, ex.: "noite", "07-12"), ' . implode( ', ', $clist ) . '}]; mande só os campos que mudaram; remove=true apaga a intenção. Antes de gravar, confirme com o César o texto exato.',
		'category'            => 'dmarts-ads',
		'input_schema'        => array(
			'type'       => 'object',
			'properties' => array(
				'client'      => array( 'type' => 'string' ),
				'fields'      => array( 'type' => 'object', 'properties' => $fprops ),
				'add_note'    => array( 'type' => 'string' ),
				'remove_note' => array( 'type' => 'string' ),
				'campaigns'   => array(
					'type'  => 'array',
					'items' => array( 'type' => 'object', 'properties' => $cprops, 'required' => array( 'name' ) ),
				),
			),
			'required'   => array( 'client' ),
		),
		'execute_callback'    => function ( $input ) {
			$input = (array) $input;
			$c     = dmads_resolve_client( $input['client'] );
			if ( is_wp_error( $c ) ) {
				return $c;
			}
			$res = dmads_profile_update( $c, $input, 'chat' );
			if ( ! is_wp_error( $res ) ) {
				$res['link'] = dmads_app_url( array( 'tela' => 'contas', 'cliente' => $c ) );
			}
			return $res;
		},
		'permission_callback' => $can,
		'meta'                => $meta( false, false ),
	) );

	wp_register_ability( 'dmarts-ads/register-intervention', array(
		'label'               => 'Registrar intervenção pelo chat',
		'description'         => 'Registra no histórico uma intervenção que o César fez ou combinou, ditada no chat (ex.: "reduzi o lance da campanha Noite em 15%", "cliente pediu para pausar sábado"). "client" aceita parte do nome ou "Geral". type: ' . implode( ', ', array_keys( $types ) ) . '. "at" (AAAA-MM-DD HH:MM) só se não foi agora. "expected" = resultado esperado. important = true para mudanças de lance, orçamento, programação, locais ou rastreamento (o agente mede o efeito depois de 7 dias). Confirme o resumo com o César antes de gravar, se houver dúvida.',
		'category'            => 'dmarts-ads',
		'input_schema'        => array(
			'type'       => 'object',
			'properties' => array(
				'client'      => array( 'type' => 'string' ),
				'type'        => array( 'type' => 'string', 'enum' => array_keys( $types ) ),
				'title'       => array( 'type' => 'string', 'description' => 'Uma frase: o que foi feito' ),
				'description' => array( 'type' => 'string' ),
				'at'          => array( 'type' => 'string' ),
				'expected'    => array( 'type' => 'string' ),
				'important'   => array( 'type' => 'boolean' ),
			),
			'required'   => array( 'client', 'title' ),
		),
		'execute_callback'    => function ( $input ) {
			$input = (array) $input;
			$c     = dmads_resolve_client( $input['client'] );
			if ( is_wp_error( $c ) ) {
				return $c;
			}
			$input['client'] = $c;
			$input['source'] = 'chat';
			unset( $input['key'] );
			$res = dmads_event_add( $input );
			if ( is_wp_error( $res ) ) {
				return $res;
			}
			return array(
				'event' => $res['event'],
				'link'  => dmads_app_url( array( 'tela' => 'historico', 'cliente' => $c ) ),
			);
		},
		'permission_callback' => $can,
		'meta'                => $meta( false, false ),
	) );
} );
