<?php
/**
 * E-mail do relatório em HTML (compatível com Gmail/Outlook: tabelas e estilos inline),
 * com botões de ação nos alertas e nas sugestões. O agente pede o HTML pela ability
 * dmarts-ads/get-report-email e envia pelo Gmail (htmlBody + body em texto).
 *
 * @package DMArtsAds
 */

defined( 'ABSPATH' ) || exit;

function dmads_email_brl( $v ) {
	return 'R$ ' . number_format( (float) $v, 2, ',', '.' );
}

function dmads_email_num( $v, $dec = 0 ) {
	return number_format( (float) $v, $dec, ',', '.' );
}

function dmads_email_ddmm( $iso ) {
	$p = explode( '-', (string) $iso );
	return 3 === count( $p ) ? $p[2] . '/' . $p[1] . '/' . $p[0] : (string) $iso;
}

/** Variação em % (texto e cor). Para custo/CPA, subir é ruim; para conversões, subir é bom. */
function dmads_email_delta( $cur, $prev, $up_is_good ) {
	$cur  = (float) $cur;
	$prev = (float) $prev;
	if ( $prev <= 0 ) {
		return '';
	}
	$d     = ( $cur - $prev ) / $prev * 100;
	$good  = $up_is_good ? $d >= 0 : $d <= 0;
	$color = abs( $d ) < 0.5 ? '#5b6475' : ( $good ? '#127a3e' : '#b42318' );
	return '<span style="color:' . $color . ';font-size:12px;font-weight:600">' . ( $d >= 0 ? '▲ ' : '▼ ' ) . dmads_email_num( abs( $d ), 1 ) . '%</span>';
}

/**
 * Botão "à prova de e-mail": usa <table> com bgcolor para o Outlook, que ignora
 * `background` em <a> inline-block. Cada botão é uma tabela independente, para
 * não grudarem uns nos outros no rodapé.
 */
function dmads_email_button( $label, $url, $style = 'primary' ) {
	$styles = array(
		'primary' => array( 'bg' => '#f8c800', 'fg' => '#101830', 'br' => '#e0b400' ),
		'dark'    => array( 'bg' => '#101830', 'fg' => '#ffffff', 'br' => '#101830' ),
		'light'   => array( 'bg' => '#ffffff', 'fg' => '#101830', 'br' => '#c9cfdb' ),
	);
	$s    = isset( $styles[ $style ] ) ? $styles[ $style ] : $styles['primary'];
	$font = 'font-family:Arial,Helvetica,sans-serif;font-size:13px;font-weight:700;line-height:16px;';
	return '<table role="presentation" cellpadding="0" cellspacing="0" border="0" style="display:inline-table;margin:4px 6px 0 0;border-collapse:separate">' .
		'<tr><td align="center" bgcolor="' . $s['bg'] . '" style="background:' . $s['bg'] . ';border:1px solid ' . $s['br'] . ';border-radius:999px;padding:8px 16px">' .
		'<a href="' . esc_url( $url ) . '" target="_blank" style="' . $font . 'color:' . $s['fg'] . ';text-decoration:none;white-space:nowrap">' .
		esc_html( $label ) . ' &#8599;</a>' .
		'</td></tr></table>';
}

/**
 * Monta o e-mail do relatório.
 *
 * @param array $r    Relatório (schema 1).
 * @param array $opts drive_url, notes (lista de linhas extras, ex.: resumo do histórico).
 * @return array subject, html, text
 */
