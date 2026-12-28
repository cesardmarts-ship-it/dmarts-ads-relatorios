<?php
/**
 * Histórico de intervenções, alertas tratados e retratos das contas.
 *
 * Cada registro é um post privado "dmads_event". Entram manualmente (+ Registrar), pelo agente
 * (alterações do Google Ads, efeito medido) e sozinhos: cartão do Kanban concluído, alerta tratado,
 * recarga de saldo e mudanças detectadas entre dois retratos diários da conta.
 *
 * @package dmarts-ads
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function dmads_event_types() {
	return array(
		'lance_orcamento' => 'Lance e orçamento',
		'palavras'        => 'Palavras-chave e negativas',
		'anuncios'        => 'Anúncios',
		'programacao'     => 'Programação',
		'locais'          => 'Locais',
		'rastreamento'    => 'Rastreamento e conversões',
		'faturamento'     => 'Faturamento e saldo',
		'estrutura'       => 'Estrutura de campanha',
		'cliente'         => 'Contato com o cliente',
		'alerta'          => 'Alerta tratado',
		'outro'           => 'Outro',
	);
}

function dmads_event_sources() {
	return array(
		'manual'     => 'Registrado por você',
		'alerta'     => 'Alerta',
		'kanban'     => 'Kanban',
		'recarga'    => 'Recarga',
		'google_ads' => 'Alteração no Google Ads',
		'retrato'    => 'Mudança detectada',
		'agente'     => 'Agente',
		'chat'       => 'Registrado pelo chat',
	);
}

add_action( 'init', function () {
	register_post_type(
		'dmads_event',
		array(
			'label'        => 'Histórico Ads',
			'public'       => false,
			'show_ui'      => false,
			'show_in_rest' => false,
			'rewrite'      => false,
			'query_var'    => false,
			'supports'     => array( 'title', 'editor' ),
		)
	);
} );

function dmads_event_to_array( $post ) {
	$id      = (int) $post->ID;
	$details = json_decode( (string) get_post_meta( $id, '_dmads_details', true ), true );
	return array(
		'id'          => $id,
		// O WordPress guarda ">" como "&gt;"; a tela escapa de novo, então devolvemos o texto puro.
		'title'       => html_entity_decode( (string) $post->post_title, ENT_QUOTES, 'UTF-8' ),
		'description' => html_entity_decode( (string) $post->post_content, ENT_QUOTES, 'UTF-8' ),
		'client'      => (string) get_post_meta( $id, '_dmads_client', true ),
		'cid'         => (string) get_post_meta( $id, '_dmads_cid', true ),
		'type'        => (string) get_post_meta( $id, '_dmads_type', true ),
		'source'      => (string) get_post_meta( $id, '_dmads_source', true ),
		'at'          => (string) get_post_meta( $id, '_dmads_at', true ),
		'expected'    => html_entity_decode( (string) get_post_meta( $id, '_dmads_expected', true ), ENT_QUOTES, 'UTF-8' ),
		'effect'      => html_entity_decode( (string) get_post_meta( $id, '_dmads_effect', true ), ENT_QUOTES, 'UTF-8' ),
		'important'   => (bool) get_post_meta( $id, '_dmads_important', true ),
		'alert_key'   => (string) get_post_meta( $id, '_dmads_alert_key', true ),
		'ack'         => (string) get_post_meta( $id, '_dmads_ack', true ),
		'details'     => is_array( $details ) ? $details : null,
		'key'         => (string) get_post_meta( $id, '_dmads_key', true ),
	);
}

function dmads_event_find_by_key( $key ) {
	if ( '' === (string) $key ) {
		return 0;
	}
	$ids = get_posts( array(
		'post_type'      => 'dmads_event',
		'post_status'    => 'any',
		'posts_per_page' => 1,
		'fields'         => 'ids',
		'meta_key'       => '_dmads_key',   // phpcs:ignore WordPress.DB.SlowDBQuery
		'meta_value'     => (string) $key,  // phpcs:ignore WordPress.DB.SlowDBQuery
		'no_found_rows'  => true,
	) );
	return $ids ? (int) $ids[0] : 0;
}

/** Descobre o ID da conta pelo nome do cliente (saldos e último relatório). */
function dmads_client_cid( $client ) {
	$client = trim( (string) $client );
	if ( '' === $client || 'Geral' === $client ) {
		return '';
	}
	foreach ( dmads_balances_all() as $acc ) {
		if ( 0 === strcasecmp( $acc['name'], $client ) ) {
			return $acc['cid'];
		}
	}
	$r = dmads_get_report( '' );
	if ( $r && ! empty( $r['clients'] ) ) {
		foreach ( $r['clients'] as $c ) {
			if ( isset( $c['name'] ) && 0 === strcasecmp( $c['name'], $client ) ) {
				return dmads_cid( isset( $c['account'] ) ? $c['account'] : '' );
			}
		}
	}
	return '';
}

