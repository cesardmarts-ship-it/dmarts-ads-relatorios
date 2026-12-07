"""Configuração inicial do motor (equivale ao script v3.1). Gera motor_config.json."""
import json

H = ['Aba', 'Ativa', 'Quando', 'Consulta', 'Consulta alternativa', 'Colunas', 'Opções', 'Clientes', 'Observação']
R = []

def row(aba, q, cols, opts='', alt='', obs='', clientes=''):
    R.append([aba, 'sim', 'completa', q, alt, '\n'.join(cols), opts, clientes, obs])

CAMP_COLS = [
    'ID = campaign.id', 'Campanha = campaign.name', 'Status = campaign.status', 'Status principal = campaign.primary_status',
    'Motivos do status = campaign.primary_status_reasons', 'Veiculação = campaign.serving_status', 'Tipo = campaign.advertising_channel_type',
    'Estratégia de lance = campaign.bidding_strategy_type',
    "CPA desejado = dinheiro(primeiro(campaign.maximize_conversions.target_cpa_micros, campaign.target_cpa.target_cpa_micros), '')",
    'ROAS desejado = primeiro(campaign.maximize_conversion_value.target_roas, campaign.target_roas.target_roas)',
    "CPC máximo = dinheiro(campaign.target_spend.cpc_bid_ceiling_micros, '')",
    'Orçamento diário = dinheiro(campaign_budget.amount_micros)', 'Orçamento compartilhado = simnao(campaign_budget.explicitly_shared)',
    'Rede de Pesquisa = simnao(campaign.network_settings.target_search_network)',
    'Parceiros de pesquisa = simnao(campaign.network_settings.target_partner_search_network)',
    'Rede de Display = simnao(campaign.network_settings.target_content_network)',
    'Segmentação de local = campaign.geo_target_type_setting.positive_geo_target_type',
    'Exclusão de local = campaign.geo_target_type_setting.negative_geo_target_type',
]
CAMP_BASE = ("campaign.id, campaign.name, campaign.status, campaign.primary_status, campaign.primary_status_reasons, "
             "campaign.serving_status, campaign.advertising_channel_type, campaign.bidding_strategy_type, "
             "campaign_budget.amount_micros, campaign_budget.explicitly_shared, "
             "campaign.network_settings.target_search_network, campaign.network_settings.target_partner_search_network, "
             "campaign.network_settings.target_content_network, campaign.geo_target_type_setting.positive_geo_target_type, "
             "campaign.geo_target_type_setting.negative_geo_target_type")
row('Config_Campanhas',
    "SELECT " + CAMP_BASE + ", campaign.maximize_conversions.target_cpa_micros, campaign.target_cpa.target_cpa_micros, "
    "campaign.maximize_conversion_value.target_roas, campaign.target_roas.target_roas, campaign.target_spend.cpc_bid_ceiling_micros "
    "FROM campaign WHERE campaign.status != 'REMOVED'",
    CAMP_COLS, alt="SELECT " + CAMP_BASE + " FROM campaign WHERE campaign.status != 'REMOVED'",
    obs='A alternativa roda sem os campos de lance se o Google recusar algum.')

row('Campanhas_Diario',
    "SELECT segments.date, campaign.name, campaign.advertising_channel_type, campaign.status, campaign_budget.amount_micros, "
    "metrics.impressions, metrics.clicks, metrics.cost_micros, metrics.conversions, metrics.conversions_value, "
    "metrics.search_impression_share, metrics.search_budget_lost_impression_share, metrics.search_rank_lost_impression_share "
    "FROM campaign WHERE segments.date DURING LAST_30_DAYS AND metrics.impressions > 0 ORDER BY segments.date DESC",
    ['Data = segments.date', 'Campanha = campaign.name', 'Tipo = campaign.advertising_channel_type', 'Status = campaign.status',
     'Orçamento diário = dinheiro(campaign_budget.amount_micros)', 'Impressões = numero(metrics.impressions)', 'Cliques = numero(metrics.clicks)',
     'Custo = dinheiro(metrics.cost_micros)', 'Conversões = numero(metrics.conversions)', 'Valor conv. = numero(metrics.conversions_value)',
     'Parcela impr. pesquisa = numero(metrics.search_impression_share)',
     'Parcela perdida (orçamento) = numero(metrics.search_budget_lost_impression_share)',
     'Parcela perdida (classificação) = numero(metrics.search_rank_lost_impression_share)'],
    opts='texto=Data')

