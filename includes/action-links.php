<?php
/**
 * Botões de ação: abrem a tela certa para resolver um alerta ou um cartão do Kanban
 * (Google Ads da conta do cliente, ou uma tela do painel). Usado no relatório, no Kanban e no e-mail.
 *
 * O agente pode indicar a ação ({"type": "...", "campaign": "...", "label": "..."}); sem isso,
 * o painel deduz pelo texto (chave, título e corpo).
 *
 * @package DMArtsAds
 */

defined( 'ABSPATH' ) || exit;

/** Tipos de ação: rótulo do botão e destino (caminho no Google Ads ou tela do painel). */
function dmads_action_types() {
	return array(
		'credito'     => array( 'label' => 'Adicionar crédito', 'path' => '/aw/billing/summary' ),
		'orcamento'   => array( 'label' => 'Alterar orçamento', 'path' => '/aw/campaigns' ),
		'pausar'      => array( 'label' => 'Pausar campanha', 'path' => '/aw/campaigns' ),
		'campanhas'   => array( 'label' => 'Abrir campanhas', 'path' => '/aw/campaigns' ),
		'lances'      => array( 'label' => 'Ajustar lances', 'path' => '/aw/campaigns' ),
		'conversoes'  => array( 'label' => 'Ver conversões', 'path' => '/aw/conversions/all' ),
		'locais'      => array( 'label' => 'Ajustar locais', 'path' => '/aw/locations' ),
		'programacao' => array( 'label' => 'Ajustar programação', 'path' => '/aw/adschedule' ),
		'palavras'    => array( 'label' => 'Ver palavras-chave', 'path' => '/aw/keywords' ),
		'termos'      => array( 'label' => 'Ver termos de pesquisa', 'path' => '/aw/keywords/searchterms' ),
		'negativas'   => array( 'label' => 'Adicionar negativas', 'path' => '/aw/keywords/negative' ),
		'anuncios'    => array( 'label' => 'Ver anúncios', 'path' => '/aw/ads' ),
		'cliques'     => array( 'label' => 'Ver cliques do site', 'app' => 'cliques' ),
		'saldos'      => array( 'label' => 'Ver saldos', 'app' => 'saldos' ),
		'ficha'       => array( 'label' => 'Abrir ficha', 'app' => 'contas' ),
		'historico'   => array( 'label' => 'Ver histórico', 'app' => 'historico' ),
	);
}

/** Deduz o tipo de ação pelo texto. Ordem importa: o primeiro que casar vence. */
function dmads_action_infer( $text ) {
	$t     = remove_accents( mb_strtolower( (string) $text ) );
	$t     = preg_replace( '/maximizar (o valor da )?conversoes?|maximizar (o valor da )?conversao/', 'estrategia', $t );
	$rules = array(
		'credito'     => '/saldo|credito|recarga|zerad/',
		'historico'   => '/retrato/',
		'cliques'     => '/cliques-suspeitos|tag-sem-cliques|ponte-planilhas|tag dm arts|tag de cliques|instalar a tag|cliques reais|ips? suspeit|whatsapps? chegaram/',
		'negativas'   => '/negativ/',
		'termos'      => '/termos? de pesquisa|buscas? generica/',
		'programacao' => '/programacao|horario|dia da semana|\\b\\d{1,2}h\\b|madrugada/',
		'locais'      => '/divergencia|locais|local |cidade|raio|segmentacao de local|presenca|regiao|brasil inteiro/',
		'anuncios'    => '/anuncio|reprovad|forca do anuncio|pagina|url final/',
		'palavras'    => '/palavra|keyword|indice de qualidade/',
		'orcamento'   => '/orcamento|limitad|verba/',
		'lances'      => '/lance|cpa desejado|tcpa|troas|cpc maximo|teto de cpc|estrategia/',
		'conversoes'  => '/rastreamento|conversoes|conversao|tag de conversao|gtm|contam como/',
		'pausar'      => '/^pausar|pausar a campanha|pause a campanha/',
		'campanhas'   => '/parou|sem gasto|nao gast|campanha/',
	);
	foreach ( $rules as $type => $re ) {
		if ( preg_match( $re, $t ) ) {
			return $type;
		}
	}
	return '';
}

