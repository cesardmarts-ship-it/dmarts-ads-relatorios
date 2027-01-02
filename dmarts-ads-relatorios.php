<?php
/**
 * Plugin Name:       DM Arts — Relatórios Google Ads
 * Description:       Painel de relatórios diários de Google Ads dos clientes, com o tema DM Arts. Recebe os relatórios do agente do Claude pela API REST ou pelo MCP (Abilities API).
 * Version:           1.14.0
 * Requires at least: 6.5
 * Requires PHP:      7.4
 * Author:            DM Arts
 * License:           GPL-2.0-or-later
 * Text Domain:       dmarts-ads
 * Update URI:        https://github.com/cesardmarts-ship-it/dmarts-ads-relatorios
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'DMADS_VERSION', '1.14.0' );
define( 'DMADS_FILE', __FILE__ );
define( 'DMADS_URL', plugin_dir_url( __FILE__ ) );
define( 'DMADS_CAP', 'manage_options' );
define( 'DMADS_MAX_BYTES', 2 * 1024 * 1024 );
// Única origem aceita para atualizações. Fixa no código: nenhuma ação aceita outra URL.
define( 'DMADS_REPO', 'https://github.com/cesardmarts-ship-it/dmarts-ads-relatorios/' );

/* -------------------------------------------------------------------------
 * Atualizações pelo GitHub (biblioteca plugin-update-checker, MIT).
 * O WordPress mostra as versões novas do branch "main" como atualização normal.
 * ---------------------------------------------------------------------- */

require_once __DIR__ . '/lib/plugin-update-checker/plugin-update-checker.php';

function dmads_update_checker() {
	static $puc = null;
	if ( null === $puc && class_exists( '\YahnisElsts\PluginUpdateChecker\v6\PucFactory' ) ) {
		$puc = \YahnisElsts\PluginUpdateChecker\v6\PucFactory::buildUpdateChecker( DMADS_REPO, DMADS_FILE, 'dmarts-ads-relatorios' );
		$puc->setBranch( 'main' );
	}
	return $puc;
}
dmads_update_checker();

/**
 * Procura uma versão nova no GitHub e, se houver, instala.
 * Mantém o plugin ativo depois da troca dos arquivos.
 *
 * @return array|WP_Error
 */
function dmads_self_update() {
	$puc = dmads_update_checker();
	if ( ! $puc ) {
		return new WP_Error( 'dmads_no_checker', 'O verificador de atualizações não carregou.' );
	}
	$puc->checkForUpdates();
	$update = $puc->getUpdate();
	if ( ! $update ) {
		return array(
			'updated' => false,
			'version' => DMADS_VERSION,
			'message' => 'O plugin já está na versão mais recente.',
		);
	}

	require_once ABSPATH . 'wp-admin/includes/file.php';
	require_once ABSPATH . 'wp-admin/includes/misc.php';
	require_once ABSPATH . 'wp-admin/includes/plugin.php';
	require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';

	$basename   = plugin_basename( DMADS_FILE );
	$was_active = is_plugin_active( $basename );
	$skin       = new WP_Ajax_Upgrader_Skin();
	$upgrader   = new Plugin_Upgrader( $skin );
	$result     = $upgrader->upgrade( $basename );

	if ( $was_active && ! is_plugin_active( $basename ) ) {
		// O instalador desativa o plugin durante a troca; reativa sem recarregar o código nesta requisição.
		$active = (array) get_option( 'active_plugins', array() );
		if ( ! in_array( $basename, $active, true ) ) {
			$active[] = $basename;
			sort( $active );
			update_option( 'active_plugins', $active );
		}
	}

	if ( is_wp_error( $result ) ) {
		return $result;
	}
	if ( ! $result ) {
		$errors = $skin->get_errors();
		$msg    = ( is_wp_error( $errors ) && $errors->has_errors() ) ? $errors->get_error_message() : 'A atualização não foi concluída.';
		return new WP_Error( 'dmads_update_failed', $msg );
	}

	return array(
		'updated' => true,
		'from'    => DMADS_VERSION,
		'version' => (string) $update->version,
		'message' => 'Plugin atualizado para a versão ' . $update->version . '.',
	);
}

