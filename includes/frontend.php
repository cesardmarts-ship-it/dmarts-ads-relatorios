<?php
/**
 * Painel em tela cheia fora do wp-admin: /dmarts (só administradores).
 *
 * @package dmarts-ads
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action( 'init', function () {
	add_rewrite_rule( '^dmarts/?$', 'index.php?dmads_app=1', 'top' );
} );

// Regrava as regras de URL quando o plugin é instalado ou atualizado (a atualização automática não dispara a ativação).
add_action( 'init', function () {
	if ( get_option( 'dmads_rewrite_ver' ) !== DMADS_VERSION ) {
		flush_rewrite_rules( false );
		update_option( 'dmads_rewrite_ver', DMADS_VERSION, false );
	}
}, 99 );

add_filter( 'query_vars', function ( $vars ) {
	$vars[] = 'dmads_app';
	return $vars;
} );

/** URL do painel (funciona também com links permanentes no modo "simples"). */
function dmads_app_url( $args = array() ) {
	$base = get_option( 'permalink_structure' ) ? home_url( '/dmarts/' ) : add_query_arg( 'dmads_app', '1', home_url( '/' ) );
	return $args ? add_query_arg( array_map( 'rawurlencode', $args ), $base ) : $base;
}

function dmads_current_view() {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- só navegação.
	$v = isset( $_GET['tela'] ) ? sanitize_key( wp_unslash( $_GET['tela'] ) ) : 'relatorios';
	return in_array( $v, array( 'relatorios', 'contas', 'kanban', 'saldos', 'historico', 'cliques' ), true ) ? $v : 'relatorios';
}

/** Nomes de clientes conhecidos: do relatório mais recente e dos cartões existentes. */
function dmads_known_clients() {
	$names  = array();
	$latest = dmads_get_report( '' );
	if ( $latest && ! empty( $latest['clients'] ) ) {
		foreach ( $latest['clients'] as $c ) {
			if ( ! empty( $c['name'] ) ) {
				$names[] = (string) $c['name'];
			}
		}
	}
	foreach ( dmads_list_tasks() as $t ) {
		if ( '' !== $t['client'] ) {
			$names[] = $t['client'];
		}
	}
	$names = array_values( array_unique( $names ) );
	sort( $names );
	return $names;
}

