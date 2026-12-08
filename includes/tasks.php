<?php
/**
 * Kanban de otimizações: armazenamento (post privado dmads_task), API REST e abilities.
 *
 * @package dmarts-ads
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Colunas do Kanban, na ordem de exibição. */
function dmads_task_columns() {
	return array(
		'todo'    => 'A fazer',
		'doing'   => 'Em andamento',
		'waiting' => 'Aguardando cliente',
		'done'    => 'Feito',
	);
}

function dmads_task_priorities() {
	return array( 'alta', 'média', 'baixa' );
}

/** Chave de deduplicação: cliente + título normalizados. Igual à função key() do app.js. */
function dmads_task_key( $client, $title ) {
	$norm = function ( $s ) {
		$s = function_exists( 'mb_strtolower' ) ? mb_strtolower( (string) $s, 'UTF-8' ) : strtolower( (string) $s );
		return trim( preg_replace( '/\s+/u', ' ', $s ) );
	};
	return $norm( $client ) . '|' . $norm( $title );
}

add_action( 'init', function () {
	register_post_type(
		'dmads_task',
		array(
			'label'        => 'Tarefas Ads',
			'public'       => false,
			'show_ui'      => false,
			'show_in_rest' => false,
			'rewrite'      => false,
			'query_var'    => false,
			'supports'     => array( 'title', 'editor' ),
		)
	);
} );

/** Converte um post de tarefa no formato usado pela interface e pela API. */
function dmads_task_to_array( $post ) {
	$id = (int) $post->ID;
	return array(
		'id'          => $id,
		'title'       => html_entity_decode( (string) $post->post_title, ENT_QUOTES, 'UTF-8' ),
		'description' => html_entity_decode( (string) $post->post_content, ENT_QUOTES, 'UTF-8' ),
		'client'      => (string) get_post_meta( $id, '_dmads_client', true ),
		'priority'    => (string) get_post_meta( $id, '_dmads_priority', true ),
		'status'      => (string) get_post_meta( $id, '_dmads_status', true ),
		'order'       => (int) get_post_meta( $id, '_dmads_order', true ),
		'source_date' => (string) get_post_meta( $id, '_dmads_source_date', true ),
		'origin'      => (string) get_post_meta( $id, '_dmads_origin', true ),
		'done_at'     => (string) get_post_meta( $id, '_dmads_done_at', true ),
		'created'     => get_post_time( 'Y-m-d', false, $post ),
		'key'         => (string) get_post_meta( $id, '_dmads_key', true ),
		'action'      => function_exists( 'dmads_action_for' ) ? dmads_action_for( array(
			'client'      => (string) get_post_meta( $id, '_dmads_client', true ),
			'title'       => (string) $post->post_title,
			'description' => (string) $post->post_content,
			'action'      => (array) get_post_meta( $id, '_dmads_action', true ),
		) ) : null,
	);
}

function dmads_find_task_by_key( $key ) {
	$ids = get_posts(
		array(
			'post_type'      => 'dmads_task',
			'post_status'    => 'any',
			'posts_per_page' => 1,
			'fields'         => 'ids',
			'meta_key'       => '_dmads_key',   // phpcs:ignore WordPress.DB.SlowDBQuery
			'meta_value'     => $key,           // phpcs:ignore WordPress.DB.SlowDBQuery
			'no_found_rows'  => true,
		)
	);
	return $ids ? (int) $ids[0] : 0;
}

/**
 * Cria um cartão. Se já existir um com o mesmo cliente e título, não duplica.
 *
 * @param array $t Campos: title, client, description, priority, status, source_date, origin.
 * @return array|WP_Error ['task' => ..., 'created' => bool]
 */
