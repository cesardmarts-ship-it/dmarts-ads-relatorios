=== DM Arts — Relatórios Google Ads ===
Requires at least: 6.5
Tested up to: 7.3
Requires PHP: 7.4
Stable tag: 1.8.4
License: GPLv2 or later

Painel de relatórios diários de Google Ads, com o tema DM Arts.

== Como os relatórios chegam ==

1. MCP (Abilities API, WordPress 6.9+): abilities "dmarts-ads/save-report", "dmarts-ads/list-reports" e "dmarts-ads/get-report".
2. API REST (senha de aplicativo de um administrador):
   POST /wp-json/dmarts-ads/v1/reports            corpo: o JSON do relatório
   GET  /wp-json/dmarts-ads/v1/reports            lista as datas
   GET  /wp-json/dmarts-ads/v1/reports/AAAA-MM-DD relatório de uma data
3. Manual: Relatórios Ads > Importar relatório (JSON).

Um relatório por data: enviar de novo a mesma data substitui o anterior.
Só administradores (manage_options) veem o painel e usam a API.

== Formato (schema 1) ==

{
  "schema": 1,
  "date": "AAAA-MM-DD",
  "period": {"current": "29/11 a 05/12/2026", "previous": "22/11 a 28/11/2026"},
  "summary": "texto",
  "alerts": [{"level": "danger|warning|info", "title": "", "body": ""}],
  "priorities": [{"title": "", "body": ""}],
  "clients": [{
    "name": "", "account": "000-000-0000",
    "status": {"label": "Estável", "level": "success|warning|danger"},
    "lead": "texto",
    "totals": {"current": {"impressions":0,"clicks":0,"cost":0,"conversions":0}, "previous": {...}},
    "daily": [{"date": "AAAA-MM-DD", "cost": 0, "conversions": 0}],
    "extra_chart": {"title": "", "points": [{"label": "", "value": 0}]},   (opcional)
    "campaigns": [{"name": "", "current": {...}, "previous": {...}}],
    "suggestions": [{"priority": "alta|média|baixa", "title": "", "body": ""}]
  }],
  "source": "texto do rodapé"
}

== Atualizações ==

O plugin se atualiza pelo GitHub (cesardmarts-ship-it/dmarts-ads-relatorios, branch main).
Ative "Ativar atualizações automáticas" em Plugins para instalar sozinho, ou use a ability
"dmarts-ads/update-plugin" para instalar na hora. A origem é fixa no código.

== Changelog ==

= 1.12.0 =
* Saldos: em conta pré-paga, o saldo passa a ser lido no próprio Google Ads, e os créditos feitos pelo cliente entram sozinhos com data e valor (script de saldo versão 3, ou motor e ponte atualizados).
* Forma de pagamento nas recargas, com uma forma habitual por conta (o Google não informa esse dado).
* Crédito já registrado à mão não é contado duas vezes.

= 1.11.2 =
* Pausas: cada conta aceita várias pausas agendadas (ex.: Natal e Ano Novo), que rodam em sequência. Cada uma pode ser alterada ou cancelada; períodos que se cruzam são recusados. As pausas já cadastradas continuam valendo.

= 1.11.1 =
* Menu do topo de volta na barra (sem o botão ☰): Relatórios, Contas, Visitas, Kanban, Saldos e Histórico. Pausas, Cliques dos sites, IAs, tema, wp-admin e Sair ficam no botão "Mais" do canto superior direito.
* Ficha da conta e lista de contas mostram "Pausada até …" quando a conta está pausada.

= 1.11.0 =
* Nova tela Pausas: pausar e reativar a conta na hora ou agendar pausa e retorno (data e hora). Conta pausada não gera alerta de saldo nem de relatório e aparece como "Pausada até …".
* Opcional por conta: "Pausar e reativar também no Google Ads". O script de alerta de saldo (versão 2) pausa as campanhas ativas com o rótulo "DMADS pausa" e, no retorno, reativa só essas.
* Pausas e retornos entram no Histórico; o agente e as IAs recebem a situação de pausa da conta.

= 1.10.1 =
* IAs: "agendadas sem clique" passa a contar só visitas sem código de clique do anúncio (antes contava também as importadas sem o evento de clique).

