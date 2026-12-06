# Vortexis Dental: testes executados e pendências

Executado em 27/11/2026, ambiente local (PHP 8 + MariaDB, Chrome headless). Somente dados fictícios. Nada foi executado no banco da Hostinger.

## Resultados reais

| Suíte | Resultado |
|---|---|
| `tests/dental/api_integration.py` (API real + banco descartável) | 16/16 OK |
| Regressão Nutrition / Physio / Aesthetics | 14/14, 17/17, 17/17 OK |
| Regressão Therapy (`api`, `billing`, `backup`, `delivery`, `integration`) | 30, 7, 5, 5, 14 OK |
| DOM + PWA de todos os produtos (`node --test ...`) | 72/72 OK |
| `node scripts/check.mjs` | OK |
| Navegação Playwright desktop e celular (390 px): 32 telas + 22 modais, edição de odontograma por clique e teclado, salvar, finalizar, comparar, executar procedimento com baixa | sem erros (único 401 é o `me` antes do login) |
| Portal (ativação por convite, login, horários, orçamentos, documentos, sem dado clínico, sem rolagem horizontal) | OK desktop e celular |
| Painel administrativo: preço/carência Dental salvos sem alterar os outros produtos; preço exibido em `site.php` | OK |
| Página comercial `vortexis-dental/` | sem erros, sem rolagem horizontal |
| Backup cifrado com `dt-files` → verify → restore em banco vazio | OK (arquivo restaurado idêntico) |
| `ROLLBACK.sql` em cópia restaurada | 41 tabelas `dt_*` removidas, 42 `nu_*` intactas, contas Dental suspensas; 011 reaplicada limpa |

### O que a suíte do Dental cobre

1. Assinatura pendente → cortesia com token `VD-`; token de outro produto recusado.
2. Sem sessão (401), CSRF inválido e Origin estranha (403).
3. Duplicidade, isolamento entre clínicas (incluindo convênio de outra clínica), SQLi e XSS armazenado como texto.
4. Agenda: cadeira obrigatória por procedimento, conflito de cadeira e de dentista, 4 requisições simultâneas → 1 sucesso, série recorrente atômica.
5. Perfis: gestor sem prontuário, recepção sem prontuário, estoque sem pacientes, dentista fora da equipe bloqueado, auxiliar redige mas não valida, membro inativado perde acesso.
6. Anamnese com modelo obrigatório, retificação versionada, marcadores, conteúdo cifrado no banco.
7. Odontograma: dente FDI inválido, decíduo em dentição permanente, face incisal em posterior, oclusal em anterior, faces vazias; revisão concorrente (409); auxiliar não finaliza; finalizado não é reescrito; adendo preserva o original; comparação; PDF; isolamento.
8. Periograma (6 sítios, limites) e ortodontia (medidas, eventos, retorno gera alerta, notas cifradas).
9. Plano → orçamento → aceite parcial: execução bloqueada antes do aceite, desconto acima do limite exige autorização, aceite antes de apresentar recusado, total aceito com desconto proporcional conferido por cálculo independente, parcelas somam o total, preço de item aceito preservado, baixa idempotente, estoque insuficiente não executa, comissão, relatório de produção.
10. Orçamento vencido não aceita e gera novo.
11. Estoque: lote repetido, idempotência, saldo insuficiente, descarte sem motivo, saldo negativo bloqueado sem política, só o gestor altera a política (auditada), lote vencido bloqueado, saída negativa autorizada e marcada, alerta, isolamento.
12. Financeiro: pagamento idempotente por convênio, excesso recusado, comissão no recebimento, estorno.
13. Convênios: pagamento sem valor e glosa sem observação recusados, conflito de versão, alerta de vencimento, isolamento.
14. Anexos (radiografia com dente, foto intraoral sem consentimento, arquivo disfarçado), documento liberado no portal, rascunho não liberável, PDF.
15. Portal: menor exige responsável, uso único do convite, só documentos liberados e orçamentos apresentados, nenhum dado clínico nem autorização de desconto, sessão do portal não acessa a equipe, revogação imediata.
16. Assinatura vencida em somente leitura, todos os relatórios, CSV/PDF, painel, produto não habilitado no Therapy, administração e preços.

## Pendências e limitações

- Homologar em aparelhos reais (instalação do PWA, câmera para fotos intraorais) e na Hostinger com dados fictícios.
- TISS/integração com operadoras, assinatura digital certificada e DICOM não fazem parte desta versão.
- Textos de termos (consentimento, orientações) são modelos: validar com o responsável técnico e o jurídico.
- `managed_systems.visible=0`: o Dental só aparece no site após você liberar em **Sistemas**.

## Arquivos alterados no núcleo existente

`server/app/{Products.php (novo), Core.php, Auth.php, Billing.php, Admin.php, Settings.php, PlatformContent.php}`, `scripts/backup.php`, `scripts/package.ps1`, `public_html/admin/assets/admin.js`, `public_html/sistema/assets/{actions.js, billing.js}`. Cópias anteriores em `release/dental-20261127/previous/`.

Mudança de comportamento: no painel administrativo, campos de produto ausentes no envio agora preservam o valor anterior para **todos** os produtos (antes, o Aesthetics voltava ao padrão).