/**
 * Cria um registro no histórico. Com "key", não duplica (devolve o existente).
 *
 * @return array|WP_Error ['event' => ..., 'created' => bool]
 */
function dmads_event_add( $e ) {
	$e     = (array) $e;
	$title = isset( $e['title'] ) ? sanitize_text_field( $e['title'] ) : '';
	if ( '' === $title ) {
		return new WP_Error( 'dmads_event_title', 'Descreva a intervenção em uma frase.', array( 'status' => 400 ) );
	}
	$key = isset( $e['key'] ) ? sanitize_text_field( $e['key'] ) : '';
	if ( $key && ( $found = dmads_event_find_by_key( $key ) ) ) {
		return array(
			'event'   => dmads_event_to_array( get_post( $found ) ),
			'created' => false,
		);
	}
	$types   = dmads_event_types();
	$sources = dmads_event_sources();
	$client  = isset( $e['client'] ) && '' !== trim( (string) $e['client'] ) ? sanitize_text_field( $e['client'] ) : 'Geral';
	$cid     = isset( $e['account'] ) ? dmads_cid( $e['account'] ) : ( isset( $e['cid'] ) ? dmads_cid( $e['cid'] ) : '' );
	if ( '' === $cid ) {
		$cid = dmads_client_cid( $client );
	}
	$at = isset( $e['at'] ) ? dmads_parse_local_datetime( $e['at'] ) : null;
	if ( null === $at ) {
		$at = dmads_now_local();
	}

	$id = wp_insert_post( array(
		'post_type'    => 'dmads_event',
		'post_status'  => 'private',
		'post_title'   => $title,
		'post_content' => isset( $e['description'] ) ? sanitize_textarea_field( $e['description'] ) : '',
	), true );
	if ( is_wp_error( $id ) ) {
		return $id;
	}
	$meta = array(
		'_dmads_client'    => $client,
		'_dmads_cid'       => $cid,
		'_dmads_type'      => ( isset( $e['type'] ) && isset( $types[ $e['type'] ] ) ) ? $e['type'] : 'outro',
		'_dmads_source'    => ( isset( $e['source'] ) && isset( $sources[ $e['source'] ] ) ) ? $e['source'] : 'manual',
		'_dmads_at'        => $at,
		'_dmads_expected'  => isset( $e['expected'] ) ? sanitize_textarea_field( $e['expected'] ) : '',
		'_dmads_effect'    => isset( $e['effect'] ) ? sanitize_textarea_field( $e['effect'] ) : '',
		'_dmads_important' => ! empty( $e['important'] ) ? 1 : 0,
		'_dmads_alert_key' => isset( $e['alert_key'] ) ? sanitize_text_field( $e['alert_key'] ) : '',
		'_dmads_ack'       => isset( $e['ack'] ) && in_array( $e['ack'], array( 'resolvido', 'ciente' ), true ) ? $e['ack'] : '',
		'_dmads_key'       => $key,
	);
	foreach ( $meta as $k => $v ) {
		update_post_meta( $id, $k, $v );
	}
	if ( isset( $e['details'] ) && is_array( $e['details'] ) ) {
		update_post_meta( $id, '_dmads_details', wp_slash( wp_json_encode( $e['details'], JSON_UNESCAPED_UNICODE ) ) );
	}
	return array(
		'event'   => dmads_event_to_array( get_post( $id ) ),
		'created' => true,
	);
}

function dmads_event_update( $id, $f ) {
	$post = get_post( (int) $id );
	if ( ! $post || 'dmads_event' !== $post->post_type ) {
		return new WP_Error( 'dmads_event_404', 'Registro não encontrado.', array( 'status' => 404 ) );
	}
	$f     = (array) $f;
	$types = dmads_event_types();
	$arr   = array();
	if ( isset( $f['title'] ) && '' !== trim( $f['title'] ) ) {
		$arr['post_title'] = sanitize_text_field( $f['title'] );
	}
	if ( isset( $f['description'] ) ) {
		$arr['post_content'] = sanitize_textarea_field( $f['description'] );
	}
	if ( $arr ) {
		$arr['ID'] = $post->ID;
		wp_update_post( $arr );
	}
	foreach ( array( 'expected', 'effect' ) as $k ) {
		if ( isset( $f[ $k ] ) ) {
			update_post_meta( $post->ID, '_dmads_' . $k, sanitize_textarea_field( $f[ $k ] ) );
		}
	}
	if ( isset( $f['type'] ) && isset( $types[ $f['type'] ] ) ) {
		update_post_meta( $post->ID, '_dmads_type', $f['type'] );
	}
	if ( isset( $f['important'] ) ) {
		update_post_meta( $post->ID, '_dmads_important', $f['important'] ? 1 : 0 );
	}
	if ( isset( $f['at'] ) && ( $at = dmads_parse_local_datetime( $f['at'] ) ) ) {
		update_post_meta( $post->ID, '_dmads_at', $at );
	}
	if ( isset( $f['client'] ) ) {
		$client = '' === trim( $f['client'] ) ? 'Geral' : sanitize_text_field( $f['client'] );
		update_post_meta( $post->ID, '_dmads_client', $client );
		update_post_meta( $post->ID, '_dmads_cid', dmads_client_cid( $client ) );
	}
	return dmads_event_to_array( get_post( $post->ID ) );
}