/* -------------------------------------------------------------------------
 * Armazenamento: um post privado (tipo dmads_report) por data.
 * ---------------------------------------------------------------------- */

add_action( 'init', function () {
	register_post_type(
		'dmads_report',
		array(
			'label'           => 'Relatórios Ads',
			'public'          => false,
			'show_ui'         => false,
			'show_in_rest'    => false,
			'rewrite'         => false,
			'query_var'       => false,
			'capability_type' => 'post',
			'supports'        => array( 'title' ),
		)
	);
} );

/**
 * Valida e salva um relatório. Um relatório por data: salvar de novo a mesma data substitui.
 *
 * @param mixed $report Array (ou string JSON) no formato do relatório.
 * @return array|WP_Error Dados do relatório salvo.
 */
function dmads_save_report( $report ) {
	if ( is_string( $report ) ) {
		if ( strlen( $report ) > DMADS_MAX_BYTES ) {
			return new WP_Error( 'dmads_too_big', 'O relatório passa de 2 MB.', array( 'status' => 413 ) );
		}
		$report = json_decode( $report, true );
	}
	if ( ! is_array( $report ) ) {
		return new WP_Error( 'dmads_invalid', 'Envie o relatório em JSON válido.', array( 'status' => 400 ) );
	}
	$date = isset( $report['date'] ) ? (string) $report['date'] : '';
	if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
		return new WP_Error( 'dmads_invalid_date', 'Informe "date" no formato AAAA-MM-DD.', array( 'status' => 400 ) );
	}
	if ( empty( $report['clients'] ) || ! is_array( $report['clients'] ) ) {
		return new WP_Error( 'dmads_no_clients', 'O relatório precisa de uma lista "clients".', array( 'status' => 400 ) );
	}

	$json = wp_json_encode( $report, JSON_UNESCAPED_UNICODE );
	if ( false === $json || strlen( $json ) > DMADS_MAX_BYTES ) {
		return new WP_Error( 'dmads_too_big', 'O relatório passa de 2 MB.', array( 'status' => 413 ) );
	}

	$existing = dmads_find_post_id( $date );
	$postarr  = array(
		'post_type'   => 'dmads_report',
		'post_status' => 'private',
		'post_title'  => 'Relatório ' . $date,
	);
	if ( $existing ) {
		$postarr['ID'] = $existing;
		$post_id       = wp_update_post( $postarr, true );
	} else {
		$post_id = wp_insert_post( $postarr, true );
	}
	if ( is_wp_error( $post_id ) ) {
		return $post_id;
	}
	update_post_meta( $post_id, '_dmads_date', $date );
	update_post_meta( $post_id, '_dmads_json', wp_slash( $json ) );

	return array(
		'id'       => (int) $post_id,
		'date'     => $date,
		'clients'  => count( $report['clients'] ),
		'replaced' => (bool) $existing,
		'url'      => admin_url( 'admin.php?page=dmads&data=' . $date ),
	);
}

function dmads_find_post_id( $date ) {
	$ids = get_posts(
		array(
			'post_type'      => 'dmads_report',
			'post_status'    => 'any',
			'posts_per_page' => 1,
			'fields'         => 'ids',
			'meta_key'       => '_dmads_date', // phpcs:ignore WordPress.DB.SlowDBQuery
			'meta_value'     => $date,         // phpcs:ignore WordPress.DB.SlowDBQuery
			'no_found_rows'  => true,
		)
	);
	return $ids ? (int) $ids[0] : 0;
}