function dmads_report_email( $r, $opts = array() ) {
	$e        = 'esc_html';
	$date     = isset( $r['date'] ) ? $r['date'] : wp_date( 'Y-m-d' );
	$subject  = 'Relatório Google Ads — ' . dmads_email_ddmm( $date );
	$font     = 'font-family:Arial,Helvetica,sans-serif;';
	$lvl_col  = array(
		'danger'  => array( '#fdecea', '#b42318' ),
		'warning' => array( '#fff4e5', '#b54708' ),
		'info'    => array( '#e8f1fb', '#175cd3' ),
		'success' => array( '#e7f6ec', '#127a3e' ),
	);
	$prio_col = array( 'alta' => '#b42318', 'média' => '#b54708', 'baixa' => '#175cd3' );
	$app      = array(
		'relatorio' => dmads_app_url( array( 'data' => $date ) ),
		'contas'    => dmads_app_url( array( 'tela' => 'contas' ) ),
		'cliques'   => dmads_app_url( array( 'tela' => 'cliques' ) ),
		'kanban'    => dmads_app_url( array( 'tela' => 'kanban' ) ),
		'saldos'    => dmads_app_url( array( 'tela' => 'saldos' ) ),
		'historico' => dmads_app_url( array( 'tela' => 'historico' ) ),
	);
	$text = array( $subject, '' );

	$h  = '<!DOCTYPE html><html lang="pt-BR"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . $e( $subject ) . '</title></head>';
	$h .= '<body style="margin:0;padding:0;background:#eef1f6;' . $font . 'color:#101830">';
	$h .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#eef1f6"><tr><td align="center" style="padding:24px 12px">';
	$h .= '<table role="presentation" width="640" cellpadding="0" cellspacing="0" style="width:100%;max-width:640px">';

	// Cabeçalho (com logo DM Arts no topo).
	$logo_url = defined( 'DMADS_URL' ) ? DMADS_URL . 'assets/logo-dmarts.png' : '';
	$h .= '<tr><td style="background:#101830;border-radius:14px 14px 0 0;padding:22px 26px">';
	if ( $logo_url ) {
		$h .= '<img src="' . esc_url( $logo_url ) . '" alt="DM Arts" width="140" height="44" style="display:block;border:0;margin:0 0 14px 0;max-width:140px;height:auto">';
	}
	$h .= '<div style="' . $font . 'font-size:12px;letter-spacing:.08em;text-transform:uppercase;color:#f8c800;font-weight:700">Relatório Google Ads</div>';
	$h .= '<div style="' . $font . 'font-size:22px;font-weight:700;color:#ffffff;margin-top:6px">' . $e( dmads_email_ddmm( $date ) ) . '</div>';
	if ( ! empty( $r['period']['current'] ) ) {
		$h .= '<div style="' . $font . 'font-size:13px;color:#c9cfdb;margin-top:4px">Período: ' . $e( $r['period']['current'] ) . ( ! empty( $r['period']['previous'] ) ? ' · comparado com ' . $e( $r['period']['previous'] ) : '' ) . '</div>';
	}
	$h .= '<div style="margin-top:14px">' . dmads_email_button( 'Abrir o relatório no painel', $app['relatorio'], 'primary' ) . '</div>';
	$h .= '</td></tr>';

	$h .= '<tr><td style="background:#ffffff;padding:22px 26px">';

	// Resumo.
	if ( ! empty( $r['summary'] ) ) {
		$h .= '<p style="' . $font . 'font-size:15px;line-height:22px;margin:0 0 16px">' . $e( $r['summary'] ) . '</p>';
		$text[] = $r['summary'];
		$text[] = '';
	}

	// Totais da carteira.
	$tc = array( 'cost' => 0, 'conversions' => 0, 'clicks' => 0 );
	$tp = $tc;
	foreach ( (array) ( isset( $r['clients'] ) ? $r['clients'] : array() ) as $c ) {
		foreach ( array( 'cost', 'conversions', 'clicks' ) as $k ) {
			$tc[ $k ] += isset( $c['totals']['current'][ $k ] ) ? (float) $c['totals']['current'][ $k ] : 0;
			$tp[ $k ] += isset( $c['totals']['previous'][ $k ] ) ? (float) $c['totals']['previous'][ $k ] : 0;
		}
	}
	$cpa  = $tc['conversions'] > 0 ? $tc['cost'] / $tc['conversions'] : 0;
	$cpap = $tp['conversions'] > 0 ? $tp['cost'] / $tp['conversions'] : 0;
	$kpi  = function ( $label, $value, $delta ) use ( $font ) {
		return '<td width="33%" style="padding:4px"><table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f6f8fb;border:1px solid #e3e7ef;border-radius:10px"><tr><td style="padding:12px 14px">' .
			'<div style="' . $font . 'font-size:11px;text-transform:uppercase;letter-spacing:.05em;color:#5b6475">' . esc_html( $label ) . '</div>' .
			'<div style="' . $font . 'font-size:20px;font-weight:700;margin-top:4px">' . $value . '</div><div style="margin-top:2px">' . $delta . '</div></td></tr></table></td>';
	};
	$h .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:0 0 18px"><tr>' .
		$kpi( 'Investimento (7 dias)', esc_html( dmads_email_brl( $tc['cost'] ) ), dmads_email_delta( $tc['cost'], $tp['cost'], false ) ) .
		$kpi( 'Conversões', esc_html( dmads_email_num( $tc['conversions'] ) ), dmads_email_delta( $tc['conversions'], $tp['conversions'], true ) ) .
		$kpi( 'CPA médio', esc_html( dmads_email_brl( $cpa ) ), dmads_email_delta( $cpa, $cpap, false ) ) .
		'</tr></table>';

	// Alertas.
	$alerts = (array) ( isset( $r['alerts'] ) ? $r['alerts'] : array() );
	if ( $alerts ) {
		$h     .= '<h2 style="' . $font . 'font-size:16px;margin:8px 0 10px">Alertas</h2>';
		$text[] = 'ALERTAS';
		foreach ( $alerts as $al ) {
			$al  = (array) $al;
			$lv  = isset( $lvl_col[ isset( $al['level'] ) ? $al['level'] : '' ] ) ? $lvl_col[ $al['level'] ] : $lvl_col['info'];
			$act = dmads_action_for( $al );
			$cla = dmads_claude_prompt_for( $al );
			$btns = '';
			if ( $act ) { $btns .= dmads_email_button( $act['label'] . ( $act['campaign'] ? ' · ' . $act['campaign'] : '' ), $act['url'], 'dark' ); }
			if ( $cla ) { $btns .= dmads_email_button( '💬 ' . $cla['label'], $cla['url'], 'primary' ); }
			$h  .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:0 0 10px;background:' . $lv[0] . ';border-left:4px solid ' . $lv[1] . ';border-radius:8px"><tr><td style="padding:12px 14px;' . $font . 'font-size:14px;line-height:20px">' .
				'<b style="color:' . $lv[1] . '">' . $e( isset( $al['title'] ) ? $al['title'] : '' ) . '</b> ' . $e( isset( $al['body'] ) ? $al['body'] : '' ) .
				( '' !== $btns ? '<div style="margin-top:6px">' . $btns . '</div>' : '' ) .
				'</td></tr></table>';
			$text[] = '- ' . ( isset( $al['title'] ) ? $al['title'] : '' ) . ' ' . ( isset( $al['body'] ) ? $al['body'] : '' ) . ( $act ? ' [' . $act['label'] . ': ' . $act['url'] . ']' : '' ) . ( $cla ? ' [Resolver com Claude: ' . $cla['url'] . ']' : '' );
		}
		$text[] = '';
	}

	// Prioridades do dia.
	$prios = (array) ( isset( $r['priorities'] ) ? $r['priorities'] : array() );
	if ( $prios ) {
		$h     .= '<h2 style="' . $font . 'font-size:16px;margin:18px 0 10px">Prioridades do dia</h2><table role="presentation" width="100%" cellpadding="0" cellspacing="0">';
		$text[] = 'PRIORIDADES DO DIA';
		foreach ( $prios as $i => $p ) {
			$p   = (array) $p;
			$h  .= '<tr><td width="34" valign="top" style="padding:4px 0"><div style="width:26px;height:26px;border-radius:13px;background:#f8c800;color:#101830;' . $font . 'font-weight:700;font-size:13px;line-height:26px;text-align:center">' . ( $i + 1 ) . '</div></td>' .
				'<td style="padding:4px 0 10px;' . $font . 'font-size:14px;line-height:20px"><b>' . $e( isset( $p['title'] ) ? $p['title'] : '' ) . '</b><br><span style="color:#3b4456">' . $e( isset( $p['body'] ) ? $p['body'] : '' ) . '</span></td></tr>';
			$text[] = ( $i + 1 ) . '. ' . ( isset( $p['title'] ) ? $p['title'] : '' ) . ' — ' . ( isset( $p['body'] ) ? $p['body'] : '' );
		}
		$h     .= '</table>';
		$text[] = '';
	}

	// Clientes.
	$ready = array();
	foreach ( (array) ( isset( $r['clients'] ) ? $r['clients'] : array() ) as $c ) {
		$c      = (array) $c;
		$st     = isset( $c['status'] ) ? (array) $c['status'] : array();
		$lv     = isset( $lvl_col[ isset( $st['level'] ) ? $st['level'] : '' ] ) ? $lvl_col[ $st['level'] ] : $lvl_col['info'];
		$cur    = isset( $c['totals']['current'] ) ? (array) $c['totals']['current'] : array();
		$prev   = isset( $c['totals']['previous'] ) ? (array) $c['totals']['previous'] : array();
		$ccost  = isset( $cur['cost'] ) ? (float) $cur['cost'] : 0;
		$cconv  = isset( $cur['conversions'] ) ? (float) $cur['conversions'] : 0;
		$pcost  = isset( $prev['cost'] ) ? (float) $prev['cost'] : 0;
		$pconv  = isset( $prev['conversions'] ) ? (float) $prev['conversions'] : 0;
		$ccpa   = $cconv > 0 ? $ccost / $cconv : 0;
		$pcpa   = $pconv > 0 ? $pcost / $pconv : 0;
		$h     .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:22px 0 0;border:1px solid #e3e7ef;border-radius:12px"><tr><td style="padding:16px 18px;border-top:4px solid #f8c800;border-radius:12px">';
		$h     .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr><td style="' . $font . 'font-size:17px;font-weight:700">' . $e( isset( $c['name'] ) ? $c['name'] : '' ) .
			( ! empty( $c['account'] ) ? ' <span style="font-size:12px;font-weight:400;color:#5b6475">' . $e( $c['account'] ) . '</span>' : '' ) . '</td>' .
			( ! empty( $st['label'] ) ? '<td align="right"><span style="display:inline-block;background:' . $lv[0] . ';color:' . $lv[1] . ';border-radius:999px;padding:3px 10px;' . $font . 'font-size:12px;font-weight:700">' . $e( $st['label'] ) . '</span></td>' : '' ) . '</tr></table>';
		if ( ! empty( $c['lead'] ) ) {
			$h .= '<p style="' . $font . 'font-size:14px;line-height:20px;color:#3b4456;margin:8px 0 10px">' . $e( $c['lead'] ) . '</p>';
		}
		$h .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f6f8fb;border-radius:8px;margin:0 0 10px"><tr>' .
			'<td style="padding:10px 12px;' . $font . 'font-size:12px;color:#5b6475">Custo<br><b style="font-size:15px;color:#101830">' . esc_html( dmads_email_brl( $ccost ) ) . '</b> ' . dmads_email_delta( $ccost, $pcost, false ) . '</td>' .
			'<td style="padding:10px 12px;' . $font . 'font-size:12px;color:#5b6475">Conversões<br><b style="font-size:15px;color:#101830">' . esc_html( dmads_email_num( $cconv, $cconv == (int) $cconv ? 0 : 1 ) ) . '</b> ' . dmads_email_delta( $cconv, $pconv, true ) . '</td>' . // phpcs:ignore Universal.Operators.StrictComparisons
			'<td style="padding:10px 12px;' . $font . 'font-size:12px;color:#5b6475">CPA<br><b style="font-size:15px;color:#101830">' . ( $ccpa ? esc_html( dmads_email_brl( $ccpa ) ) : '—' ) . '</b> ' . dmads_email_delta( $ccpa, $pcpa, false ) . '</td>' .
			'</tr></table>';
		$text[] = strtoupper( isset( $c['name'] ) ? $c['name'] : '' ) . ( ! empty( $st['label'] ) ? ' (' . $st['label'] . ')' : '' );
		if ( ! empty( $c['lead'] ) ) {
			$text[] = $c['lead'];
		}
		$text[] = 'Custo ' . dmads_email_brl( $ccost ) . ' · Conversões ' . dmads_email_num( $cconv, 1 ) . ' · CPA ' . ( $ccpa ? dmads_email_brl( $ccpa ) : '—' );
		foreach ( (array) ( isset( $c['suggestions'] ) ? $c['suggestions'] : array() ) as $s ) {
			$s    = (array) $s;
			$pr   = isset( $s['priority'] ) ? $s['priority'] : '';
			$pc   = isset( $prio_col[ $pr ] ) ? $prio_col[ $pr ] : '#5b6475';
			$s_ctx = array_merge( $s, array( 'client' => isset( $c['name'] ) ? $c['name'] : '' ) );
			$act  = dmads_action_for( $s_ctx );
			$cla  = dmads_claude_prompt_for( $s_ctx );
			$code = ! empty( $s['apply']['code'] ) ? $s['apply']['code'] : '';
			if ( $code ) {
				$ready[] = array( 'code' => $code, 'client' => isset( $c['name'] ) ? $c['name'] : '', 'summary' => isset( $s['apply']['summary'] ) ? $s['apply']['summary'] : ( isset( $s['title'] ) ? $s['title'] : '' ) );
			}
			$btns = '';
			if ( $act ) { $btns .= dmads_email_button( $act['label'] . ( $act['campaign'] ? ' · ' . $act['campaign'] : '' ), $act['url'], 'light' ); }
			if ( $cla ) { $btns .= dmads_email_button( '💬 ' . $cla['label'], $cla['url'], 'primary' ); }
			$h .= '<div style="border-top:1px solid #eef1f6;padding:10px 0 4px;' . $font . 'font-size:14px;line-height:20px">' .
				( $pr ? '<span style="display:inline-block;border:1px solid ' . $pc . ';color:' . $pc . ';border-radius:999px;padding:1px 8px;font-size:11px;font-weight:700;text-transform:uppercase;margin-right:6px">' . $e( $pr ) . '</span>' : '' ) .
				'<b>' . $e( isset( $s['title'] ) ? $s['title'] : '' ) . '</b><br><span style="color:#3b4456">' . $e( isset( $s['body'] ) ? $s['body'] : '' ) . '</span>' .
				( $code ? '<div style="margin-top:6px;' . $font . 'font-size:12px;color:#127a3e"><b>Alteração pronta ' . $e( $code ) . '</b> — para aplicar, diga no chat do Claude "aplica a ' . $e( $code ) . '"</div>' : '' ) .
				( '' !== $btns ? '<div>' . $btns . '</div>' : '' ) .
				'</div>';
			$text[] = '  - [' . $pr . '] ' . ( isset( $s['title'] ) ? $s['title'] : '' ) . ': ' . ( isset( $s['body'] ) ? $s['body'] : '' ) . ( $code ? ' (alteração pronta ' . $code . ')' : '' ) . ( $act ? ' [' . $act['label'] . ': ' . $act['url'] . ']' : '' ) . ( $cla ? ' [Resolver com Claude: ' . $cla['url'] . ']' : '' );
		}
		$h     .= '</td></tr></table>';
		$text[] = '';
	}

	// Alterações prontas.
	if ( $ready ) {
		$h     .= '<h2 style="' . $font . 'font-size:16px;margin:22px 0 10px">Alterações prontas para aplicar</h2><table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#e7f6ec;border-radius:10px"><tr><td style="padding:12px 14px;' . $font . 'font-size:14px;line-height:21px">';
		$text[] = 'ALTERAÇÕES PRONTAS PARA APLICAR (diga no chat do Claude "aplica a <código>")';
		foreach ( $ready as $a ) {
			$h     .= '<b>' . $e( $a['code'] ) . '</b> · ' . $e( $a['client'] ) . ' — ' . $e( $a['summary'] ) . '<br>';
			$text[] = '- ' . $a['code'] . ' · ' . $a['client'] . ' — ' . $a['summary'];
		}
		$h     .= '<span style="color:#3b4456;font-size:12px">Para aplicar, diga no chat do Claude "aplica a &lt;código&gt;".</span></td></tr></table>';
		$text[] = '';
	}

	// Notas extras (ex.: resumo do histórico, cartões criados).
	$notes = array_filter( array_map( 'trim', (array) ( isset( $opts['notes'] ) ? $opts['notes'] : array() ) ) );
	if ( $notes ) {
		$h .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:18px 0 0;background:#f6f8fb;border-radius:10px"><tr><td style="padding:12px 14px;' . $font . 'font-size:13px;line-height:20px;color:#3b4456">';
		foreach ( $notes as $n ) {
			$h     .= $e( $n ) . '<br>';
			$text[] = $n;
		}
		$h     .= '</td></tr></table>';
		$text[] = '';
	}

	// Rodapé com botões.
	$h .= '</td></tr><tr><td style="background:#101830;border-radius:0 0 14px 14px;padding:18px 26px">';
	$h .= '<div style="' . $font . 'font-size:12px;color:#c9cfdb;margin-bottom:6px">Abrir no painel</div>';
	$links = array( 'Relatório' => $app['relatorio'], 'Contas e fichas' => $app['contas'], 'Cliques dos sites' => $app['cliques'], 'Kanban' => $app['kanban'], 'Saldos' => $app['saldos'], 'Histórico' => $app['historico'] );
	if ( ! empty( $opts['drive_url'] ) && preg_match( '#^https://(docs|drive)\.google\.com/#', $opts['drive_url'] ) ) {
		$links['Arquivo no Drive'] = $opts['drive_url'];
	}
	foreach ( $links as $label => $url ) {
		$h     .= dmads_email_button( $label, $url, 'Relatório' === $label ? 'primary' : 'light' );
		$text[] = $label . ': ' . $url;
	}
	if ( ! empty( $r['source'] ) ) {
		$h .= '<div style="' . $font . 'font-size:11px;color:#8a93a6;margin-top:12px">' . $e( $r['source'] ) . '</div>';
	}
	$h .= '</td></tr></table></td></tr></table></body></html>';

	return array(
		'subject' => $subject,
		'html'    => $h,
		'text'    => implode( "\n", $text ),
	);
}