/**
 * Lista registros. Filtros: client (nome; "Geral" = sem conta), cid, type, source, since, until (AAAA-MM-DD),
 * important (bool), limit (padrão 200).
 */
function dmads_events_list( $args = array() ) {
	$args = (array) $args;
	$meta = array();
	if ( ! empty( $args['client'] ) ) {
		$meta[] = array( 'key' => '_dmads_client', 'value' => sanitize_text_field( $args['client'] ) );
	}
	if ( ! empty( $args['cid'] ) ) {
		$meta[] = array( 'key' => '_dmads_cid', 'value' => dmads_cid( $args['cid'] ) );
	}
	foreach ( array( 'type', 'source' ) as $k ) {
		if ( ! empty( $args[ $k ] ) ) {
			$meta[] = array( 'key' => '_dmads_' . $k, 'value' => sanitize_key( $args[ $k ] ) );
		}
	}
	if ( ! empty( $args['since'] ) && preg_match( '/^\d{4}-\d{2}-\d{2}/', $args['since'] ) ) {
		$meta[] = array( 'key' => '_dmads_at', 'value' => substr( $args['since'], 0, 10 ), 'compare' => '>=' );
	}
	if ( ! empty( $args['until'] ) && preg_match( '/^\d{4}-\d{2}-\d{2}/', $args['until'] ) ) {
		$meta[] = array( 'key' => '_dmads_at', 'value' => substr( $args['until'], 0, 10 ) . ' 23:59', 'compare' => '<=' );
	}
	if ( ! empty( $args['important'] ) ) {
		$meta[] = array( 'key' => '_dmads_important', 'value' => '1' );
	}
	$q = array(
		'post_type'      => 'dmads_event',
		'post_status'    => 'any',
		'posts_per_page' => isset( $args['limit'] ) ? max( 1, min( 1000, (int) $args['limit'] ) ) : 200,
		'no_found_rows'  => true,
		'meta_key'       => '_dmads_at', // phpcs:ignore WordPress.DB.SlowDBQuery
		'orderby'        => 'meta_value',
		'order'          => 'DESC',
	);
	if ( $meta ) {
		$q['meta_query'] = $meta; // phpcs:ignore WordPress.DB.SlowDBQuery
	}
	return array_map( 'dmads_event_to_array', get_posts( $q ) );
}

/* ---------------------------------------------------------------------
 * Alertas tratados
 * ------------------------------------------------------------------ */

/** Chave estável de um alerta: a que o agente mandou, ou o título normalizado. */
function dmads_alert_key( $alert ) {
	if ( ! empty( $alert['key'] ) ) {
		return sanitize_title( $alert['key'] );
	}
	return 't-' . substr( md5( dmads_task_key( isset( $alert['client'] ) ? $alert['client'] : '', isset( $alert['title'] ) ? $alert['title'] : '' ) ), 0, 12 );
}

function dmads_alert_ack( $p ) {
	$p   = (array) $p;
	$key = isset( $p['key'] ) ? sanitize_title( $p['key'] ) : '';
	$ack = isset( $p['ack'] ) && in_array( $p['ack'], array( 'resolvido', 'ciente' ), true ) ? $p['ack'] : '';
	if ( '' === $key || '' === $ack ) {
		return new WP_Error( 'dmads_ack', 'Alerta ou ação inválida.', array( 'status' => 400 ) );
	}
	$title = isset( $p['title'] ) ? trim( wp_strip_all_tags( $p['title'] ) ) : 'Alerta';
	$note  = isset( $p['note'] ) ? trim( (string) $p['note'] ) : '';
	$date  = isset( $p['report_date'] ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $p['report_date'] ) ? $p['report_date'] : '';
	return dmads_event_add( array(
		'title'       => ( 'resolvido' === $ack ? 'Resolvido: ' : 'Ciente: ' ) . $title,
		'description' => trim( ( isset( $p['body'] ) ? wp_strip_all_tags( $p['body'] ) : '' ) . ( $note ? "\nO que foi feito: " . $note : '' ) ),
		'client'      => isset( $p['client'] ) ? $p['client'] : 'Geral',
		'type'        => 'alerta',
		'source'      => 'alerta',
		'alert_key'   => $key,
		'ack'         => $ack,
		'expected'    => $note,
		'key'         => 'alerta:' . $key . ':' . ( $date ? $date : wp_date( 'Y-m-d' ) ),
		'details'     => array( 'report_date' => $date ),
	) );
}