/** Lista as datas salvas, da mais recente para a mais antiga. */
function dmads_list_reports( $limit = 90 ) {
	$ids = get_posts(
		array(
			'post_type'      => 'dmads_report',
			'post_status'    => 'any',
			'posts_per_page' => max( 1, min( 365, (int) $limit ) ),
			'fields'         => 'ids',
			'meta_key'       => '_dmads_date', // phpcs:ignore WordPress.DB.SlowDBQuery
			'orderby'        => 'meta_value',
			'order'          => 'DESC',
			'no_found_rows'  => true,
		)
	);
	$out = array();
	foreach ( $ids as $id ) {
		$out[] = array(
			'id'   => (int) $id,
			'date' => (string) get_post_meta( $id, '_dmads_date', true ),
		);
	}
	return $out;
}

/** Devolve o relatório (array) de uma data, ou o mais recente quando $date é vazio. */
function dmads_get_report( $date = '' ) {
	if ( '' === $date ) {
		$list = dmads_list_reports( 1 );
		if ( ! $list ) {
			return null;
		}
		$date = $list[0]['date'];
	}
	$id = dmads_find_post_id( $date );
	if ( ! $id ) {
		return null;
	}
	$data = json_decode( (string) get_post_meta( $id, '_dmads_json', true ), true );
	return is_array( $data ) ? $data : null;
}

/* -------------------------------------------------------------------------
 * API REST: /wp-json/dmarts-ads/v1/reports
 * Autenticação: senha de aplicativo de um administrador.
 * ---------------------------------------------------------------------- */

add_action( 'rest_api_init', function () {
	$can = function () {
		return current_user_can( DMADS_CAP );
	};
	register_rest_route(
		'dmarts-ads/v1',
		'/reports',
		array(
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'permission_callback' => $can,
				'callback'            => function ( WP_REST_Request $req ) {
					$body   = $req->get_json_params();
					$report = isset( $body['report'] ) ? $body['report'] : $body;
					$res    = dmads_save_report( $report );
					return is_wp_error( $res ) ? $res : rest_ensure_response( $res );
				},
			),
			array(
				'methods'             => WP_REST_Server::READABLE,
				'permission_callback' => $can,
				'callback'            => function () {
					return rest_ensure_response( dmads_list_reports() );
				},
			),
		)
	);
	register_rest_route(
		'dmarts-ads/v1',
		'/reports/(?P<date>\d{4}-\d{2}-\d{2})',
		array(
			'methods'             => WP_REST_Server::READABLE,
			'permission_callback' => $can,
			'callback'            => function ( WP_REST_Request $req ) {
				$r = dmads_get_report( $req['date'] );
				return $r ? rest_ensure_response( $r ) : new WP_Error( 'dmads_not_found', 'Não há relatório nessa data.', array( 'status' => 404 ) );
			},
		)
	);
} );

/* -------------------------------------------------------------------------
 * Abilities API (WordPress 6.9+): expõe as ações para o MCP do site.
 * ---------------------------------------------------------------------- */

