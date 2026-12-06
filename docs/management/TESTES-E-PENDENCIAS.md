# Vortexis Management: testes executados e pendências

Ambiente: PHP 8 + MariaDB 10.11 local, bancos descartáveis `vortexis_v2_test_*`, somente dados fictícios. Data: 03/12/2026.

## Resultados reais

| Verificação | Resultado |
|---|---|
| `tests/management/api_integration.py` | 19/19 OK (suíte repetida várias vezes durante o desenvolvimento, sempre verde no fim) |
| Regressão das APIs: sistema (30), billing (7), delivery (5), backup (5), Aesthetics (17), Physio (17), Nutrition (14), Dental (16), Speech (12), Occupational (14) | todas OK |
| DOM/PWA (`tests/sistema` + `*/pwa.test.mjs`, inclui 5 do Management) | 87/87 OK |
| `scripts/check.mjs` | OK |
| Backup cifrado → verificação → restauração em banco vazio | OK, contagens `mg_*` idênticas |
| `ROLLBACK.sql` no banco restaurado | OK: 0 tabelas `mg_*`, tabelas dos outros produtos intactas |
| Navegador (Chrome/Playwright): 36 telas + 21 modais como gestora, desktop e celular 390 px; telas da recepção | sem erros de JavaScript, sem HTTP 5xx, sem rolagem horizontal no celular |
| Convite por link no navegador: token sai da URL, cadastro, menu do papel | OK |

### O que a suíte cobre

1. Assinatura pendente → token `VM-` (token de outro produto recusado); `managed_systems` invisível.
2. Sem sessão = 401; CSRF e `Origin` inválidos = 403.
3. Convite: só hash no banco, uso único, revogado, expirado, e-mail diferente, só titular convida gestor.
4. **Duas clínicas e profissional compartilhado**: seletor explícito, outra pessoa não seleciona clínica alheia, isolamento.
5. **Recepção sem acesso clínico/financeiro**, CPF mascarado para o financeiro, profissional vê só a própria agenda e não agenda.
6. **Permissões por unidade** na agenda, recepção, menu e agendamento; profissional fora da unidade recusado.
7. **Conflitos**: profissional, sala, equipamento, encaixe com motivo, bloqueio, manutenção, jornada, feriado por unidade e **4 requisições simultâneas** (1 vence).
8. Transições inválidas, histórico, falta só após o horário, recorrência tudo-ou-nada, cancelamento de série, remarcação com vínculo, conflito de versão.
9. Fila por chegada, disponibilidade (com aviso sem jornada), lembrete, lista de espera, encaminhamentos.
10. **Financeiro**: cobrança única por atendimento, excesso recusado, **pagamento parcial**, várias formas, **idempotência**, estorno compensatório (único), parcelas sem perder centavos, unidade única por pagamento, **pagamentos concorrentes**, conciliação e caixa.
11. **Webhook**: assinatura errada, timestamp velho, estorno fora de ordem (409 sem gravar), processado, **repetido**, conteúdo trocado, valor acima do saldo, lançamento inexistente.
12. **Repasses**: percentual congelado, **mudança de regra não altera o passado**, sobreposição recusada, lote fechado/aprovado/pago idempotentes, segregação na aprovação, **estorno depois do fechamento vira item negativo sem mexer no lote fechado**, extrato do profissional.
13. **Estoque**: lote obrigatório, saldo insuficiente, **4 saídas concorrentes**, transferência idempotente, ajuste exige motivo, alertas de mínimo e validade, política de saldo negativo.
14. **Consistência dos relatórios**: painel (realizados, faltas com denominador, faturado) = relatório; drill-down; exportação com token de 3 downloads, só para quem pediu, PDF real, auditoria; recepção sem relatórios financeiros.
15. **Evento de produto (Speech)**: vínculo só para quem gerencia os dois ambientes, evento somente leitura com `uid`, nota clínica nunca exposta, **conflito com o produto**, revogação.
16. Isolamento entre clínicas, SQL injection em busca e filtros, XSS armazenado devolvido como texto, auditoria.
17. Suspensão sem perder histórico e reativação.
18. Cron: lembretes deduplicados, retentativa, falha final vira alerta.
19. Administração central cria conta Management e mostra os preços `mg_*`.

## Pendências e limitações

- **Não testado em navegador real de celular** (só emulação 390 px) nem com leitor de tela.
- Sem integração com gateway real (contrato genérico) e sem provedor de mensagens.
- Estorno parcial não existe (estorno é integral).
- Adaptadores Medical (`test_15b`) e Vet (`test_15c`) implementados em 03/12/2026: somente leitura e sem motivo clínico; no Vet o teste também confirma que o nome do animal não aparece. Suíte do Management: 21/21 OK.
- Cron precisa ser configurado manualmente na Hostinger.
- Integração lida por fixture SQL no teste (ambiente Speech criado direto no banco descartável); o vínculo em si usa a API real.

## Arquivos alterados no núcleo existente

`server/app/Products.php` (registro), `public_html/admin/assets/admin.js`, `public_html/sistema/assets/{actions.js, billing.js}` (Management nas listas de produto), `server/{dental,speech,occupational}/Domain.php` (**correção**: PDFs desses produtos saíam com o cabeçalho "VORTEXIS NUTRITION"), `scripts/package.ps1`, `docs/PRODUTOS.md`, `README.md`, `release/README.md`. Cópias anteriores em `release/management-20261203/previous/`.