/** Último tratamento de cada alerta (chave => evento), dos últimos 60 dias. */
function dmads_alert_acks() {
	$out = array();
	foreach ( dmads_events_list( array( 'source' => 'alerta', 'since' => wp_date( 'Y-m-d', time() - 60 * DAY_IN_SECONDS ), 'limit' => 500 ) ) as $ev ) {
		if ( $ev['alert_key'] && ! isset( $out[ $ev['alert_key'] ] ) ) {
			$out[ $ev['alert_key'] ] = array(
				'ack'  => $ev['ack'],
				'at'   => $ev['at'],
				'note' => $ev['expected'],
				'id'   => $ev['id'],
			);
		}
	}
	return $out;
}

/* ---------------------------------------------------------------------
 * Retratos diários das contas e detecção de mudanças
 * ------------------------------------------------------------------ */

function dmads_snapshots_all() {
	$s = get_option( 'dmads_snapshots', array() );
	return is_array( $s ) ? $s : array();
}

function dmads_snapshot_get( $cid ) {
	$all = dmads_snapshots_all();
	$cid = dmads_cid( $cid );
	return isset( $all[ $cid ]['current'] ) ? $all[ $cid ]['current'] : null;
}

/** Normaliza o retrato enviado pelo agente (só o que interessa comparar e exibir). */
function dmads_snapshot_clean( $s ) {
	$txt   = function ( $v ) {
		return sanitize_text_field( is_scalar( $v ) ? (string) $v : '' );
	};
	$list  = function ( $v ) use ( $txt ) {
		$o = array();
		foreach ( (array) $v as $x ) {
			if ( is_scalar( $x ) && '' !== trim( (string) $x ) ) {
				$o[] = $txt( $x );
			}
		}
		sort( $o );
		return array_values( array_unique( $o ) );
	};
	$camps = array();
	foreach ( (array) ( isset( $s['campaigns'] ) ? $s['campaigns'] : array() ) as $c ) {
		$c = (array) $c;
		if ( empty( $c['name'] ) ) {
			continue;
		}
		$camps[] = array(
			'name'           => $txt( $c['name'] ),
			'status'         => $txt( isset( $c['status'] ) ? $c['status'] : '' ),
			'primary_status' => $txt( isset( $c['primary_status'] ) ? $c['primary_status'] : '' ),
			'status_reasons' => $txt( isset( $c['status_reasons'] ) ? $c['status_reasons'] : '' ),
			'bidding'        => $txt( isset( $c['bidding'] ) ? $c['bidding'] : '' ),
			'target'         => $txt( isset( $c['target'] ) ? $c['target'] : '' ),
			'budget'         => isset( $c['budget'] ) && is_numeric( $c['budget'] ) ? round( (float) $c['budget'], 2 ) : null,
			'networks'       => $txt( isset( $c['networks'] ) ? $c['networks'] : '' ),
			'geo_mode'       => $txt( isset( $c['geo_mode'] ) ? $c['geo_mode'] : '' ),
			'schedule'       => $list( isset( $c['schedule'] ) ? $c['schedule'] : array() ),
			'locations'      => $list( isset( $c['locations'] ) ? $c['locations'] : array() ),
		);
	}
	usort( $camps, function ( $a, $b ) {
		return strcasecmp( $a['name'], $b['name'] );
	} );
	$dow = array();
	foreach ( (array) ( isset( $s['dow_hour'] ) ? $s['dow_hour'] : array() ) as $r ) {
		if ( is_array( $r ) && count( $r ) >= 5 ) {
			$dow[] = array( (int) $r[0], (int) $r[1], (float) $r[2], (float) $r[3], (float) $r[4] );
		}
	}
	$geo = array();
	foreach ( array_slice( (array) ( isset( $s['geo'] ) ? $s['geo'] : array() ), 0, 30 ) as $g ) {
		$g     = (array) $g;
		$geo[] = array(
			'name'     => $txt( isset( $g['name'] ) ? $g['name'] : '' ),
			'clicks'   => (float) ( isset( $g['clicks'] ) ? $g['clicks'] : 0 ),
			'cost'     => (float) ( isset( $g['cost'] ) ? $g['cost'] : 0 ),
			'conv'     => (float) ( isset( $g['conv'] ) ? $g['conv'] : 0 ),
			'targeted' => isset( $g['targeted'] ) ? (bool) $g['targeted'] : null,
		);
	}
	$conv = array();
	foreach ( (array) ( isset( $s['conversions'] ) ? $s['conversions'] : array() ) as $c ) {
		$c      = (array) $c;
		$conv[] = array(
			'name'     => $txt( isset( $c['name'] ) ? $c['name'] : '' ),
			'counting' => $txt( isset( $c['counting'] ) ? $c['counting'] : '' ),
			'primary'  => ! empty( $c['primary'] ),
			'status'   => $txt( isset( $c['status'] ) ? $c['status'] : '' ),
		);
	}
	usort( $conv, function ( $a, $b ) {
		return strcasecmp( $a['name'], $b['name'] );
	} );
	return array(
		'date'        => isset( $s['date'] ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $s['date'] ) ? $s['date'] : wp_date( 'Y-m-d' ),
		'client'      => $txt( isset( $s['client'] ) ? $s['client'] : '' ),
		'campaigns'   => $camps,
		'dow_hour'    => $dow,
		'geo'         => $geo,
		'conversions' => $conv,
	);
}