/** Dados que os scripts recebem (relatório, cartões, endereço da API e nonce). */
function dmads_script_config( $view, $report ) {
	$tasks = dmads_list_tasks();
	$extra = array();
	if ( 'saldos' === $view ) {
		$bs    = dmads_balance_settings();
		$extra = array(
			'balances'     => dmads_balances_view_all(),
			'alertEmail'   => $bs['email'],
			'scriptCode'   => dmads_balance_script_code(),
			'bridgeCode'   => dmads_balance_bridge_code(),
			'whatsapp'     => dmads_whatsapp_public(),
			'now'          => wp_date( 'Y-m-d\TH:i' ),
		);
	}
	$extra['eventTypes']   = dmads_event_types();
	$extra['eventSources'] = dmads_event_sources();
	$extra['now']          = wp_date( 'Y-m-d\TH:i' );
	$extra['histUrl']      = dmads_app_url( array( 'tela' => 'historico' ) );
	$extra['contasUrl']    = dmads_app_url( array( 'tela' => 'contas' ) );
	if ( 'contas' === $view ) {
		$extra['accounts']      = dmads_accounts_overview();
		$extra['profileFields'] = dmads_profile_fields();
		$extra['campaignFields'] = dmads_campaign_fields();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- só navegação.
		$want = isset( $_GET['cliente'] ) ? sanitize_text_field( wp_unslash( $_GET['cliente'] ) ) : '';
		$name = '' !== $want ? dmads_resolve_client( $want ) : '';
		if ( $name && ! is_wp_error( $name ) && 'Geral' !== $name ) {
			$latest = dmads_get_report( '' );
			$rc     = null;
			if ( $latest && ! empty( $latest['clients'] ) ) {
				foreach ( $latest['clients'] as $c ) {
					if ( (string) $c['name'] === $name ) {
						$rc = $c;
					}
				}
			}
			$snaps = array();
			foreach ( dmads_snapshots_all() as $cid => $sn ) {
				if ( ! empty( $sn['current'] ) ) {
					$snaps[ (string) $cid ] = $sn['current'];
				}
			}
			$extra['ficha']      = array(
				'client'  => $name,
				'profile' => dmads_profile_get( $name ),
				'report'  => $rc,
				'tasks'   => array_values( array_filter( dmads_list_tasks(), function ( $t ) use ( $name ) {
					return $t['client'] === $name && 'done' !== $t['status'];
				} ) ),
			);
			$extra['events']     = dmads_events_list( array( 'client' => $name, 'since' => wp_date( 'Y-m-d', time() - 90 * DAY_IN_SECONDS ), 'limit' => 300 ) );
			$extra['snapshots']  = (object) $snaps;
			$extra['balances']   = dmads_balances_view_all();
			$extra['reportDate'] = $latest ? $latest['date'] : '';
			$extra['today']      = wp_date( 'Y-m-d' );
			$extra['saldosUrl']  = dmads_app_url( array( 'tela' => 'saldos' ) );
			$extra['kanbanUrl']  = dmads_app_url( array( 'tela' => 'kanban' ) );
		} elseif ( '' !== $want ) {
			$extra['fichaError'] = is_wp_error( $name ) ? $name->get_error_message() : 'Cliente não encontrado.';
		}
	}
	if ( 'cliques' === $view ) {
		$ts                 = dmads_tag_settings();
		$extra['tagSites']  = dmads_tag_sites_view();
		$extra['bridgeCode'] = dmads_clicks_bridge_code();
		$extra['bridgeAt']  = $ts['bridge_at'];
		$extra['bridgeError'] = $ts['bridge_error'];
		$latest             = dmads_get_report( '' );
		$gconv              = array();
		if ( $latest && ! empty( $latest['clients'] ) ) {
			foreach ( $latest['clients'] as $c ) {
				$gconv[ (string) $c['name'] ] = isset( $c['daily'] ) ? $c['daily'] : array();
			}
		}
		$extra['googleDaily'] = (object) $gconv;
		$extra['reportDate']  = $latest ? $latest['date'] : '';
	}
	if ( 'historico' === $view ) {
		$extra['events'] = dmads_events_list( array( 'since' => wp_date( 'Y-m-d', time() - 365 * DAY_IN_SECONDS ), 'limit' => 1000 ) );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- só filtro de exibição.
		$extra['filterClient'] = isset( $_GET['cliente'] ) ? sanitize_text_field( wp_unslash( $_GET['cliente'] ) ) : '';
	}
	if ( 'relatorios' === $view ) {
		$extra['events']    = dmads_events_list( array( 'since' => wp_date( 'Y-m-d', time() - 60 * DAY_IN_SECONDS ), 'limit' => 400 ) );
		$extra['acks']      = (object) dmads_alert_acks();
		$snaps              = array();
		foreach ( dmads_snapshots_all() as $cid => $sn ) {
			if ( ! empty( $sn['current'] ) ) {
				$snaps[ (string) $cid ] = $sn['current'];
			}
		}
		$extra['snapshots'] = (object) $snaps;
		$extra['applied']   = (object) dmads_action_status_all();
		$extra['alertKeys'] = array();
		$extra['alertActions'] = array();
		if ( $report && ! empty( $report['alerts'] ) ) {
			foreach ( (array) $report['alerts'] as $al ) {
				$extra['alertKeys'][] = dmads_alert_key( (array) $al );
				$extra['alertActions'][] = dmads_action_for( (array) $al );
			}
		}
		$extra['balances'] = dmads_balances_view_all();
		$extra['today']    = wp_date( 'Y-m-d' );
		$extra['saldosUrl'] = dmads_app_url( array( 'tela' => 'saldos' ) );
		$extra['adsOcid']   = (object) dmads_ads_ocids();
		$extra['appUrls']   = array( 'saldos' => dmads_app_url( array( 'tela' => 'saldos' ) ), 'cliques' => dmads_app_url( array( 'tela' => 'cliques' ) ), 'contas' => dmads_app_url( array( 'tela' => 'contas' ) ), 'historico' => dmads_app_url( array( 'tela' => 'historico' ) ) );
	}
	return $extra + array(
		'view'     => $view,
		'report'   => $report,
		'restUrl'  => esc_url_raw( rest_url( 'dmarts-ads/v1/' ) ),
		'nonce'    => wp_create_nonce( 'wp_rest' ),
		'taskKeys' => array_values( array_filter( wp_list_pluck( $tasks, 'key' ) ) ),
		'tasks'    => 'kanban' === $view ? $tasks : array(),
		'columns'  => dmads_task_columns(),
		'clients'  => dmads_known_clients(),
	);
}