function dmads_create_task( $t ) {
	$title  = isset( $t['title'] ) ? sanitize_text_field( $t['title'] ) : '';
	$client = isset( $t['client'] ) ? sanitize_text_field( $t['client'] ) : '';
	if ( '' === $title ) {
		return new WP_Error( 'dmads_task_title', 'Informe o título da tarefa.', array( 'status' => 400 ) );
	}
	$key      = dmads_task_key( $client, $title );
	$existing = dmads_find_task_by_key( $key );
	if ( $existing ) {
		return array(
			'task'    => dmads_task_to_array( get_post( $existing ) ),
			'created' => false,
		);
	}
	$cols     = dmads_task_columns();
	$status   = ( isset( $t['status'] ) && isset( $cols[ $t['status'] ] ) ) ? $t['status'] : 'todo';
	$priority = ( isset( $t['priority'] ) && in_array( $t['priority'], dmads_task_priorities(), true ) ) ? $t['priority'] : 'média';
	$date     = ( isset( $t['source_date'] ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $t['source_date'] ) ) ? $t['source_date'] : '';
	$origin   = ( isset( $t['origin'] ) && in_array( $t['origin'], array( 'agente', 'relatorio', 'manual' ), true ) ) ? $t['origin'] : 'manual';

	$id = wp_insert_post(
		array(
			'post_type'    => 'dmads_task',
			'post_status'  => 'private',
			'post_title'   => $title,
			'post_content' => isset( $t['description'] ) ? sanitize_textarea_field( $t['description'] ) : '',
		),
		true
	);
	if ( is_wp_error( $id ) ) {
		return $id;
	}
	update_post_meta( $id, '_dmads_client', $client );
	update_post_meta( $id, '_dmads_priority', $priority );
	update_post_meta( $id, '_dmads_status', $status );
	update_post_meta( $id, '_dmads_order', time() );
	update_post_meta( $id, '_dmads_source_date', $date );
	update_post_meta( $id, '_dmads_origin', $origin );
	update_post_meta( $id, '_dmads_key', $key );
	if ( ! empty( $t['action'] ) && function_exists( 'dmads_action_sanitize' ) ) {
		update_post_meta( $id, '_dmads_action', dmads_action_sanitize( $t['action'] ) );
	}
	if ( 'done' === $status ) {
		update_post_meta( $id, '_dmads_done_at', current_time( 'Y-m-d' ) );
	}
	return array(
		'task'    => dmads_task_to_array( get_post( $id ) ),
		'created' => true,
	);
}

/** Atualiza campos de um cartão (status, ordem, título, descrição, prioridade, cliente). */
function dmads_update_task( $id, $f ) {
	$post = get_post( (int) $id );
	if ( ! $post || 'dmads_task' !== $post->post_type ) {
		return new WP_Error( 'dmads_task_not_found', 'Tarefa não encontrada.', array( 'status' => 404 ) );
	}
	$cols = dmads_task_columns();
	if ( isset( $f['status'] ) ) {
		if ( ! isset( $cols[ $f['status'] ] ) ) {
			return new WP_Error( 'dmads_task_status', 'Coluna inválida.', array( 'status' => 400 ) );
		}
		$old = get_post_meta( $post->ID, '_dmads_status', true );
		update_post_meta( $post->ID, '_dmads_status', $f['status'] );
		if ( 'done' === $f['status'] && 'done' !== $old ) {
			update_post_meta( $post->ID, '_dmads_done_at', current_time( 'Y-m-d' ) );
			$became_done = true;
		} elseif ( 'done' !== $f['status'] ) {
			delete_post_meta( $post->ID, '_dmads_done_at' );
		}
	}
	if ( isset( $f['order'] ) ) {
		update_post_meta( $post->ID, '_dmads_order', (int) $f['order'] );
	}
	if ( isset( $f['priority'] ) && in_array( $f['priority'], dmads_task_priorities(), true ) ) {
		update_post_meta( $post->ID, '_dmads_priority', $f['priority'] );
	}
	$postarr = array();
	if ( isset( $f['title'] ) && '' !== trim( $f['title'] ) ) {
		$postarr['post_title'] = sanitize_text_field( $f['title'] );
	}
	if ( isset( $f['description'] ) ) {
		$postarr['post_content'] = sanitize_textarea_field( $f['description'] );
	}
	if ( $postarr ) {
		$postarr['ID'] = $post->ID;
		wp_update_post( $postarr );
	}
	if ( isset( $f['client'] ) ) {
		update_post_meta( $post->ID, '_dmads_client', sanitize_text_field( $f['client'] ) );
	}
	if ( isset( $postarr['post_title'] ) || isset( $f['client'] ) ) {
		$fresh = get_post( $post->ID );
		update_post_meta( $post->ID, '_dmads_key', dmads_task_key( get_post_meta( $post->ID, '_dmads_client', true ), $fresh->post_title ) );
	}
	$task = dmads_task_to_array( get_post( $post->ID ) );
	if ( ! empty( $became_done ) ) {
		do_action( 'dmads_task_done', $task );
	}
	return $task;
}

