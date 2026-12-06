# Vortexis Medical: testes executados e pendências

Ambiente: PHP 8 + MariaDB 10.11 local, bancos descartáveis `vortexis_v2_test_*`, somente dados fictícios. Data: 03/12/2026.

## Resultados reais

| Verificação | Resultado |
|---|---|
| `tests/medical/api_integration.py` | 16/16 OK |
| Regressão das APIs: sistema (30), Aesthetics (17), Physio (17), Nutrition (14), Dental (16), Speech (12), Occupational (14), Management (20, com o novo teste do adaptador Medical) | todas OK |
| DOM/PWA (`tests/sistema` + `*/pwa.test.mjs`, inclui 6 do Medical) | 93/93 OK |
| `scripts/check.mjs` | OK |
| Backup cifrado → verificação → restauração em banco vazio | OK, contagens `md_*` idênticas (consultas, documentos, exames, segundo fator, pacientes) |
| `ROLLBACK.sql` no banco restaurado | OK: 0 tabelas `md_*`, migration removida, contas Medical suspensas |
| Navegador (Chrome/Playwright): login + segundo fator, 26 telas (inclui 11 abas da ficha) + 18 modais como médica-gestora, desktop e celular 390 px | sem erros de JavaScript, sem HTTP 5xx, sem rolagem horizontal no celular |
| Navegador como recepção | menu reduzido, áreas clínicas e financeiras bloqueadas, "Chegou" coloca o paciente na fila |

### O que a suíte cobre

1. Assinatura pendente, token `VMD-` (token de outro produto recusado), **segundo fator** obrigatório, código errado, código de recuperação de uso único, chave não fica em claro no banco; **dona do ambiente sem acesso clínico**.
2. Sem sessão = 401 (inclusive portal); CSRF e `Origin` inválidos = 403; **isolamento entre clínicas**; injeção em busca.
3. **Papéis**: gestora, recepção, financeiro e auditor sem conteúdo clínico (recepção nem com permissão personalizada); fila sem motivo clínico; médico fora da equipe não lê; médico desativado perde acesso; CRM marcado como não verificado.
4. Fluxo recepção → chegada → fila → médico abre a consulta → **concluir exige consulta finalizada**; chegada só no dia; conflito com intervalo.
5. **Concorrência na agenda** (4 requisições simultâneas, 1 vence), feriado, lista de espera, recorrência, retorno.
6. Consulta: catálogo exige licença, busca de códigos, **código fora do catálogo recusado**, conflito de versão, finalização com hash, edição bloqueada depois, **adendo**, versões, conteúdo cifrado, auditoria de leitura.
7. Alergias (destaque na consulta, inativação com motivo), medicamento sem unidade recusado, sinais vitais com faixa e pressão completa, medida marcada como erro.
8. Exames: resultado numérico sem unidade recusado, **interpretação separada e versionada**, adendo, pedido vira "com resultado".
9. Documentos: **sem CRM não finaliza**, rascunho não vai ao portal, finalização exige confirmação, **verificação por código**, PDF real, prescrição exige declarar ausência de controlados, anulação.
10. Portal: documento só aparece após liberação explícita, PDF, pedido de retorno (um aberto por vez), recepção agenda o pedido; portal não acessa prontuário.
11. Duplicidade e **unificação** (recepção não pode; move a consulta, esconde a origem, bloqueia edição, auditoria, equipe de cuidado copiada).
12. Convênios e guias: uma guia por atendimento, aviso de que nada é transmitido, glosa exige motivo, pagamento parcial e integral geram recebimento, relatório de guias, previsto × faturado × recebido; pagamento parcial, idempotência e estorno.
13. **Webhook**: segredo mostrado uma vez e cifrado, assinatura errada, timestamp velho, estorno fora de ordem (409), processado, **repetido**, conteúdo trocado, valor acima do saldo, tenant inexistente.
14. Painel por papel e filtros, todos os relatórios, CSV, recepção sem relatório financeiro, alertas.
15. **Assinatura vencida** = somente leitura; **token revogado** não ativa.
16. Convite expirado; redefinição do segundo fator (não de si mesma) com auditoria.

## Pendências e limitações

- **Não testado em celular real** (só emulação 390 px) nem com leitor de tela.
- **Sem receita eletrônica, assinatura digital ICP-Brasil, prescrição de controlados, TISS eletrônico ou teleconsulta.** São limitações deliberadas desta versão.
- Nenhum catálogo de códigos vem junto: a clínica importa o que tem licença para usar.
- Gateway de pagamento só pelo contrato genérico do webhook (nenhum provedor real integrado); lembretes por WhatsApp são manuais.
- CRM/UF não é verificado junto ao conselho.
- O teste do adaptador no Management usa fixture SQL para criar o ambiente Medical; o vínculo usa a API real.
- Prontuário tem prazo legal de guarda: o rollback com apagamento só deve ser usado após exportação e backup guardado pelo prazo exigido.

## Arquivos alterados no núcleo existente

`server/app/Products.php` (registro), `server/management/Integrations.php` (adaptador Medical), `public_html/admin/assets/admin.js`, `public_html/sistema/assets/{actions.js, billing.js}` (Medical nas listas de produto), `tests/management/api_integration.py` (teste do adaptador), `scripts/package.ps1`, `docs/PRODUTOS.md`, `README.md`, `release/README.md`, `docs/management/TESTES-E-PENDENCIAS.md`. Cópias anteriores em `release/medical-20261203/previous/`.