/** Número da conta (só dígitos) a partir do nome do cliente. */
function dmads_action_client_cid( $client ) {
	static $map = null;
	if ( null === $map ) {
		$map = array();
		if ( function_exists( 'dmads_balances_all' ) ) {
			foreach ( (array) dmads_balances_all() as $cid => $b ) {
				if ( ! empty( $b['name'] ) ) {
					$map[ mb_strtolower( $b['name'] ) ] = preg_replace( '/\D/', '', (string) $cid );
				}
			}
		}
		$r = function_exists( 'dmads_get_report' ) ? dmads_get_report() : null;
		foreach ( (array) ( $r && ! empty( $r['clients'] ) ? $r['clients'] : array() ) as $c ) {
			if ( ! empty( $c['name'] ) && ! empty( $c['account'] ) && ! isset( $map[ mb_strtolower( $c['name'] ) ] ) ) {
				$map[ mb_strtolower( $c['name'] ) ] = preg_replace( '/\D/', '', (string) $c['account'] );
			}
		}
	}
	// Sem dmads_resolve_client aqui: ele lê o Kanban, que usa esta função (laço infinito).
	$norm = function ( $x ) {
		return trim( preg_replace( '/[^a-z0-9]+/', ' ', strtolower( remove_accents( (string) $x ) ) ) );
	};
	$want = $norm( $client );
	if ( '' === $want ) {
		return '';
	}
	foreach ( $map as $name => $cid ) {
		if ( $norm( $name ) === $want ) {
			return $cid;
		}
	}
	foreach ( $map as $name => $cid ) { // parte do nome ("mega", "cgtec").
		if ( false !== strpos( $norm( $name ), $want ) ) {
			return $cid;
		}
	}
	return '';
}

/**
 * Monta a ação de um item (alerta ou cartão).
 *
 * @param array  $item   Com client, key/title/body/description e, opcionalmente, action.
 * @return array|null    ['type','label','url','campaign'] ou null.
 */
function dmads_action_for( $item ) {
	$item  = (array) $item;
	$given = isset( $item['action'] ) && is_array( $item['action'] ) ? $item['action'] : array();
	$types = dmads_action_types();
	$type  = isset( $given['type'] ) && isset( $types[ $given['type'] ] ) ? $given['type'] : '';
	if ( '' === $type ) { // primeiro pelo título (mais preciso); se não der, com a chave e o texto.
		$type = dmads_action_infer( isset( $item['title'] ) ? $item['title'] : '' );
	}
	if ( '' === $type ) {
		$type = dmads_action_infer(
			implode( ' ', array_filter( array(
				isset( $item['key'] ) ? $item['key'] : '',
				isset( $item['title'] ) ? $item['title'] : '',
				isset( $item['body'] ) ? $item['body'] : '',
				isset( $item['description'] ) ? wp_trim_words( $item['description'], 25, '' ) : '',
			) ) )
		);
	}
	if ( '' === $type ) {
		return null;
	}
	$def   = $types[ $type ];
	$label = ! empty( $given['label'] ) ? sanitize_text_field( $given['label'] ) : $def['label'];
	$url   = '';
	if ( ! empty( $given['url'] ) && preg_match( '#^https://(ads\.google\.com|www\.otimizarwebsites\.com\.br)/#', $given['url'] ) ) {
		$url = esc_url_raw( $given['url'] );
	} elseif ( isset( $def['app'] ) ) {
		$url = dmads_app_url( array( 'tela' => $def['app'] ) );
	} else {
		$cid = dmads_action_client_cid( isset( $item['client'] ) ? $item['client'] : '' );
		if ( '' === $cid ) {
			return null;
		}
		$ocids = function_exists( 'dmads_ads_ocids' ) ? dmads_ads_ocids() : array();
		$url   = 'https://ads.google.com' . $def['path'] . '?' . ( ! empty( $ocids[ $cid ] ) ? 'ocid=' . rawurlencode( $ocids[ $cid ] ) : '__e=' . rawurlencode( $cid ) );
	}
	return array(
		'type'     => $type,
		'label'    => $label,
		'url'      => $url,
		'campaign' => isset( $given['campaign'] ) ? sanitize_text_field( $given['campaign'] ) : '',
	);
}

