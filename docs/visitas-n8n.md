# Inteligência de Visitas: como o n8n envia as etapas (v1.9.0)

## 1. Preparar a conta no painel
1. Abra **Painel > Visitas > Conexões**.
2. Cadastre a conta (Cgtec 758-837-1839, Fijitech 490-116-1088, Ferametais).
3. Clique em **Gerar chave** e copie a chave. Ela só aparece uma vez.
4. No n8n, crie uma credencial **Header Auth** com:
   - Name: `X-DMADS-Chave`
   - Value: a chave copiada

## 2. Nó HTTP padrão (copie em cada ponto do fluxo)
Configure o nó assim:
- Method: `POST`
- URL: `https://SEU-PAINEL/wp-json/dmarts-ads/v1/visitas/eventos`
- Authentication: Generic > Header Auth (a credencial acima)
- Body: JSON
- Settings: **Continue On Fail** ligado, Retry On Fail 3x. Se o painel cair, o atendimento continua.

```json
{
  "id": "{{ $json.event_id }}",
  "tipo": "agendada",
  "em": "{{ $now.toISO() }}",
  "dados": {
    "gclid": "{{ $json.gclid }}",
    "campanha": "{{ $json.campaign_name }}",
    "grupo": "{{ $json.ad_group_name }}",
    "termo": "{{ $json.search_keyword }}",
    "anuncio": "{{ $json.ad_id }}",
    "canal": "whatsapp",
    "cliente": "{{ $json.nome }}",
    "bairro": "{{ $json.bairro }}"
  }
}
```

O `id` é sempre o **event_id do ULC** (o mesmo da aba Leads). Ele liga todas as etapas da mesma visita. Reenviar o mesmo evento não duplica nada.

## 3. Onde colocar cada envio

| Fluxo | Momento | tipo | Campos importantes |
| --- | --- | --- | --- |
| CGTec-Whats-Evolution | Clique casado com a conversa (código ref ou janela de 5 min) | `clique` com `em` = horário do clique no ULC, depois `mensagem` com `em` = horário da 1ª mensagem | gclid, campanha, grupo, termo, canal |
| CGTec-Whats-Evolution | **Mensagem do atendente (fromMe)** | `resposta` | `espera_seg` = segundos desde a última mensagem do cliente sem resposta, `atendente` |
| CGTec-Whats-Evolution | Endereço recebido (marca Visita Agendada) | `agendada` | cliente, bairro |
| CGTec-Whats-Evolution | Upload da conversão offline | `google` | `google`: enviada ou erro, `google_obs` |
| Pós-Visita v1.2 | Técnico confirma que fez | `concluida` | `valor_total`, `valor_servico`, `orcamento`: aprovado/recusado |
| Pós-Visita v1.2 | Técnico informa que não aconteceu | `nao_realizada` | `obs` com o motivo |
| Pós-Visita v1.2 | Pagamento na maquininha | `atualizada` | `valor_total`, `valor_servico` finais |
| Qualquer um | Agendamento sem clique rastreado | `sem_clique` | use um id próprio, ex.: `wa-5561999998888-20261218` |

### Tempo de resposta (o dado mais importante)
Hoje o fluxo **ignora** as mensagens `fromMe`. Para medir o atendente:
1. Logo após o webhook do Evolution, antes do filtro `fromMe`, crie um ramo para `fromMe = true`.
2. Nesse ramo, procure o lead do número (mesma busca do fluxo atual). Se não houver lead, encerre.
3. Calcule `espera_seg` = agora − horário da última mensagem do cliente ainda sem resposta. Guarde esse horário na planilha ou no Static Data do n8n quando o cliente escrever.
4. Envie `tipo: resposta`. O painel guarda a **primeira** resposta e também a média de todas.

## 4. Importar o histórico (desde 01/05/2026)
Envie lotes de até 1000 eventos para a mesma URL:

```json
{ "origem": "importacao", "eventos": [ { "id": "...", "tipo": "clique", "em": "...", "dados": {} }, ... ] }
```

Use as abas Leads (clique), Conversões ADS (agendada) e Pós-Visita (concluida/atualizada com valores). Mande cada linha com o horário original em `em`. A ordem não importa, porque a etapa só avança.

## 5. Respostas da rota

| Código | Significado |
| --- | --- |
| 200 | Gravado. Resposta `{ok, repetidos, erros[]}`. |
| 401 | Chave ausente ou errada. |
| 409 | Recebimento desligado para a conta no painel. |
| 413 | Lote com mais de 1000 eventos. |

O horário sem fuso é lido como horário de Brasília.
