<?php
/**
 * Alterações prontas para aplicar (experimento com a GIO).
 *
 * O agente diário NÃO altera as contas: ele deixa, em cada sugestão aplicável, um bloco "apply" com o código,
 * a action da GIO e os parâmetros. A aplicação acontece só no chat, quando o César pede ("aplica a FJ-20261208-1").
 * Estas abilities guardam o protocolo para qualquer conversa nova seguir os mesmos passos.
 *
 * @package DMArtsAds
 */

defined( 'ABSPATH' ) || exit;

/** Todas as alterações prontas dos relatórios dos últimos $days dias, por código. */
function dmads_ready_actions( $days = 21 ) {
	$out   = array();
	$since = wp_date( 'Y-m-d', time() - $days * DAY_IN_SECONDS );
	foreach ( dmads_list_reports( $days + 2 ) as $r ) {
		if ( $r['date'] < $since ) {
			continue;
		}
		$rep = dmads_get_report( $r['date'] );
		if ( ! $rep || empty( $rep['clients'] ) ) {
			continue;
		}
		foreach ( $rep['clients'] as $c ) {
			foreach ( (array) ( isset( $c['suggestions'] ) ? $c['suggestions'] : array() ) as $s ) {
				if ( empty( $s['apply']['code'] ) ) {
					continue;
				}
				$code = strtoupper( sanitize_text_field( $s['apply']['code'] ) );
				if ( isset( $out[ $code ] ) ) {
					continue; // fica a versão do relatório mais recente
				}
				$out[ $code ] = array(
					'code'        => $code,
					'client'      => (string) $c['name'],
					'account'     => isset( $c['account'] ) ? (string) $c['account'] : '',
					'report_date' => $r['date'],
					'title'       => isset( $s['title'] ) ? (string) $s['title'] : '',
					'body'        => isset( $s['body'] ) ? (string) $s['body'] : '',
					'priority'    => isset( $s['priority'] ) ? (string) $s['priority'] : '',
					'apply'       => $s['apply'],
				);
			}
		}
	}
	$st = dmads_action_status_all();
	foreach ( $out as $code => $a ) {
		$out[ $code ]['status'] = isset( $st[ $code ] ) ? $st[ $code ] : array( 'status' => 'pendente' );
	}
	return $out;
}

function dmads_action_status_all() {
	$v = get_option( 'dmads_applied', array() );
	return is_array( $v ) ? $v : array();
}

function dmads_action_mark( $code, $status, $result = '' ) {
	$code = strtoupper( sanitize_text_field( $code ) );
	$all  = dmads_ready_actions( 60 );
	if ( ! isset( $all[ $code ] ) ) {
		return new WP_Error( 'dmads_action', 'Código ' . $code . ' não encontrado nos relatórios recentes.', array( 'status' => 404 ) );
	}
	if ( ! in_array( $status, array( 'aplicada', 'descartada', 'falhou' ), true ) ) {
		return new WP_Error( 'dmads_action', 'status deve ser aplicada, descartada ou falhou.', array( 'status' => 400 ) );
	}
	$a   = $all[ $code ];
	$rec = array(
		'status' => $status,
		'at'     => wp_date( 'Y-m-d H:i' ),
		'result' => sanitize_textarea_field( $result ),
	);
	if ( 'aplicada' === $status ) {
		$types = dmads_event_types();
		$type  = isset( $a['apply']['type'] ) && isset( $types[ $a['apply']['type'] ] ) ? $a['apply']['type'] : 'outro';
		$ev    = dmads_event_add(
			array(
				'client'      => $a['client'],
				'type'        => $type,
				'source'      => 'chat',
				'title'       => isset( $a['apply']['summary'] ) && $a['apply']['summary'] ? $a['apply']['summary'] : $a['title'],
				'description' => trim( $a['title'] . "\n" . $a['body'] . ( $rec['result'] ? "\nResultado: " . $rec['result'] : '' ) . "\nAplicada pela GIO (" . $code . ').' ),
				'expected'    => isset( $a['apply']['expected'] ) ? (string) $a['apply']['expected'] : '',
				'important'   => true,
				'key'         => 'acao:' . $code,
			)
		);
		if ( ! is_wp_error( $ev ) ) {
			$rec['event_id'] = $ev['event']['id'];
		}
	}
	$st          = dmads_action_status_all();
	$st[ $code ] = $rec;
	update_option( 'dmads_applied', $st, false );
	$a['status'] = $rec;
	return $a;
}