/** Limpa a ação vinda do agente antes de gravar. */
function dmads_action_sanitize( $a ) {
	if ( ! is_array( $a ) ) {
		return array();
	}
	$types = dmads_action_types();
	$out   = array();
	if ( ! empty( $a['type'] ) && isset( $types[ $a['type'] ] ) ) {
		$out['type'] = $a['type'];
	}
	foreach ( array( 'campaign', 'label' ) as $f ) {
		if ( ! empty( $a[ $f ] ) ) {
			$out[ $f ] = substr( sanitize_text_field( $a[ $f ] ), 0, 120 );
		}
	}
	return $out;
}

/**
 * Monta o botão "Resolver com Claude" para um alerta/sugestão/cartão.
 * Retorna array { label, url, eligible } ou null quando não é elegível.
 *
 * Elegível quando:
 *   - Tem apply.code (alteração pronta da GIO) → prompt "aplica a <code>"
 *   - Tem action.type credito → prompt para registrar recarga pelo chat
 *   - Tem action.type de ajuste operacional (orcamento, lances, pausar, palavras, negativas,
 *     termos, anuncios, conversoes, locais, programacao) → prompt para análise + sugestão
 * Não elegível (sem botão): ficha, historico, cliques, saldos, contas, sem action.
 */
function dmads_claude_prompt_for( $item ) {
	$item   = (array) $item;
	$apply  = isset( $item['apply'] ) && is_array( $item['apply'] ) ? $item['apply'] : array();
	$action = isset( $item['action'] ) && is_array( $item['action'] ) ? $item['action'] : array();
	$atype  = isset( $action['type'] ) ? $action['type'] : '';
	$client = isset( $item['client'] ) ? trim( (string) $item['client'] ) : '';
	$title  = trim( (string) ( isset( $item['title'] ) ? $item['title'] : '' ) );
	$body   = trim( (string) ( isset( $item['body'] ) ? $item['body'] : ( isset( $item['description'] ) ? $item['description'] : '' ) ) );
	$camp   = isset( $action['campaign'] ) ? trim( (string) $action['campaign'] ) : '';

	$prompt = '';

	// 1) Alteração pronta da GIO: caminho mais direto — "aplica a <código>".
	if ( ! empty( $apply['code'] ) ) {
		$code = preg_replace( '/[^A-Z0-9\-]/i', '', (string) $apply['code'] );
		if ( '' !== $code ) {
			$prompt = 'Aplica a ' . $code . '.';
		}
	}

	// 2) Recarga de conta: prompt pede valor e data para eu chamar add-balance-topup.
	if ( '' === $prompt && 'credito' === $atype && '' !== $client ) {
		$prompt = 'Registre uma recarga na conta ' . $client . '. Valor: R$ ___; data: ___; forma: ___. '
			. 'Contexto do alerta: ' . ( '' !== $title ? $title : $body ) . '.';
	}

	// 3) Ajuste operacional sem alteração pronta: análise + recomendação.
	$operacional = array( 'orcamento', 'lances', 'pausar', 'palavras', 'negativas', 'termos', 'anuncios', 'conversoes', 'locais', 'programacao' );
	if ( '' === $prompt && in_array( $atype, $operacional, true ) && '' !== $client ) {
		$prompt = 'Sobre o alerta da conta ' . $client . ( '' !== $camp ? ' (campanha ' . $camp . ')' : '' ) . ': '
			. ( '' !== $title ? $title . '. ' : '' )
			. ( '' !== $body ? $body . ' ' : '' )
			. 'Investigue, explique e, se houver alteração pronta aplicável ou puder ajustar com segurança, me diga o que fazer (com "sim" explícito antes de qualquer execução).';
	}

	if ( '' === $prompt ) {
		return null;
	}

	return array(
		'label'    => 'Resolver com Claude',
		'url'      => 'https://claude.ai/new?q=' . rawurlencode( $prompt ),
		'eligible' => true,
		'prompt'   => $prompt,
	);
}