/**
 * Código interno (ocid) de cada conta no Google Ads, para os botões de ação dos alertas abrirem
 * direto na conta certa. Sem ocid, o link usa o número da conta (__e) e o Google pode pedir para
 * escolher a conta antes. Pode ser ajustado pelo filtro dmads_ads_ocids.
 */
function dmads_ads_ocids() {
	$seed = array(
		'9321137072' => '86822608',  // Chama Quente
		'4976641940' => '135335299', // Mega
		'6892587014' => '51770088',  // Jabaquara
		'7588371839' => '96344504',  // CGtec
		'4901161088' => '6549045035', // Fijitech
	);
	$saved = get_option( 'dmads_ads_ocids', array() );
	return apply_filters( 'dmads_ads_ocids', ( is_array( $saved ) ? $saved : array() ) + $seed ); // + mantém as chaves (array_merge renumera).
}

function dmads_json_for_script( $data ) {
	return wp_json_encode( $data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE );
}

add_action( 'template_redirect', function () {
	if ( ! get_query_var( 'dmads_app' ) ) {
		return;
	}
	if ( ! is_user_logged_in() ) {
		auth_redirect(); // Vai para o login e volta para cá. Encerra a requisição.
	}
	if ( ! current_user_can( DMADS_CAP ) ) {
		wp_die( esc_html__( 'Este painel é só para administradores.', 'dmarts-ads' ), esc_html__( 'Acesso negado', 'dmarts-ads' ), array( 'response' => 403 ) );
	}
	nocache_headers();
	header( 'X-Robots-Tag: noindex, nofollow', true );
	header( 'X-Frame-Options: SAMEORIGIN', true );
	dmads_render_app();
	exit;
} );