/** Compara dois retratos e devolve as mudanças (para virar registros no histórico). */
function dmads_snapshot_diff( $old, $new ) {
	$changes = array();
	$by      = function ( $snap ) {
		$m = array();
		foreach ( $snap['campaigns'] as $c ) {
			$m[ $c['name'] ] = $c;
		}
		return $m;
	};
	$o       = $by( $old );
	$n       = $by( $new );
	$labels  = array(
		'status'   => array( 'Status', 'estrutura' ),
		'bidding'  => array( 'Estratégia de lance', 'lance_orcamento' ),
		'target'   => array( 'Meta de lance', 'lance_orcamento' ),
		'budget'   => array( 'Orçamento diário', 'lance_orcamento' ),
		'networks' => array( 'Redes', 'estrutura' ),
		'geo_mode' => array( 'Opção de segmentação de local', 'locais' ),
	);
	foreach ( $n as $name => $c ) {
		if ( ! isset( $o[ $name ] ) ) {
			$changes[] = array( 'type' => 'estrutura', 'campaign' => $name, 'title' => 'Campanha nova: ' . $name, 'before' => '', 'after' => $c['status'] );
			continue;
		}
		$p = $o[ $name ];
		foreach ( $labels as $f => $l ) {
			$a = 'budget' === $f ? ( null === $p[ $f ] ? '' : number_format( (float) $p[ $f ], 2, ',', '.' ) ) : (string) $p[ $f ];
			$b = 'budget' === $f ? ( null === $c[ $f ] ? '' : number_format( (float) $c[ $f ], 2, ',', '.' ) ) : (string) $c[ $f ];
			if ( $a !== $b ) {
				$changes[] = array( 'type' => $l[1], 'campaign' => $name, 'title' => $l[0] . ' alterado em ' . $name, 'before' => $a, 'after' => $b );
			}
		}
		foreach ( array( 'schedule' => array( 'Programação de anúncios alterada em ', 'programacao' ), 'locations' => array( 'Locais alterados em ', 'locais' ) ) as $f => $l ) {
			// Locais de campanhas pausadas podem vir de fora do retrato (contas com milhares de locais).
			// Só compara locais quando a campanha está ativa nos dois retratos, para não registrar mudança falsa.
			if ( 'locations' === $f && ( 'ENABLED' !== strtoupper( $p['status'] ) || 'ENABLED' !== strtoupper( $c['status'] ) ) ) {
				continue;
			}
			$added   = array_values( array_diff( $c[ $f ], $p[ $f ] ) );
			$removed = array_values( array_diff( $p[ $f ], $c[ $f ] ) );
			if ( $added || $removed ) {
				$changes[] = array(
					'type'     => $l[1],
					'campaign' => $name,
					'title'    => $l[0] . $name,
					'before'   => implode( '; ', $p[ $f ] ),
					'after'    => implode( '; ', $c[ $f ] ),
					'added'    => $added,
					'removed'  => $removed,
				);
			}
		}
	}
	foreach ( $o as $name => $c ) {
		if ( ! isset( $n[ $name ] ) ) {
			$changes[] = array( 'type' => 'estrutura', 'campaign' => $name, 'title' => 'Campanha removida ou renomeada: ' . $name, 'before' => $c['status'], 'after' => '' );
		}
	}
	$co = array();
	foreach ( $old['conversions'] as $c ) {
		$co[ $c['name'] ] = $c['counting'] . '|' . ( $c['primary'] ? 'principal' : 'secundária' ) . '|' . $c['status'];
	}
	foreach ( $new['conversions'] as $c ) {
		$now = $c['counting'] . '|' . ( $c['primary'] ? 'principal' : 'secundária' ) . '|' . $c['status'];
		if ( ! isset( $co[ $c['name'] ] ) ) {
			if ( $old['conversions'] ) {
				$changes[] = array( 'type' => 'rastreamento', 'campaign' => '', 'title' => 'Ação de conversão nova: ' . $c['name'], 'before' => '', 'after' => str_replace( '|', ', ', $now ) );
			}
		} elseif ( $co[ $c['name'] ] !== $now ) {
			$changes[] = array( 'type' => 'rastreamento', 'campaign' => '', 'title' => 'Conversão alterada: ' . $c['name'], 'before' => str_replace( '|', ', ', $co[ $c['name'] ] ), 'after' => str_replace( '|', ', ', $now ) );
		}
	}
	return $changes;
}

