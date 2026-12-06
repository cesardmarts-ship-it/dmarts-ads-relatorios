# DM Arts — Relatórios Google Ads

Plugin WordPress com o painel de relatórios diários de Google Ads da DM Arts.

- Painel em **wp-admin → Relatórios Ads**, com o tema DM Arts (claro/escuro) e histórico por data.
- Recebe relatórios pela API REST (`/wp-json/dmarts-ads/v1/reports`) ou pelas abilities do WordPress (MCP).
- Atualiza sozinho a partir deste repositório (branch `main`), via [plugin-update-checker](https://github.com/YahnisElsts/plugin-update-checker).

Para publicar uma versão nova: suba o número em `Version:` e `DMADS_VERSION` no arquivo principal, registre no changelog do `readme.txt` e faça commit em `main`. O WordPress pega a versão nova direto do branch.