row('Palavras_Chave_30d',
    "SELECT campaign.name, ad_group.name, ad_group_criterion.keyword.text, ad_group_criterion.keyword.match_type, "
    "ad_group_criterion.quality_info.quality_score, metrics.impressions, metrics.clicks, metrics.cost_micros, metrics.conversions, "
    "metrics.average_cpc FROM keyword_view WHERE segments.date DURING LAST_30_DAYS AND metrics.impressions > 0 "
    "ORDER BY metrics.cost_micros DESC LIMIT 500",
    ['Campanha = campaign.name', 'Grupo = ad_group.name', 'Palavra-chave = ad_group_criterion.keyword.text',
     'Correspondência = ad_group_criterion.keyword.match_type', 'Índice qualidade = ad_group_criterion.quality_info.quality_score',
     'Impressões = numero(metrics.impressions)', 'Cliques = numero(metrics.clicks)', 'Custo = dinheiro(metrics.cost_micros)',
     'Conversões = numero(metrics.conversions)', 'CPC médio = dinheiro(metrics.average_cpc)'])

row('Termos_Pesquisa_14d',
    "SELECT campaign.name, ad_group.name, search_term_view.search_term, metrics.impressions, metrics.clicks, metrics.cost_micros, "
    "metrics.conversions FROM search_term_view WHERE segments.date DURING LAST_14_DAYS AND metrics.clicks > 0 "
    "ORDER BY metrics.cost_micros DESC LIMIT 500",
    ['Campanha = campaign.name', 'Grupo = ad_group.name', 'Termo pesquisado = search_term_view.search_term',
     'Impressões = numero(metrics.impressions)', 'Cliques = numero(metrics.clicks)', 'Custo = dinheiro(metrics.cost_micros)',
     'Conversões = numero(metrics.conversions)'])

for aba, seg, h in [('Dispositivo_Hora_30d', 'segments.device', 'Dispositivo'), ('DiaSemana_Hora_30d', 'segments.day_of_week', 'Dia da semana')]:
    row(aba,
        f"SELECT {seg}, segments.hour, metrics.impressions, metrics.clicks, metrics.cost_micros, metrics.conversions "
        "FROM customer WHERE segments.date DURING LAST_30_DAYS",
        [f'{h} = {seg}', 'Hora = numero(segments.hour)', 'Impressões = numero(metrics.impressions)', 'Cliques = numero(metrics.clicks)',
         'Custo = dinheiro(metrics.cost_micros)', 'Conversões = numero(metrics.conversions)'])

row('Programacao',
    "SELECT campaign.name, campaign_criterion.ad_schedule.day_of_week, campaign_criterion.ad_schedule.start_hour, "
    "campaign_criterion.ad_schedule.start_minute, campaign_criterion.ad_schedule.end_hour, campaign_criterion.ad_schedule.end_minute, "
    "campaign_criterion.bid_modifier FROM campaign_criterion WHERE campaign_criterion.type = 'AD_SCHEDULE' AND campaign.status != 'REMOVED'",
    ['Campanha = campaign.name', 'Dia = campaign_criterion.ad_schedule.day_of_week',
     'Início = hhmm(campaign_criterion.ad_schedule.start_hour, campaign_criterion.ad_schedule.start_minute)',
     'Fim = hhmm(campaign_criterion.ad_schedule.end_hour, campaign_criterion.ad_schedule.end_minute)',
     'Ajuste de lance = ajuste(campaign_criterion.bid_modifier)'],
    opts='texto=Início,Fim')