/**
 * Salva o retrato de uma conta, compara com o anterior e grava as mudanças no histórico.
 *
 * @return array|WP_Error
 */
function dmads_snapshot_save( $s ) {
	$s   = (array) $s;
	$cid = dmads_cid( isset( $s['account'] ) ? $s['account'] : '' );
	if ( 10 !== strlen( $cid ) ) {
		return new WP_Error( 'dmads_snapshot_cid', 'Informe "account" com o ID da conta.', array( 'status' => 400 ) );
	}
	$new  = dmads_snapshot_clean( $s );
	$all  = dmads_snapshots_all();
	$prev = isset( $all[ $cid ]['current'] ) ? $all[ $cid ]['current'] : null;
	$out  = array( 'account' => dmads_cid_display( $cid ), 'baseline' => null === $prev, 'changes' => 0 );

	if ( $prev && $prev['date'] !== $new['date'] ) {
		foreach ( dmads_snapshot_diff( $prev, $new ) as $ch ) {
			$desc = 'Antes: ' . ( '' === $ch['before'] ? '—' : $ch['before'] ) . "\nDepois: " . ( '' === $ch['after'] ? '—' : $ch['after'] );
			$res  = dmads_event_add( array(
				'title'       => $ch['title'],
				'description' => $desc,
				'client'      => '' !== $new['client'] ? $new['client'] : ( '' !== $prev['client'] ? $prev['client'] : 'Geral' ),
				'cid'         => $cid,
				'type'        => $ch['type'],
				'source'      => 'retrato',
				'at'          => $new['date'] . ' 00:00',
				'important'   => in_array( $ch['type'], array( 'programacao', 'locais', 'lance_orcamento', 'rastreamento' ), true ),
				'key'         => 'retrato:' . $cid . ':' . $new['date'] . ':' . md5( $ch['title'] . $ch['after'] ),
				'details'     => $ch,
			) );
			if ( ! is_wp_error( $res ) && $res['created'] ) {
				++$out['changes'];
			}
		}
	}
	if ( ! $prev || $prev['date'] !== $new['date'] ) {
		$all[ $cid ]['previous'] = $prev;
	}
	$all[ $cid ]['current'] = $new;
	update_option( 'dmads_snapshots', $all, false );
	return $out;
}

/* ---------------------------------------------------------------------
 * Ganchos: Kanban concluído e recarga viram registro
 * ------------------------------------------------------------------ */

add_action( 'dmads_task_done', function ( $task ) {
	dmads_event_add( array(
		'title'       => $task['title'],
		'description' => $task['description'],
		'client'      => '' !== $task['client'] ? $task['client'] : 'Geral',
		'type'        => 'outro',
		'source'      => 'kanban',
		'important'   => 'alta' === $task['priority'],
		'key'         => 'kanban:' . $task['id'],
	) );
} );

/** Título da recarga no Histórico: valor, forma de pagamento e observação. */
function dmads_topup_event_title( $topup ) {
	$extra = array_filter( array( isset( $topup['method'] ) ? $topup['method'] : '', isset( $topup['note'] ) ? $topup['note'] : '' ) );
	return 'Recarga de ' . dmads_money_br( $topup['amount'] ) . ( $extra ? ' (' . implode( ' · ', $extra ) . ')' : '' );
}

add_action( 'dmads_balance_topup_changed', function ( $view, $topup ) {
	$id = dmads_event_find_by_key( 'recarga:' . $view['cid'] . ':' . $topup['at'] . ':' . $topup['amount'] );
	if ( $id ) {
		wp_update_post( array( 'ID' => $id, 'post_title' => dmads_topup_event_title( $topup ) ) );
	}
}, 10, 2 );