/** Destinatários permitidos para o envio pelo próprio painel (evita uso indevido). */
function dmads_report_email_recipients() {
	return apply_filters( 'dmads_report_email_recipients', array( 'cesar.dmarts@gmail.com', 'cesar@dmarts.com.br' ) );
}

/**
 * Envia o e-mail do relatório pelo WordPress (wp_mail), em HTML com versão em texto.
 *
 * @return array|WP_Error
 */
function dmads_send_report_email( $input ) {
	$input = (array) $input;
	$r     = dmads_get_report( isset( $input['date'] ) ? (string) $input['date'] : '' );
	if ( ! $r ) {
		return new WP_Error( 'dmads_not_found', 'Não há relatório nessa data.' );
	}
	$allowed = dmads_report_email_recipients();
	$to      = isset( $input['to'] ) ? sanitize_email( $input['to'] ) : $allowed[0];
	if ( ! in_array( $to, $allowed, true ) ) {
		return new WP_Error( 'dmads_to', 'Destinatário não permitido.' );
	}
	$m       = dmads_report_email( $r, $input );
	$subject = ( ! empty( $input['test'] ) ? '[TESTE] ' : '' ) . $m['subject'];
	$alt     = function ( $phpmailer ) use ( $m ) {
		$phpmailer->AltBody = $m['text']; // phpcs:ignore WordPress.NamingConventions.ValidVariableName
	};
	$err  = '';
	$fail = function ( $e ) use ( &$err ) {
		$err = is_wp_error( $e ) ? $e->get_error_message() : '';
	};
	add_action( 'phpmailer_init', $alt );
	add_action( 'wp_mail_failed', $fail );
	$ok = wp_mail( $to, $subject, $m['html'], array( 'Content-Type: text/html; charset=UTF-8' ) );
	remove_action( 'phpmailer_init', $alt );
	remove_action( 'wp_mail_failed', $fail );
	if ( ! $ok ) {
		return new WP_Error( 'dmads_mail', 'O WordPress não conseguiu enviar o e-mail: ' . ( $err ? $err : 'wp_mail falhou' ) . '. Use get-report-email e envie pelo Gmail.' );
	}
	return array( 'sent' => true, 'to' => $to, 'subject' => $subject, 'bytes' => strlen( $m['html'] ) );
}