/** Lista cartões com filtros opcionais: status, client, done_since (AAAA-MM-DD). */
function dmads_list_tasks( $args = array() ) {
	$meta = array();
	$cols = dmads_task_columns();
	if ( ! empty( $args['status'] ) && isset( $cols[ $args['status'] ] ) ) {
		$meta[] = array( 'key' => '_dmads_status', 'value' => $args['status'] );
	}
	if ( ! empty( $args['client'] ) ) {
		$meta[] = array( 'key' => '_dmads_client', 'value' => sanitize_text_field( $args['client'] ) );
	}
	if ( ! empty( $args['done_since'] ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $args['done_since'] ) ) {
		$meta[] = array( 'key' => '_dmads_done_at', 'value' => $args['done_since'], 'compare' => '>=' );
	}
	$q = array(
		'post_type'      => 'dmads_task',
		'post_status'    => 'any',
		'posts_per_page' => 500,
		'no_found_rows'  => true,
		'orderby'        => 'date',
		'order'          => 'DESC',
	);
	if ( $meta ) {
		$q['meta_query'] = $meta; // phpcs:ignore WordPress.DB.SlowDBQuery
	}
	return array_map( 'dmads_task_to_array', get_posts( $q ) );
}

/* ---------- API REST (cookie + nonce no painel; senha de aplicativo em integrações) ---------- */

add_action( 'rest_api_init', function () {
	$can = function () {
		return current_user_can( DMADS_CAP );
	};
	register_rest_route(
		'dmarts-ads/v1',
		'/tasks',
		array(
			array(
				'methods'             => WP_REST_Server::READABLE,
				'permission_callback' => $can,
				'callback'            => function ( WP_REST_Request $r ) {
					return rest_ensure_response( dmads_list_tasks( $r->get_params() ) );
				},
			),
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'permission_callback' => $can,
				'callback'            => function ( WP_REST_Request $r ) {
					$res = dmads_create_task( (array) $r->get_json_params() );
					return is_wp_error( $res ) ? $res : rest_ensure_response( $res );
				},
			),
		)
	);
	register_rest_route(
		'dmarts-ads/v1',
		'/tasks/(?P<id>\d+)',
		array(
			array(
				'methods'             => 'PATCH, POST, PUT',
				'permission_callback' => $can,
				'callback'            => function ( WP_REST_Request $r ) {
					$res = dmads_update_task( (int) $r['id'], (array) $r->get_json_params() );
					return is_wp_error( $res ) ? $res : rest_ensure_response( $res );
				},
			),
			array(
				'methods'             => WP_REST_Server::DELETABLE,
				'permission_callback' => $can,
				'callback'            => function ( WP_REST_Request $r ) {
					$post = get_post( (int) $r['id'] );
					if ( ! $post || 'dmads_task' !== $post->post_type ) {
						return new WP_Error( 'dmads_task_not_found', 'Tarefa não encontrada.', array( 'status' => 404 ) );
					}
					wp_delete_post( $post->ID, true );
					return rest_ensure_response( array( 'deleted' => true, 'id' => (int) $post->ID ) );
				},
			),
		)
	);
} );