function dmads_render_app() {
	$view     = dmads_current_view();
	$list     = dmads_list_reports();
	$selected = dmads_selected_date();
	$report   = 'relatorios' === $view ? dmads_get_report( $selected ) : null;
	$current  = $report ? (string) $report['date'] : '';
	$cfg      = dmads_script_config( $view, $report );
	$user     = wp_get_current_user();
	$ver      = DMADS_VERSION;
	$titles   = array(
		'relatorios' => 'Relatórios',
		'kanban'     => 'Kanban de otimizações',
		'saldos'     => 'Saldos',
		'historico'  => 'Histórico',
		'contas'     => 'Contas',
		'cliques'    => 'Cliques dos sites',
	);
	?><!doctype html>
<html lang="pt-BR">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?php echo esc_html( $titles[ $view ] . ' · DM Arts Ads' ); ?></title>
<link rel="icon" href="<?php echo esc_url( DMADS_URL . 'assets/logo-dmarts.png' ); ?>">
<link rel="stylesheet" href="<?php echo esc_url( DMADS_URL . 'assets/dmarts-theme.css?ver=' . $ver ); ?>">
<link rel="stylesheet" href="<?php echo esc_url( DMADS_URL . 'assets/app.css?ver=' . $ver ); ?>">
</head>
<body class="dmads-app-body">
<div class="dmads-root dmads-app" data-theme="light">
	<header class="appbar">
		<div class="appbar-in">
			<a class="brand" href="<?php echo esc_url( dmads_app_url() ); ?>" aria-label="Início do painel">
				<span class="logo-plate"><img src="<?php echo esc_url( DMADS_URL . 'assets/logo-dmarts.png' ); ?>" alt="DM Arts" height="34"></span>
				<span class="brand-text">Ads</span>
			</a>
			<button class="nav-toggle" type="button" aria-expanded="false" aria-controls="dmads-nav" aria-label="Abrir menu">
				<svg class="dm-i" viewBox="0 0 24 24" aria-hidden="true"><path d="M3 6h18M3 12h18M3 18h18"/></svg>
			</button>
			<nav class="appnav" id="dmads-nav">
				<a class="navlink<?php echo 'relatorios' === $view ? ' active' : ''; ?>" href="<?php echo esc_url( dmads_app_url() ); ?>"<?php echo 'relatorios' === $view ? ' aria-current="page"' : ''; ?>>
					<svg class="dm-i" viewBox="0 0 24 24" aria-hidden="true"><path d="M4 20V10M10 20V4M16 20v-7M22 20H2"/></svg> Relatórios</a>
				<a class="navlink<?php echo 'contas' === $view ? ' active' : ''; ?>" href="<?php echo esc_url( dmads_app_url( array( 'tela' => 'contas' ) ) ); ?>"<?php echo 'contas' === $view ? ' aria-current="page"' : ''; ?>>
					<svg class="dm-i" viewBox="0 0 24 24" aria-hidden="true"><rect x="4" y="3" width="16" height="18" rx="2"/><path d="M8 8h8M8 12h8M8 16h5"/></svg> Contas</a>
				<a class="navlink<?php echo 'kanban' === $view ? ' active' : ''; ?>" href="<?php echo esc_url( dmads_app_url( array( 'tela' => 'kanban' ) ) ); ?>"<?php echo 'kanban' === $view ? ' aria-current="page"' : ''; ?>>
					<svg class="dm-i" viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="4" width="5" height="16" rx="1.5"/><rect x="10" y="4" width="5" height="10" rx="1.5"/><rect x="17" y="4" width="4" height="13" rx="1.5"/></svg> Kanban</a>
				<a class="navlink<?php echo 'saldos' === $view ? ' active' : ''; ?>" href="<?php echo esc_url( dmads_app_url( array( 'tela' => 'saldos' ) ) ); ?>"<?php echo 'saldos' === $view ? ' aria-current="page"' : ''; ?>>
					<svg class="dm-i" viewBox="0 0 24 24" aria-hidden="true"><rect x="2.5" y="5" width="19" height="14" rx="2.5"/><path d="M2.5 10h19M7 15h3"/></svg> Saldos<?php
					$low = 0;
					foreach ( dmads_balances_view_all() as $b ) {
						if ( in_array( $b['status']['level'], array( 'warning', 'danger' ), true ) ) {
							++$low;
						}
					}
					if ( $low ) {
						echo ' <span class="nav-count">' . (int) $low . '</span>';
					}
					?></a>
				<a class="navlink<?php echo 'cliques' === $view ? ' active' : ''; ?>" href="<?php echo esc_url( dmads_app_url( array( 'tela' => 'cliques' ) ) ); ?>"<?php echo 'cliques' === $view ? ' aria-current="page"' : ''; ?>>
					<svg class="dm-i" viewBox="0 0 24 24" aria-hidden="true"><path d="M9 3v3M3 9h3M5 5l2 2M12 12l8 3-3 2-2 3z"/></svg> Cliques</a>
				<a class="navlink<?php echo 'historico' === $view ? ' active' : ''; ?>" href="<?php echo esc_url( dmads_app_url( array( 'tela' => 'historico' ) ) ); ?>"<?php echo 'historico' === $view ? ' aria-current="page"' : ''; ?>>
					<svg class="dm-i" viewBox="0 0 24 24" aria-hidden="true"><path d="M3 12a9 9 0 1 0 3-6.7L3 8"/><path d="M3 3v5h5M12 7v5l3 2"/></svg> Histórico</a>
				<button type="button" class="navbtn nav-register" data-register="1">+ Registrar</button>
				<span class="nav-spacer"></span>
				<?php if ( 'relatorios' === $view && $list ) : ?>
					<form method="get" action="<?php echo esc_url( dmads_app_url() ); ?>" class="nav-form">
						<?php if ( ! get_option( 'permalink_structure' ) ) : ?><input type="hidden" name="dmads_app" value="1"><?php endif; ?>
						<label class="screen-reader-text" for="dmads-date">Data do relatório</label>
						<select id="dmads-date" name="data" onchange="this.form.submit()">
							<?php foreach ( $list as $item ) : ?>
								<option value="<?php echo esc_attr( $item['date'] ); ?>" <?php selected( $item['date'], $current ); ?>><?php echo esc_html( dmads_fmt_date( $item['date'] ) ); ?></option>
							<?php endforeach; ?>
						</select>
					</form>
				<?php endif; ?>
				<button class="navbtn" id="dmads-theme" type="button">Tema escuro</button>
				<a class="navbtn" href="<?php echo esc_url( admin_url( 'admin.php?page=dmads' ) ); ?>" title="Abrir no wp-admin">wp-admin</a>
				<span class="nav-user" title="<?php echo esc_attr( $user->user_email ); ?>"><?php echo esc_html( $user->display_name ); ?></span>
				<a class="navbtn navbtn-out" href="<?php echo esc_url( wp_logout_url( dmads_app_url() ) ); ?>">Sair</a>
			</nav>
		</div>
	</header>

	<main class="wrap app-main">
		<?php if ( 'kanban' === $view ) : ?>
			<div id="dmads-kanban"></div>
		<?php elseif ( 'saldos' === $view ) : ?>
			<div id="dmads-saldos"></div>
		<?php elseif ( 'historico' === $view ) : ?>
			<div id="dmads-historico"></div>
		<?php elseif ( 'contas' === $view ) : ?>
			<div id="dmads-contas"></div>
		<?php elseif ( 'cliques' === $view ) : ?>
			<div id="dmads-cliques"></div>
		<?php elseif ( $report ) : ?>
			<?php if ( ! empty( $report['period']['current'] ) ) : ?>
				<p class="period muted small">Período: <?php echo esc_html( $report['period']['current'] ); ?> · comparado com <?php echo esc_html( isset( $report['period']['previous'] ) ? $report['period']['previous'] : '' ); ?></p>
			<?php endif; ?>
			<div id="dmads-app"></div>
		<?php else : ?>
			<div id="dmads-app" class="empty"><h4>Nenhum relatório ainda</h4><p>Os relatórios aparecem aqui quando o agente enviar o primeiro.</p></div>
		<?php endif; ?>
		<footer class="app-foot"><span>DM Arts · Relatórios Google Ads v<?php echo esc_html( $ver ); ?></span></footer>
	</main>
</div>
<script>window.DMADS = <?php echo dmads_json_for_script( $cfg ); // phpcs:ignore WordPress.Security.EscapeOutput -- JSON com HEX_TAG/AMP/APOS/QUOT. ?>;</script>
<script src="<?php echo esc_url( DMADS_URL . 'assets/app.js?ver=' . $ver ); ?>"></script>
<script src="<?php echo esc_url( DMADS_URL . 'assets/events-ui.js?ver=' . $ver ); ?>"></script>
<?php if ( 'kanban' === $view ) : ?>
<script src="<?php echo esc_url( DMADS_URL . 'assets/kanban.js?ver=' . $ver ); ?>"></script>
<?php elseif ( 'saldos' === $view ) : ?>
<script src="<?php echo esc_url( DMADS_URL . 'assets/saldos.js?ver=' . $ver ); ?>"></script>
<?php elseif ( 'historico' === $view ) : ?>
<script src="<?php echo esc_url( DMADS_URL . 'assets/historico.js?ver=' . $ver ); ?>"></script>
<?php elseif ( 'contas' === $view ) : ?>
<script src="<?php echo esc_url( DMADS_URL . 'assets/contas.js?ver=' . $ver ); ?>"></script>
<?php elseif ( 'cliques' === $view ) : ?>
<script src="<?php echo esc_url( DMADS_URL . 'assets/cliques.js?ver=' . $ver ); ?>"></script>
<?php endif; ?>
</body>
</html>
	<?php
}