row('Locais',
    "SELECT campaign.name, campaign_criterion.type, campaign_criterion.negative, campaign_criterion.location.geo_target_constant, "
    "campaign_criterion.proximity.radius, campaign_criterion.proximity.radius_units, campaign_criterion.proximity.address.city_name, "
    "campaign_criterion.proximity.address.street_address, campaign_criterion.bid_modifier FROM campaign_criterion "
    "WHERE campaign_criterion.type IN ('LOCATION', 'PROXIMITY') AND campaign.status != 'REMOVED'",
    ['Campanha = campaign.name', "Tipo = mapa(campaign_criterion.type, 'PROXIMITY', 'Raio', 'Local')",
     'Excluído = simnao(campaign_criterion.negative)',
     "Local = se(campaign_criterion.type, 'PROXIMITY', junta(', ', campaign_criterion.proximity.address.street_address, campaign_criterion.proximity.address.city_name), geo(campaign_criterion.location.geo_target_constant))",
     "Raio = se(campaign_criterion.type, 'PROXIMITY', junta(' ', campaign_criterion.proximity.radius, mapa(campaign_criterion.proximity.radius_units, 'MILES', 'mi', 'km')), '')",
     'Ajuste de lance = ajuste(campaign_criterion.bid_modifier)'])

row('Geo_30d',
    "SELECT segments.geo_target_city, metrics.impressions, metrics.clicks, metrics.cost_micros, metrics.conversions "
    "FROM user_location_view WHERE segments.date DURING LAST_30_DAYS AND metrics.clicks > 0",
    ["Cidade (local real do usuário) = geo(primeiro(segments.geo_target_city, '(sem cidade)'))", 'Impressões = numero(metrics.impressions)',
     'Cliques = numero(metrics.clicks)', 'Custo = dinheiro(metrics.cost_micros)', 'Conversões = numero(metrics.conversions)'],
    alt="SELECT segments.geo_target_city, metrics.impressions, metrics.clicks, metrics.cost_micros, metrics.conversions "
        "FROM geographic_view WHERE segments.date DURING LAST_30_DAYS AND metrics.clicks > 0",
    opts='agrupar=Cidade (local real do usuário); somar=Impressões,Cliques,Custo,Conversões; ordenar=Custo desc; max=200')

row('Conversoes',
    "SELECT conversion_action.name, conversion_action.category, conversion_action.type, conversion_action.status, "
    "conversion_action.counting_type, conversion_action.primary_for_goal, conversion_action.include_in_conversions_metric "
    "FROM conversion_action WHERE conversion_action.status != 'REMOVED'",
    ['Ação de conversão = conversion_action.name', 'Categoria = conversion_action.category', 'Tipo = conversion_action.type',
     'Status = conversion_action.status', "Contagem = mapa(conversion_action.counting_type, 'ONE_PER_CLICK', 'Uma por clique', 'Todas')",
     'Principal = simnao(conversion_action.primary_for_goal)', 'Entra em "Conversões" = simnao(conversion_action.include_in_conversions_metric)'])

row('Conversoes_Diario',
    "SELECT segments.date, segments.conversion_action_name, metrics.conversions, metrics.all_conversions FROM customer "
    "WHERE segments.date DURING LAST_30_DAYS AND metrics.all_conversions > 0 ORDER BY segments.date DESC",
    ['Data = segments.date', 'Ação de conversão = segments.conversion_action_name', 'Conversões = numero(metrics.conversions)',
     'Todas as conversões = numero(metrics.all_conversions)'], opts='texto=Data')

NEG = ['Nível', 'Onde', 'Palavra negativa', 'Correspondência']
row('Negativas',
    "SELECT campaign.name, campaign_criterion.keyword.text, campaign_criterion.keyword.match_type FROM campaign_criterion "
    "WHERE campaign_criterion.type = 'KEYWORD' AND campaign_criterion.negative = TRUE AND campaign.status != 'REMOVED' LIMIT 3000",
    ["Nível = 'Campanha'", 'Onde = campaign.name', 'Palavra negativa = campaign_criterion.keyword.text',
     'Correspondência = campaign_criterion.keyword.match_type'], obs='As 3 linhas da aba Negativas são somadas.')