add_action( 'wp_abilities_api_init', function () {
	if ( ! function_exists( 'wp_register_ability' ) ) {
		return;
	}
	$can  = function () {
		return current_user_can( DMADS_CAP );
	};
	$meta = function ( $readonly ) {
		return array(
			'show_in_rest' => true,
			'mcp'          => array( 'public' => true ),
			'annotations'  => array( 'readonly' => $readonly, 'destructive' => false, 'idempotent' => $readonly ),
		);
	};
	$protocol = 'PROTOCOLO para aplicar: (1) leia a alteração com get-ready-action; se status não for "pendente", avise e pare. (2) Mostre ao César o resumo (o que muda, de → para, conta e campanha) e peça um "sim" explícito nesta conversa. (3) Rode a action da GIO indicada em apply (conector GIO Brain: execute_action com project_id, action e params) primeiro em simulação (dry_run=true quando a action aceitar, ou sem confirm) e confira se o resultado bate com o resumo. (4) Só então execute com confirm=true. (5) Chame mark-action com status "aplicada" e o resultado (ou "falhou" com o erro). Nunca aplique ações de remoção/exclusão, nunca altere mais do que o descrito e nunca aplique várias de uma vez sem o César confirmar cada uma.';

	wp_register_ability( 'dmarts-ads/list-ready-actions', array(
		'label'               => 'Listar alterações prontas',
		'description'         => 'Lista as alterações prontas para aplicar sugeridas nos relatórios recentes (códigos como FJ-20261208-1), com status pendente, aplicada, descartada ou falhou. Filtros opcionais: client, status. ' . $protocol,
		'category'            => 'dmarts-ads',
		'input_schema'        => array(
			'type'                 => 'object',
			'properties'           => array( 'client' => array( 'type' => 'string' ), 'status' => array( 'type' => 'string' ) ),
			'additionalProperties' => false,
			'default'              => array(),
		),
		'execute_callback'    => function ( $input ) {
			$input = (array) $input;
			$list  = array_values( dmads_ready_actions( 21 ) );
			if ( ! empty( $input['client'] ) ) {
				$c = dmads_resolve_client( $input['client'] );
				if ( is_wp_error( $c ) ) {
					return $c;
				}
				$list = array_values( array_filter( $list, function ( $a ) use ( $c ) {
					return $a['client'] === $c;
				} ) );
			}
			if ( ! empty( $input['status'] ) ) {
				$list = array_values( array_filter( $list, function ( $a ) use ( $input ) {
					return $a['status']['status'] === $input['status'];
				} ) );
			}
			return array( 'actions' => $list );
		},
		'permission_callback' => $can,
		'meta'                => $meta( true ),
	) );

	wp_register_ability( 'dmarts-ads/get-ready-action', array(
		'label'               => 'Ver alteração pronta',
		'description'         => 'Devolve uma alteração pronta pelo código (ex.: "aplica a FJ-20261208-1"): cliente, sugestão, action da GIO, parâmetros e status. ' . $protocol,
		'category'            => 'dmarts-ads',
		'input_schema'        => array(
			'type'       => 'object',
			'properties' => array( 'code' => array( 'type' => 'string' ) ),
			'required'   => array( 'code' ),
		),
		'execute_callback'    => function ( $input ) {
			$code = strtoupper( sanitize_text_field( ( (array) $input )['code'] ) );
			$all  = dmads_ready_actions( 60 );
			return isset( $all[ $code ] ) ? $all[ $code ] : new WP_Error( 'dmads_action', 'Código ' . $code . ' não encontrado nos relatórios dos últimos 60 dias.', array( 'status' => 404 ) );
		},
		'permission_callback' => $can,
		'meta'                => $meta( true ),
	) );

	wp_register_ability( 'dmarts-ads/mark-action', array(
		'label'               => 'Marcar alteração como aplicada',
		'description'         => 'Depois de executar (ou desistir de) uma alteração pronta, grava o status: "aplicada" (registra a intervenção no histórico como importante, para o agente medir o efeito em 7 dias), "descartada" ou "falhou". Informe o resultado devolvido pela GIO em result.',
		'category'            => 'dmarts-ads',
		'input_schema'        => array(
			'type'       => 'object',
			'properties' => array(
				'code'   => array( 'type' => 'string' ),
				'status' => array( 'type' => 'string', 'enum' => array( 'aplicada', 'descartada', 'falhou' ) ),
				'result' => array( 'type' => 'string' ),
			),
			'required'   => array( 'code', 'status' ),
		),
		'execute_callback'    => function ( $input ) {
			$input = (array) $input;
			return dmads_action_mark( $input['code'], $input['status'], isset( $input['result'] ) ? $input['result'] : '' );
		},
		'permission_callback' => $can,
		'meta'                => $meta( false ),
	) );
} );