add_action( 'rest_api_init', function () {
	register_rest_route(
		'dmarts-ads/v1',
		'/report-email',
		array(
			'methods'             => 'POST',
			'permission_callback' => function () {
				return current_user_can( DMADS_CAP );
			},
			'callback'            => function ( WP_REST_Request $req ) {
				$p = (array) $req->get_json_params();
				if ( ! empty( $p['preview'] ) ) {
					$r = dmads_get_report( isset( $p['date'] ) ? (string) $p['date'] : '' );
					return $r ? rest_ensure_response( dmads_report_email( $r, $p ) ) : new WP_Error( 'dmads_not_found', 'Não há relatório.', array( 'status' => 404 ) );
				}
				$res = dmads_send_report_email( $p );
				return is_wp_error( $res ) ? $res : rest_ensure_response( $res );
			},
		)
	);
} );

add_action( 'wp_abilities_api_init', function () {
	if ( ! function_exists( 'wp_register_ability' ) ) {
		return;
	}
	wp_register_ability(
		'dmarts-ads/send-report-email',
		array(
			'label'               => 'Enviar o e-mail do relatório (HTML)',
			'description'         => 'Envia pelo próprio painel (wp_mail) o e-mail do relatório salvo de uma data (ou o mais recente), em HTML com botões de ação e versão em texto, para cesar.dmarts@gmail.com. Opcional: drive_url (link do arquivo no Drive) e notes (linhas extras). Devolve sent=true ou erro.',
			'category'            => 'dmarts-ads',
			'input_schema'        => array(
				'type'       => 'object',
				'properties' => array(
					'date'      => array( 'type' => 'string', 'pattern' => '^\\d{4}-\\d{2}-\\d{2}$' ),
					'drive_url' => array( 'type' => 'string' ),
					'notes'     => array( 'type' => 'array', 'items' => array( 'type' => 'string' ) ),
				),
			),
			'execute_callback'    => 'dmads_send_report_email',
			'permission_callback' => function () {
				return current_user_can( DMADS_CAP );
			},
			'meta'                => array(
				'annotations'  => array( 'readonly' => false, 'destructive' => false, 'idempotent' => false ),
				'show_in_rest' => true,
				'mcp'          => array( 'public' => true ),
			),
		)
	);

	wp_register_ability(
		'dmarts-ads/get-report-email',
		array(
			'label'               => 'E-mail do relatório (HTML)',
			'description'         => 'Devolve o e-mail do relatório salvo de uma data (ou o mais recente): subject, html (com botões de ação nos alertas e sugestões, pronto para o Gmail send_message em htmlBody) e text (versão em texto para body). Opcional: drive_url (link do arquivo no Drive) e notes (linhas extras, ex.: "Histórico: 3 alterações importadas…", "2 cartões criados no Kanban").',
			'category'            => 'dmarts-ads',
			'input_schema'        => array(
				'type'       => 'object',
				'properties' => array(
					'date'      => array( 'type' => 'string', 'pattern' => '^\\d{4}-\\d{2}-\\d{2}$' ),
					'drive_url' => array( 'type' => 'string' ),
					'notes'     => array( 'type' => 'array', 'items' => array( 'type' => 'string' ) ),
				),
			),
			'execute_callback'    => function ( $input ) {
				$input = (array) $input;
				$r     = dmads_get_report( isset( $input['date'] ) ? (string) $input['date'] : '' );
				if ( ! $r ) {
					return new WP_Error( 'dmads_not_found', 'Não há relatório nessa data.' );
				}
				return dmads_report_email( $r, $input );
			},
			'permission_callback' => function () {
				return current_user_can( DMADS_CAP );
			},
			'meta'                => array(
				'annotations'  => array( 'readonly' => true ),
				'show_in_rest' => true,
				'mcp'          => array( 'public' => true ),
			),
		)
	);
} );