row('Negativas',
    "SELECT campaign.name, ad_group.name, ad_group_criterion.keyword.text, ad_group_criterion.keyword.match_type FROM ad_group_criterion "
    "WHERE ad_group_criterion.type = 'KEYWORD' AND ad_group_criterion.negative = TRUE AND campaign.status != 'REMOVED' LIMIT 3000",
    ["Nível = 'Grupo'", "Onde = junta(' > ', campaign.name, ad_group.name)", 'Palavra negativa = ad_group_criterion.keyword.text',
     'Correspondência = ad_group_criterion.keyword.match_type'])
row('Negativas',
    "SELECT shared_set.name, shared_criterion.keyword.text, shared_criterion.keyword.match_type FROM shared_criterion "
    "WHERE shared_set.type = 'NEGATIVE_KEYWORDS' AND shared_criterion.type = 'KEYWORD' LIMIT 5000",
    ["Nível = junta('', 'Lista: ', shared_set.name)", "Onde = '(campanhas vinculadas)'", 'Palavra negativa = shared_criterion.keyword.text',
     'Correspondência = shared_criterion.keyword.match_type'], opts='opcional')

row('Anuncios',
    "SELECT campaign.name, ad_group.name, ad_group_ad.ad.id, ad_group_ad.ad.type, ad_group_ad.status, "
    "ad_group_ad.policy_summary.approval_status, ad_group_ad.ad_strength, ad_group_ad.ad.final_urls FROM ad_group_ad "
    "WHERE ad_group_ad.status != 'REMOVED' AND campaign.status != 'REMOVED' AND ad_group.status != 'REMOVED' LIMIT 1000",
    ['Campanha = campaign.name', 'Grupo = ad_group.name', "ID do anúncio = junta('', ad_group_ad.ad.id)", 'Tipo = ad_group_ad.ad.type',
     'Status = ad_group_ad.status', 'Aprovação = ad_group_ad.policy_summary.approval_status', 'Força do anúncio = ad_group_ad.ad_strength',
     'URL final = ad_group_ad.ad.final_urls'], opts='texto=ID do anúncio')

row('Alteracoes_14d',
    "SELECT change_event.change_date_time, change_event.change_resource_type, change_event.resource_change_operation, "
    "change_event.changed_fields, change_event.user_email, change_event.client_type, change_event.campaign, "
    "change_event.change_resource_name FROM change_event WHERE change_event.change_date_time >= '{D-14}' "
    "AND change_event.change_date_time <= '{D+1}' ORDER BY change_event.change_date_time DESC LIMIT 1000",
    ['Data e hora = change_event.change_date_time', 'Recurso = change_event.change_resource_type',
     'Operação = change_event.resource_change_operation', 'Campos alterados = change_event.changed_fields',
     'Usuário = change_event.user_email', 'Origem = change_event.client_type', 'Campanha = campanha(change_event.campaign)',
     'Recurso alterado = change_event.change_resource_name'], opts='texto=Data e hora')

AJ = [['Chave', 'Valor', 'Para que serve'],
      ['versao', '1', 'Aumente ao mudar as consultas: cada conta refaz a exportação completa na próxima hora.'],
      ['forcar_completa', '', 'Data e hora (AAAA-MM-DDTHH:MM:SS-03:00): pede uma exportação completa a todas as contas na próxima execução.'],
      ['horas_entre_completas', 20, 'Intervalo mínimo entre exportações completas.'],
      ['janela_madrugada', '4 a 6', 'Horário (das X às Y horas) da exportação completa diária.']]

json.dump({'consultas': [H] + R, 'ajustes': AJ}, open('/home/claude/scripts/motor_config.json', 'w'), ensure_ascii=False, indent=1)
print(len(R), 'linhas')