add_action( 'dmads_balance_topup', function ( $view, $topup ) {
	dmads_event_add( array(
		'title'       => dmads_topup_event_title( $topup ),
		'description' => ! empty( $topup['gid'] ) ? 'Crédito identificado automaticamente no Google Ads.' : '',
		'client' => '' !== $view['name'] ? $view['name'] : 'Geral',
		'cid'    => $view['cid'],
		'type'   => 'faturamento',
		'source' => 'recarga',
		'at'     => $topup['at'],
		'key'    => 'recarga:' . $view['cid'] . ':' . $topup['at'] . ':' . $topup['amount'],
	) );
}, 10, 2 );

/* ---------------------------------------------------------------------
 * API REST (tela do painel)
 * ------------------------------------------------------------------ */

add_action( 'rest_api_init', function () {
	$admin = function () {
		return current_user_can( DMADS_CAP );
	};
	$wrap  = function ( $res ) {
		return is_wp_error( $res ) ? $res : rest_ensure_response( $res );
	};
	register_rest_route( 'dmarts-ads/v1', '/events', array(
		array(
			'methods'             => WP_REST_Server::READABLE,
			'permission_callback' => $admin,
			'callback'            => function ( WP_REST_Request $r ) {
				return rest_ensure_response( dmads_events_list( $r->get_params() ) );
			},
		),
		array(
			'methods'             => WP_REST_Server::CREATABLE,
			'permission_callback' => $admin,
			'callback'            => function ( WP_REST_Request $r ) use ( $wrap ) {
				$p = (array) $r->get_json_params();
				unset( $p['key'] );
				$p['source'] = 'manual';
				return $wrap( dmads_event_add( $p ) );
			},
		),
	) );
	register_rest_route( 'dmarts-ads/v1', '/events/(?P<id>\d+)', array(
		array(
			'methods'             => 'PATCH, POST, PUT',
			'permission_callback' => $admin,
			'callback'            => function ( WP_REST_Request $r ) use ( $wrap ) {
				return $wrap( dmads_event_update( (int) $r['id'], (array) $r->get_json_params() ) );
			},
		),
		array(
			'methods'             => WP_REST_Server::DELETABLE,
			'permission_callback' => $admin,
			'callback'            => function ( WP_REST_Request $r ) {
				$post = get_post( (int) $r['id'] );
				if ( ! $post || 'dmads_event' !== $post->post_type ) {
					return new WP_Error( 'dmads_event_404', 'Registro não encontrado.', array( 'status' => 404 ) );
				}
				wp_delete_post( $post->ID, true );
				return rest_ensure_response( array( 'deleted' => true ) );
			},
		),
	) );
	register_rest_route( 'dmarts-ads/v1', '/alerts/ack', array(
		'methods'             => WP_REST_Server::CREATABLE,
		'permission_callback' => $admin,
		'callback'            => function ( WP_REST_Request $r ) use ( $wrap ) {
			return $wrap( dmads_alert_ack( (array) $r->get_json_params() ) );
		},
	) );
} );