= 1.10.0 =
* Nova tela "IAs": chaves só de leitura para GPT, Gemini e outras IAs (gerar, desligar, apagar; o painel guarda só o hash).
* Consultas em /wp-json/dmarts-ads/v1/ia/: contas, resumo, ranking (campanha, grupo, termo, canal), semanas e histórico. Sem dados pessoais de clientes. Limite de 300 consultas por hora por chave.
* Esquema OpenAPI em /ia/openapi para importar nas Ações do GPT personalizado. Cabeçalho da chave: X-DMADS-IA.

= 1.8.4 =
* Versão para celular em todas as telas: números em 2 colunas, alertas com o texto em largura total e os botões embaixo, Kanban deslizando uma coluna por vez, tabelas que rolam para o lado com a primeira coluna fixa, Saldos em cartões, sugestões sem estourar a largura.
* Topo: menu compacto no notebook e botão de menu até 1320 px (antes o topo passava da tela).
* Corrige "&gt;" aparecendo no lugar de ">" no Histórico, nas Contas e no Kanban.

= 1.8.3 =
* E-mail do relatório cerca de 40% menor: estilos repetidos viram classes no cabeçalho do e-mail.

= 1.8.2 =
* send-report-email usa o remetente padrão do WordPress e devolve o motivo quando o servidor não envia.

= 1.8.1 =
* Nova ability send-report-email: o próprio painel envia o e-mail do relatório em HTML (wp_mail), sem o agente precisar repassar o HTML. Rota REST /report-email para teste e prévia.

= 1.8.0 =
* Botões de ação também nos cartões do Kanban (sem atrapalhar o arrastar) e no e-mail do relatório.
* Nova ability get-report-email: e-mail do relatório em HTML (cabeçalho, totais, alertas, prioridades, blocos por cliente, alterações prontas e rodapé com botões), com versão em texto.
* add-tasks aceita "action" em cada cartão.

= 1.7.9 =
* Alertas do relatório ganham um botão de ação (Adicionar crédito, Alterar orçamento, Pausar campanha, Ver conversões, Ajustar locais etc.) que abre direto a tela certa da conta no Google Ads ou do painel. O agente pode indicar a ação no alerta (campo action); sem isso, o painel deduz pelo tipo do alerta.

= 1.7.8 =
* Retrato de configuração: locais de campanhas pausadas podem ficar de fora (contas com milhares de locais). O painel só compara locais de campanhas ativas nos dois retratos, sem registrar mudança falsa.

= 1.7.7 =
* Números de telefone transformados em link pela tag não ficam mais espremidos em temas que forçam largura fixa nos links (topo da Jabaquara).

= 1.7.6 =
* Cliques de teste (número falso 5511000000000) não disparam o evento dmads_contact no dataLayer, para não gerar conversões falsas no Google Ads.

= 1.7.5 =
* Ability delete-test-clicks: apaga do painel os cliques de teste (número falso 5511000000000).

= 1.7.4 =
* A tela Cliques mostra quando a ponte das planilhas rodou pela última vez, mesmo sem cliques novos.

= 1.7.3 =
* A tag também conta botões que abrem o WhatsApp por JavaScript (como o botão flutuante da Chama Quente), usando o número de WHATSAPP_CONFIG.

= 1.7.2 =
* A tag guarda também nome da campanha, grupo de anúncios, correspondência e rede (do modelo de URL do Google Ads).
* Fixos da Chama Quente com nome (comercial e 24 h).

= 1.7.1 =
* Nomes dos números de WhatsApp e telefone da Chama Quente (Nora, Alexandre, fixo).

= 1.7.0 =
* Tag de rastreamento dos sites (uma linha no cabeçalho): guarda a origem do visitante (gclid, UTMs, campanha) e registra cliques em WhatsApp, telefone, e-mail e formulário. Pode transformar números escritos como texto em links.
* Evento dmads_contact no dataLayer, para o GTM disparar conversões do Google Ads.
* Tela "Cliques": contatos por dia, origem, número, campanha, palavra, página e dispositivo; comparação com as conversões do Google; IPs com muitos cliques.
* Planilha de cada cliente como registro oficial, preenchida pela ponte dos cliques (Apps Script) a cada 5 minutos. O painel guarda 180 dias.
* Ability get-site-clicks para o agente diário (só contagens).