/* ---------- Abilities para o agente (MCP) ---------- */

add_action( 'wp_abilities_api_init', function () {
	if ( ! function_exists( 'wp_register_ability' ) ) {
		return;
	}
	$can = function () {
		return current_user_can( DMADS_CAP );
	};

	wp_register_ability(
		'dmarts-ads/add-tasks',
		array(
			'label'               => 'Adicionar tarefas ao Kanban',
			'description'         => 'Cria cartões no Kanban de otimizações. Não duplica: se já existir um cartão com o mesmo cliente e título, ele é mantido como está. Use para as sugestões de prioridade alta do relatório.',
			'category'            => 'dmarts-ads',
			'input_schema'        => array(
				'type'       => 'object',
				'properties' => array(
					'tasks' => array(
						'type'        => 'array',
						'description' => 'Lista de tarefas.',
						'items'       => array(
							'type'       => 'object',
							'properties' => array(
								'client'      => array( 'type' => 'string' ),
								'title'       => array( 'type' => 'string' ),
								'description' => array( 'type' => 'string' ),
								'priority'    => array( 'type' => 'string', 'enum' => dmads_task_priorities() ),
								'source_date' => array( 'type' => 'string', 'description' => 'Data do relatório de origem (AAAA-MM-DD).' ),
								'action'      => array(
									'type'        => 'object',
									'description' => 'Botão de ação do cartão (opcional): {type: credito|orcamento|pausar|campanhas|lances|conversoes|locais|programacao|palavras|termos|negativas|anuncios|cliques|saldos|ficha|historico, campaign: nome da campanha, label: texto do botão}. Sem isso, o painel deduz pelo título.',
								),
							),
							'required'   => array( 'client', 'title' ),
						),
					),
				),
				'required'   => array( 'tasks' ),
			),
			'execute_callback'    => function ( $input ) {
				$created = 0;
				$skipped = 0;
				$errors  = array();
				foreach ( (array) $input['tasks'] as $t ) {
					$t['origin'] = 'agente';
					$t['status'] = 'todo';
					$res         = dmads_create_task( (array) $t );
					if ( is_wp_error( $res ) ) {
						$errors[] = $res->get_error_message();
					} elseif ( $res['created'] ) {
						++$created;
					} else {
						++$skipped;
					}
				}
				return array(
					'created'            => $created,
					'skipped_duplicates' => $skipped,
					'errors'             => $errors,
				);
			},
			'permission_callback' => $can,
			'meta'                => array(
				'show_in_rest' => true,
				'mcp'          => array( 'public' => true ),
				'annotations'  => array( 'readonly' => false, 'destructive' => false, 'idempotent' => true ),
			),
		)
	);

	wp_register_ability(
		'dmarts-ads/list-tasks',
		array(
			'label'               => 'Listar tarefas do Kanban',
			'description'         => 'Lista os cartões do Kanban. Filtros opcionais: status (todo, doing, waiting, done), client e done_since (AAAA-MM-DD, só os concluídos a partir da data). Use para não repetir sugestões já em andamento e para medir o efeito do que foi feito.',
			'category'            => 'dmarts-ads',
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => array(
					'status'     => array( 'type' => 'string', 'enum' => array_keys( dmads_task_columns() ) ),
					'client'     => array( 'type' => 'string' ),
					'done_since' => array( 'type' => 'string' ),
				),
				'additionalProperties' => false,
				'default'              => array(),
			),
			'execute_callback'    => function ( $input ) {
				return array( 'tasks' => dmads_list_tasks( (array) $input ) );
			},
			'permission_callback' => $can,
			'meta'                => array(
				'show_in_rest' => true,
				'mcp'          => array( 'public' => true ),
				'annotations'  => array( 'readonly' => true, 'destructive' => false, 'idempotent' => true ),
			),
		)
	);
} );
