# Vortexis Vet: testes executados e pendências

Ambiente: PHP 8 + MariaDB 10.11 local, bancos descartáveis `vortexis_v2_test_*`, somente dados fictícios. Data: 03/12/2026.

## Resultados reais

| Verificação | Resultado |
|---|---|
| `tests/vet/api_integration.py` | 16/16 OK |
| Regressão das APIs: sistema (14), Aesthetics (17), Physio (17), Nutrition (14), Dental (16), Speech (12), Occupational (14), Medical (16), Management (21, com o novo teste do adaptador Vet) | todas OK |
| DOM/PWA (`tests/sistema` + `*/pwa.test.mjs`, inclui 6 do Vet) | 99/99 OK |
| `scripts/check.mjs` | OK |
| `scripts/vet-cron.php` | OK; segunda execução não duplica lembretes |
| Backup cifrado → verificação → restauração em banco vazio | OK, contagens `vt_*` idênticas (animais, tutores, vínculos, pesagens, preventivos, lotes, movimentações, orçamentos, internações, lembretes, auditoria) |
| `ROLLBACK.sql` no banco restaurado | OK: 0 tabelas `vt_*`, migration removida, Medical intacto |
| Navegador (Chrome/Playwright) como gestora que atende: 34 telas (inclui 14 abas da ficha do animal e a ficha do tutor) + 22 modais, desktop e celular 390 px | sem erros de JavaScript, sem HTTP 5xx, sem rolagem horizontal |
| Navegador como auxiliar e como recepção | menu reduzido; áreas sem permissão bloqueadas pelo servidor |
| Portal do tutor (celular): convite → ativação → agenda, vacinas, documentos e retorno; troca entre os dois animais da tutora | sem erros |

### O que a suíte cobre

1. Assinatura pendente, token `VVT-` (token de outro produto recusado), espécies iniciais, **dona do ambiente sem acesso clínico**, segundo fator opcional.
2. Sem sessão = 401 (inclusive portal); CSRF e `Origin` inválidos = 403; **isolamento entre clínicas** (animal, tutor, endereço, preventivos, orçamentos); injeção em busca; XSS guardado como texto.
3. **Papéis**: recepção, financeiro e auxiliar sem prontuário (recepção nem com permissão personalizada); auxiliar registra peso e sinais vitais e lê a carteira, mas não prevê vacina; CRMV marcado como não verificado; fila sem motivo clínico.
4. **Tutor-animal**: animal sem tutor recusado, duplicidade (confirmação), microchip repetido recusado, escopo exige "recebe informações", revogação com histórico, último vínculo protegido, unificação (espécie diferente recusada, recepção não pode), óbito.
5. **Concorrência na agenda** (4 simultâneas, 1 vence), chegada → atendimento → concluir exige atendimento finalizado, feriado, lembrete sem detalhe clínico.
6. Atendimento: outro veterinário lê mas não edita, finalização com hash, edição bloqueada, **adendo**, conteúdo cifrado, auditoria de leitura.
7. Peso (zero recusado, marcação de erro), sinais vitais fora da faixa e pressão incompleta recusados, unidades.
8. **Vacinas**: previsão no passado recusada, **lote vencido recusado**, aplicação com lote do estoque dá baixa, próxima previsão criada, lembretes bloqueados sem autorização, pendentes com autorização, envio manual.
9. **Estoque**: saldo insuficiente, **4 consumos simultâneos não deixam saldo negativo**, lote vencido bloqueado, perda exige motivo, idempotência, **controle especial bloqueado**, alerta de mínimo, recepção sem acesso.
10. **Orçamentos**: desconto e alteração de preço exigem permissão, preço por unidade, revisão, enviado não edita, cobrança só após aceite e uma única vez, **aceite não vira pagamento**, vencido não pode ser aceito.
11. **Financeiro**: tutor financeiro na cobrança, pagamento parcial, idempotência, pagamento acima do saldo recusado, estorno, webhook com HMAC e deduplicação, estorno fora de ordem recusado, relatório de inadimplência.
12. **Documentos**: sem CRMV não finaliza, atestado não suportado, receita exige declarar ausência de controlados, verificação por código, PDF real, modelo com dados do animal/tutor/CRMV; **anexo inválido recusado**, foto vira perfil, **arquivo sem permissão negado** (recepção 403, outra clínica 404).
13. **Portal**: exige consentimento, mostra só os animais do tutor, animal de outro tutor 403, vacina prevista, documento só após liberação, PDF, pedido de retorno, sem acesso ao prontuário, **revogar vínculo tira o animal na hora**, revogar acesso encerra a sessão.
14. **Internação**: módulo desligado recusa, leito ocupado, auxiliar não evolui, administração exige ordem ativa, não feito exige justificativa, auxiliar não vê evolução, ordem suspensa bloqueia, óbito atualiza o animal, encerrada não aceita registro, conteúdo cifrado.
15. Assinatura vencida = somente leitura com dados preservados; token revogado não ativa.
16. Painel e 13 relatórios; segundo fator ativado passa a ser exigido.

## Pendências e limites conhecidos

- Sem provedor de mensagens: lembretes são enviados manualmente pelo WhatsApp (nada é marcado como entregue sozinho).
- Sem receita eletrônica, assinatura digital certificada, medicamentos de controle especial e integração com laboratórios.
- Sem monitoramento em tempo real na internação (é registro).
- CRMV não é verificado junto ao CFMV/CRMV.
- Preços dos planos Vet não estão fixos no código: definidos no painel central.
- Publicação no site (`managed_systems`) fica a critério da administração.