= 1.6.2 =
* Abilities list-ready-actions, get-ready-action e mark-action: protocolo para aplicar pelo chat as alterações prontas (simulação, confirmação, registro no histórico).
* O relatório mostra se cada alteração pronta foi aplicada, descartada ou falhou.

= 1.6.1 =
* Sugestões podem trazer uma alteração pronta para aplicar (contas conectadas à GIO), com código para pedir a aplicação no chat do Claude.

= 1.6.0 =
* Ficha da conta: seção "Campanhas: configuração e intenção". Cada campanha mostra a programação e os locais detectados e recebe a intenção (papel, CPA aceitável da campanha, motivo da programação e dos locais, travas, observações).
* Marcar horário ou locais como propositais faz o agente parar de sugerir mudá-los e avisar quando a configuração real fugir da intenção.
* Pelo chat: "update-profile" aceita "campaigns" com parte do nome da campanha.

= 1.5.0 =
* Nova tela Contas: resumo de cada cliente (situação, custo, conversões, CPA, saldo, tarefas abertas, última intervenção).
* Ficha da conta: contexto fixo (ramo, área atendida, horário, objetivo, CPA aceitável, ticket, verba, sazonalidade, restrições...) e notas fixas, com tendência, intervenções e configuração da conta na mesma página.
* Link "Ficha da conta" em cada cliente do relatório.
* Pelo chat do Claude: registrar intervenções (register-intervention) e atualizar a ficha (update-profile); o nome do cliente pode ser abreviado.
* O agente lê as fichas (get-profiles) antes de analisar.

= 1.4.0 =
* Alertas com ✓ Resolvido / Ciente e observação; lista "Alertas tratados" no relatório.
* Nova tela Histórico (geral e por conta): intervenções, importantes e alertas tratados, com filtros e efeito medido.
* Botão "+ Registrar" para anotar intervenções; cartões concluídos do Kanban e recargas entram no histórico sozinhos.
* Retrato diário das contas (status, lance, orçamento, redes, programação, locais, conversões) com detecção automática de mudanças.
* Cartão "Configuração da conta" com mapa de programação × conversões, locais e cidades de origem dos cliques.
* Marcadores de intervenção no gráfico de custo.
* Novas habilidades para o agente: add-events, list-events, set-event-effect, save-snapshots.
= 1.3.2 =
* Relatórios: colunas Saldo e Ritmo na Visão por cliente e card "Saldo estimado" em cada cliente, com os dados ao vivo da tela Saldos.

= 1.3.1 =
* Botões da tela Saldos mostram o resultado no próprio botão (✓ Salvo, ✓ Enviado, ✗ Falhou) e a linha alterada pisca em verde.
* Ponte do alerta de saldo (Google Apps Script) para contas em que o script de saldo não pode ser autorizado: lê a aba Saldo_Custos da planilha de exportação.

= 1.3.0 =
* Nova tela Saldos: saldo estimado por conta (saldo informado + recargas − custo), mínimo de operação por cliente, alerta por dias restantes, registro de recargas.
* Script único "Alerta de saldo" para todas as contas (de hora em hora), gerado na própria tela com o token.
* Alertas por e-mail e WhatsApp (Evolution API ou webhook), no máximo 1 por dia por conta e imediato quando zera.
* Ability dmarts-ads/list-balances para o relatório diário.

= 1.2.0 =
* Painel em tela cheia em /dmarts, só para administradores (quem não estiver logado vai para o login).
* Menu fixo no topo com o logo da DM Arts, Relatórios, Kanban, data, tema e Sair; menu recolhível no celular.
* Kanban de otimizações: A fazer, Em andamento, Aguardando cliente, Feito. Arrastar e soltar, filtro por cliente, novo cartão, mover pelo celular, excluir.
* Botão "+ Kanban" em cada sugestão do relatório.
* API REST /tasks e abilities dmarts-ads/add-tasks e dmarts-ads/list-tasks para o agente.

= 1.1.1 =
* As abilities de versão e de atualização passam a declarar parâmetros de entrada, para aparecerem em servidores MCP que exigem schema.

= 1.1.0 =
* Atualizações pelo GitHub (plugin-update-checker).
* Novas abilities: dmarts-ads/plugin-version e dmarts-ads/update-plugin.
* Versão exibida no topo do painel.

= 1.0.0 =
* Primeira versão: painel, histórico por data, tema claro/escuro, importação, REST e abilities.