/* ---------------------------------------------------------------------
 * Abilities para o agente
 * ------------------------------------------------------------------ */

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
			'annotations'  => array( 'readonly' => $readonly, 'destructive' => false, 'idempotent' => true ),
		);
	};
	$types = array_keys( dmads_event_types() );

	wp_register_ability( 'dmarts-ads/add-events', array(
		'label'               => 'Registrar no histórico',
		'description'         => 'Grava registros no histórico de intervenções. Use para importar alterações feitas no Google Ads (source "google_ads", com "key" única para não duplicar, por exemplo "gads:<data e hora>:<recurso alterado>") e para registros do agente (source "agente"). Campos: client (nome exato do cliente ou "Geral"), account, type (' . implode( ', ', $types ) . '), title, description, at (AAAA-MM-DD HH:MM), source, key, important, expected.',
		'category'            => 'dmarts-ads',
		'input_schema'        => array(
			'type'       => 'object',
			'properties' => array(
				'events' => array(
					'type'  => 'array',
					'items' => array(
						'type'       => 'object',
						'properties' => array(
							'client'      => array( 'type' => 'string' ),
							'account'     => array( 'type' => 'string' ),
							'type'        => array( 'type' => 'string', 'enum' => $types ),
							'title'       => array( 'type' => 'string' ),
							'description' => array( 'type' => 'string' ),
							'at'          => array( 'type' => 'string' ),
							'source'      => array( 'type' => 'string', 'enum' => array( 'google_ads', 'agente' ) ),
							'key'         => array( 'type' => 'string' ),
							'important'   => array( 'type' => 'boolean' ),
							'expected'    => array( 'type' => 'string' ),
						),
						'required'   => array( 'title' ),
					),
				),
			),
			'required'   => array( 'events' ),
		),
		'execute_callback'    => function ( $input ) {
			$created = 0;
			$skipped = 0;
			$errors  = array();
			foreach ( (array) $input['events'] as $e ) {
				$e = (array) $e;
				if ( ! isset( $e['source'] ) || ! in_array( $e['source'], array( 'google_ads', 'agente' ), true ) ) {
					$e['source'] = 'agente';
				}
				$res = dmads_event_add( $e );
				if ( is_wp_error( $res ) ) {
					$errors[] = $res->get_error_message();
				} elseif ( $res['created'] ) {
					++$created;
				} else {
					++$skipped;
				}
			}
			return array( 'created' => $created, 'skipped_duplicates' => $skipped, 'errors' => $errors );
		},
		'permission_callback' => $can,
		'meta'                => $meta( false ),
	) );

	wp_register_ability( 'dmarts-ads/list-events', array(
		'label'               => 'Ler o histórico',
		'description'         => 'Lista o histórico de intervenções, do mais recente para o mais antigo. Filtros opcionais: client (nome; "Geral" para registros sem conta), type, source (manual, alerta, kanban, recarga, google_ads, retrato, agente), since e until (AAAA-MM-DD), important, limit. Alertas tratados pelo César vêm com source "alerta", alert_key e ack (resolvido/ciente).',
		'category'            => 'dmarts-ads',
		'input_schema'        => array(
			'type'                 => 'object',
			'properties'           => array(
				'client'    => array( 'type' => 'string' ),
				'type'      => array( 'type' => 'string' ),
				'source'    => array( 'type' => 'string' ),
				'since'     => array( 'type' => 'string' ),
				'until'     => array( 'type' => 'string' ),
				'important' => array( 'type' => 'boolean' ),
				'limit'     => array( 'type' => 'integer' ),
			),
			'additionalProperties' => false,
			'default'              => array(),
		),
		'execute_callback'    => function ( $input ) {
			return array( 'events' => dmads_events_list( (array) $input ) );
		},
		'permission_callback' => $can,
		'meta'                => $meta( true ),
	) );

	wp_register_ability( 'dmarts-ads/set-event-effect', array(
		'label'               => 'Gravar o efeito de uma intervenção',
		'description'         => 'Grava no registro do histórico o efeito medido de uma intervenção (comparação antes/depois), por exemplo "7 dias antes vs. 7 dias depois: CPA R$ 120 → R$ 98 (−18%), conversões 10 → 13".',
		'category'            => 'dmarts-ads',
		'input_schema'        => array(
			'type'       => 'object',
			'properties' => array(
				'id'     => array( 'type' => 'integer' ),
				'effect' => array( 'type' => 'string' ),
			),
			'required'   => array( 'id', 'effect' ),
		),
		'execute_callback'    => function ( $input ) {
			return dmads_event_update( (int) $input['id'], array( 'effect' => (string) $input['effect'] ) );
		},
		'permission_callback' => $can,
		'meta'                => $meta( false ),
	) );

	wp_register_ability( 'dmarts-ads/save-snapshots', array(
		'label'               => 'Salvar o retrato das contas',
		'description'         => 'Salva o retrato diário de cada conta (configuração das campanhas, programação, locais, conversões, desempenho por dia da semana×hora e por cidade). O painel compara com o retrato anterior e grava sozinho no histórico o que mudou (programação, locais, lance, orçamento, status, redes, conversões). Cada item: {client, account, date, campaigns:[{name, status, primary_status, status_reasons, bidding, target, budget (número), networks, geo_mode, schedule:["Seg 07:00-12:30 (+20%)"], locations:["São Paulo, SP (incluído)", "Raio 15 km: Rua X, São Paulo"]}] (em campanhas PAUSED, locations pode ir vazio: o painel só compara locais de campanhas ativas), dow_hour:[[dia 0=seg..6=dom, hora, cliques, custo, conversões]], geo:[{name, clicks, cost, conv, targeted}], conversions:[{name, counting, primary, status}]}.',
		'category'            => 'dmarts-ads',
		'input_schema'        => array(
			'type'       => 'object',
			'properties' => array(
				'snapshots' => array( 'type' => 'array', 'items' => array( 'type' => 'object' ) ),
			),
			'required'   => array( 'snapshots' ),
		),
		'execute_callback'    => function ( $input ) {
			$out = array();
			foreach ( (array) $input['snapshots'] as $s ) {
				$res   = dmads_snapshot_save( (array) $s );
				$out[] = is_wp_error( $res ) ? array( 'error' => $res->get_error_message() ) : $res;
			}
			return array( 'results' => $out );
		},
		'permission_callback' => $can,
		'meta'                => $meta( false ),
	) );
} );