add_action( 'wp_abilities_api_categories_init', function () {
	if ( function_exists( 'wp_register_ability_category' ) ) {
		wp_register_ability_category(
			'dmarts-ads',
			array(
				'label'       => 'Relatórios Google Ads (DM Arts)',
				'description' => 'Salvar e consultar os relatórios diários de Google Ads dos clientes.',
			)
		);
	}
} );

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
			'annotations'  => array(
				'readonly'    => $readonly,
				'destructive' => false,
				'idempotent'  => true,
			),
		);
	};

	wp_register_ability(
		'dmarts-ads/save-report',
		array(
			'label'               => 'Salvar relatório do Google Ads',
			'description'         => 'Salva o relatório diário (JSON no formato schema 1: date, period, summary, alerts, priorities, clients[]). Cada alerta pode ter "action": {"type": credito|orcamento|pausar|campanhas|conversoes|locais|programacao|palavras|termos|negativas|anuncios|cliques|saldos|ficha|historico, "campaign": nome da campanha (opcional), "label": texto do botão (opcional)}; o painel mostra um botão que abre o lugar certo no Google Ads ou no painel. Se já existir relatório na mesma data, ele é substituído.',
			'category'            => 'dmarts-ads',
			'input_schema'        => array(
				'type'       => 'object',
				'properties' => array(
					'report' => array(
						'type'        => 'object',
						'description' => 'Relatório completo. Obrigatórios: date (AAAA-MM-DD) e clients (lista).',
					),
				),
				'required'   => array( 'report' ),
			),
			'output_schema'       => array(
				'type'       => 'object',
				'properties' => array(
					'id'       => array( 'type' => 'integer' ),
					'date'     => array( 'type' => 'string' ),
					'clients'  => array( 'type' => 'integer' ),
					'replaced' => array( 'type' => 'boolean' ),
					'url'      => array( 'type' => 'string' ),
				),
			),
			'execute_callback'    => function ( $input ) {
				return dmads_save_report( isset( $input['report'] ) ? $input['report'] : null );
			},
			'permission_callback' => $can,
			'meta'                => $meta( false ),
		)
	);

	wp_register_ability(
		'dmarts-ads/list-reports',
		array(
			'label'               => 'Listar relatórios do Google Ads',
			'description'         => 'Lista as datas dos relatórios salvos, da mais recente para a mais antiga.',
			'category'            => 'dmarts-ads',
			'input_schema'        => array(
				'type'       => 'object',
				'properties' => array(
					'limit' => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 365, 'default' => 30 ),
				),
			),
			'execute_callback'    => function ( $input ) {
				return array( 'reports' => dmads_list_reports( isset( $input['limit'] ) ? (int) $input['limit'] : 30 ) );
			},
			'permission_callback' => $can,
			'meta'                => $meta( true ),
		)
	);

	wp_register_ability(
		'dmarts-ads/plugin-version',
		array(
			'label'               => 'Versão do plugin de relatórios',
			'description'         => 'Mostra a versão instalada do plugin DM Arts — Relatórios Google Ads e se há versão nova no GitHub.',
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
				$puc    = dmads_update_checker();
				$latest = null;
				if ( $puc ) {
					$puc->checkForUpdates();
					$u      = $puc->getUpdate();
					$latest = $u ? (string) $u->version : DMADS_VERSION;
				}
				return array(
					'installed'        => DMADS_VERSION,
					'latest'           => $latest,
					'update_available' => $latest && version_compare( $latest, DMADS_VERSION, '>' ),
				);
			},
			'permission_callback' => $can,
			'meta'                => $meta( true ),
		)
	);

	wp_register_ability(
		'dmarts-ads/update-plugin',
		array(
			'label'               => 'Atualizar o plugin de relatórios',
			'description'         => 'Baixa e instala a versão mais recente do plugin DM Arts — Relatórios Google Ads a partir do repositório oficial no GitHub (origem fixa no código). Não aceita arquivos nem URLs.',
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
				return dmads_self_update();
			},
			'permission_callback' => function () {
				return current_user_can( DMADS_CAP ) && current_user_can( 'update_plugins' );
			},
			'meta'                => array(
				'show_in_rest' => true,
				'mcp'          => array( 'public' => true ),
				'annotations'  => array(
					'readonly'    => false,
					'destructive' => false,
					'idempotent'  => true,
				),
			),
		)
	);

	wp_register_ability(
		'dmarts-ads/get-report',
		array(
			'label'               => 'Ler relatório do Google Ads',
			'description'         => 'Devolve o relatório completo de uma data (AAAA-MM-DD), ou o mais recente se a data não for informada.',
			'category'            => 'dmarts-ads',
			'input_schema'        => array(
				'type'       => 'object',
				'properties' => array(
					'date' => array( 'type' => 'string', 'pattern' => '^\\d{4}-\\d{2}-\\d{2}$' ),
				),
			),
			'execute_callback'    => function ( $input ) {
				$r = dmads_get_report( isset( $input['date'] ) ? (string) $input['date'] : '' );
				return $r ? array( 'report' => $r ) : new WP_Error( 'dmads_not_found', 'Não há relatório nessa data.' );
			},
			'permission_callback' => $can,
			'meta'                => $meta( true ),
		)
	);
} );

/* -------------------------------------------------------------------------
 * Painel no wp-admin
 * ---------------------------------------------------------------------- */

add_action( 'admin_menu', function () {
	add_menu_page( 'Relatórios Ads', 'Relatórios Ads', DMADS_CAP, 'dmads', 'dmads_render_page', 'dashicons-chart-area', 3 );
} );

function dmads_selected_date() {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- só leitura.
	$d = isset( $_GET['data'] ) ? sanitize_text_field( wp_unslash( $_GET['data'] ) ) : '';
	return preg_match( '/^\d{4}-\d{2}-\d{2}$/', $d ) ? $d : '';
}

add_action( 'admin_enqueue_scripts', function ( $hook ) {
	if ( 'toplevel_page_dmads' !== $hook ) {
		return;
	}
	wp_enqueue_style( 'dmads-theme', DMADS_URL . 'assets/dmarts-theme.css', array(), DMADS_VERSION );
	wp_enqueue_style( 'dmads-app', DMADS_URL . 'assets/app.css', array( 'dmads-theme' ), DMADS_VERSION );
	wp_enqueue_script( 'dmads-app', DMADS_URL . 'assets/app.js', array(), DMADS_VERSION, true );
	wp_enqueue_script( 'dmads-events', DMADS_URL . 'assets/events-ui.js', array( 'dmads-app' ), DMADS_VERSION, true );
	$report = dmads_get_report( dmads_selected_date() );
	wp_add_inline_script( 'dmads-app', 'window.DMADS = ' . dmads_json_for_script( dmads_script_config( 'relatorios', $report ) ) . ';', 'before' );
} );

function dmads_fmt_date( $iso ) {
	$p = explode( '-', $iso );
	return 3 === count( $p ) ? $p[2] . '/' . $p[1] . '/' . $p[0] : $iso;
}

function dmads_render_page() {
	if ( ! current_user_can( DMADS_CAP ) ) {
		wp_die( esc_html__( 'Você não tem permissão para ver esta página.', 'dmarts-ads' ) );
	}
	$list     = dmads_list_reports();
	$selected = dmads_selected_date();
	$report   = dmads_get_report( $selected );
	$current  = $report ? (string) $report['date'] : '';
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- só exibe a mensagem.
	$msg = isset( $_GET['dmads_msg'] ) ? sanitize_text_field( wp_unslash( $_GET['dmads_msg'] ) ) : '';
	?>
	<div class="dmads-root dmads-wrap-outer" data-theme="light">
		<header class="topbar"><div class="topbar-in">
			<div class="wordmark"><span class="plate">dm<b>arts</b></span><span>Relatórios · Google Ads <small style="opacity:.6">v<?php echo esc_html( DMADS_VERSION ); ?></small></span></div>
			<div class="toolbar">
				<?php if ( $report && ! empty( $report['period']['current'] ) ) : ?>
					<div class="meta">Período: <?php echo esc_html( $report['period']['current'] ); ?><br>comparado com <?php echo esc_html( isset( $report['period']['previous'] ) ? $report['period']['previous'] : '' ); ?></div>
				<?php endif; ?>
				<?php if ( $list ) : ?>
					<form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>">
						<input type="hidden" name="page" value="dmads">
						<label class="screen-reader-text" for="dmads-date">Escolher data</label>
						<select id="dmads-date" name="data" onchange="this.form.submit()">
							<?php foreach ( $list as $item ) : ?>
								<option value="<?php echo esc_attr( $item['date'] ); ?>" <?php selected( $item['date'], $current ); ?>><?php echo esc_html( dmads_fmt_date( $item['date'] ) ); ?></option>
							<?php endforeach; ?>
						</select>
					</form>
				<?php endif; ?>
				<a class="theme-btn" href="<?php echo esc_url( dmads_app_url() ); ?>" style="text-decoration:none">Abrir em tela cheia</a>
				<button class="theme-btn" id="dmads-theme" type="button">Tema escuro</button>
			</div>
		</div></header>

		<main class="wrap">
			<?php if ( 'ok' === $msg ) : ?>
				<div class="dm-alert dm-alert-success notice-ok"><div><strong>Relatório importado.</strong></div></div>
			<?php elseif ( $msg ) : ?>
				<div class="dm-alert dm-alert-danger notice-ok"><div><strong>Não foi possível importar.</strong> <?php echo esc_html( $msg ); ?></div></div>
			<?php endif; ?>

			<?php if ( $report ) : ?>
				<div id="dmads-app"></div>
			<?php else : ?>
				<div id="dmads-app" class="empty"><h4>Nenhum relatório ainda</h4><p>Os relatórios aparecem aqui quando o agente enviar o primeiro, ou quando você importar um arquivo JSON abaixo.</p></div>
			<?php endif; ?>

			<div class="dm-card import-box" style="margin-top:40px"><div class="dm-card-body">
				<details>
					<summary>Importar relatório (JSON)</summary>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" enctype="multipart/form-data" style="margin-top:12px">
						<input type="hidden" name="action" value="dmads_import">
						<?php wp_nonce_field( 'dmads_import', 'dmads_nonce' ); ?>
						<p><input type="file" name="dmads_file" accept="application/json,.json"></p>
						<p class="muted small">Ou cole o conteúdo do JSON:</p>
						<textarea name="dmads_json" spellcheck="false"></textarea>
						<p><button type="submit" class="dm-btn dm-btn-primary">Importar relatório</button></p>
					</form>
				</details>
			</div></div>
		</main>
	</div>
	<?php
}

add_action( 'admin_post_dmads_import', function () {
	if ( ! current_user_can( DMADS_CAP ) ) {
		wp_die( esc_html__( 'Você não tem permissão para isso.', 'dmarts-ads' ) );
	}
	check_admin_referer( 'dmads_import', 'dmads_nonce' );

	$raw = '';
	if ( ! empty( $_FILES['dmads_file']['tmp_name'] ) && is_uploaded_file( $_FILES['dmads_file']['tmp_name'] ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		if ( (int) $_FILES['dmads_file']['size'] > DMADS_MAX_BYTES ) {
			$raw = '';
		} else {
			$raw = (string) file_get_contents( $_FILES['dmads_file']['tmp_name'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions, WordPress.Security.ValidatedSanitizedInput
		}
	} elseif ( isset( $_POST['dmads_json'] ) ) {
		$raw = (string) wp_unslash( $_POST['dmads_json'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- JSON validado e salvo como dado; tudo é escapado na exibição.
	}

	$res  = '' === trim( $raw ) ? new WP_Error( 'dmads_empty', 'Escolha um arquivo ou cole o JSON.' ) : dmads_save_report( $raw );
	$args = array( 'page' => 'dmads' );
	if ( is_wp_error( $res ) ) {
		$args['dmads_msg'] = $res->get_error_message();
	} else {
		$args['dmads_msg'] = 'ok';
		$args['data']      = $res['date'];
	}
	wp_safe_redirect( add_query_arg( array_map( 'rawurlencode', $args ), admin_url( 'admin.php' ) ) );
	exit;
} );

/* -------------------------------------------------------------------------
 * Kanban e painel em tela cheia
 * ---------------------------------------------------------------------- */

require_once __DIR__ . '/includes/action-links.php';
require_once __DIR__ . '/includes/tasks.php';
require_once __DIR__ . '/includes/balances.php';
require_once __DIR__ . '/includes/events.php';
require_once __DIR__ . '/includes/profiles.php';
require_once __DIR__ . '/includes/actions.php';
require_once __DIR__ . '/includes/clicks.php';
require_once __DIR__ . '/includes/email.php';
require_once __DIR__ . '/includes/visits.php';
require_once __DIR__ . '/includes/ia.php';
require_once __DIR__ . '/includes/pauses.php';
require_once __DIR__ . '/includes/frontend.php';

register_activation_hook( __FILE__, function () {
	delete_option( 'dmads_rewrite_ver' ); // força a regravação das URLs no próximo carregamento.
} );
