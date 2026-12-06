# Vortexis Speech: testes executados e pendências

Executado em 27–28/11/2026, ambiente local (PHP 8 + MariaDB, Chrome headless). Somente dados fictícios. Nada foi executado no banco da Hostinger.

## Resultados reais

| Suíte | Resultado |
|---|---|
| `tests/speech/api_integration.py` (API real + banco descartável) | 12/12 OK |
| Regressão Dental / Nutrition / Physio / Aesthetics | 16/16, 14/14, 17/17, 17/17 OK |
| Regressão Therapy (`api`, `billing`, `backup`, `delivery`, `integration`) | 30, 7, 5, 5, 14 OK |
| DOM + PWA de todos os produtos (`node --test ...`) | 77/77 OK |
| `node scripts/check.mjs` | OK |
| Navegação Playwright desktop e celular (390 px): 32 telas + 24 modais, sessão com medida atualizando o gráfico, anamnese com "Não avaliado" | sem erros |
| Portal do responsável (convite, ativação, horários, atividades com registro de adesão, documentos liberados, sem rolagem horizontal) | OK desktop e celular |
| Painel administrativo: preço/carência do Speech salvos sem alterar os outros produtos; preço exibido em `site.php` | OK |
| Página comercial `vortexis-speech/` | sem erros, sem rolagem horizontal (desktop e celular) |
| Backup cifrado com áudio em `sp-files` → verify → restore em banco vazio | OK (235 tabelas, contagens iguais, áudio restaurado idêntico) |
| `ROLLBACK.sql` em cópia restaurada | 46 tabelas `sp_*` removidas, 189 restantes intactas, contas Speech suspensas; 012 reaplicada limpa |

### O que a suíte do Speech cobre

1. Assinatura pendente → cortesia com token `VS-`; token de outro produto recusado.
2. Sem sessão (401), CSRF inválido e Origin estranha (403).
3. Pacientes, responsáveis com papéis/escopo/vigência, duplicidade, isolamento entre clínicas, XSS armazenado como texto.
4. Agenda: conflito, feriado, lista de espera, recorrência, sessão remota, vínculo com episódio.
5. Perfis: recepção e financeiro sem prontuário, profissional fora da equipe bloqueado, membro inativado perde acesso.
6. Anamnese por área/faixa etária com "não avaliado / não se aplica", finalizar, edição recusada, adendo preserva original, conteúdo cifrado no banco.
7. Instrumentos (direitos obrigatórios, campos travados após uso), avaliações por domínio, audição com orelha e frequência, séries separadas por unidade/método.
8. Episódio → plano → objetivos → sessão com medidas (unidade incompatível recusada, sessão duplicada recusada) → gráficos com lacunas → alta com justificativa → reabertura.
9. Atividades, tarefas, adesão (uma por dia/origem), portal do responsável restrito ao escopo, revogação imediata.
10. Mídias: consentimento de gravação, menor sem responsável legal recusado, arquivo disfarçado recusado; documentos liberados; exportação clínica com destinatário e finalidade.
11. Pacotes com requisições simultâneas (sem consumo duplicado), falta sem regra contratual não gera cobrança, financeiro.
12. Assinatura vencida em somente leitura, relatórios, CSV/PDF, produto não habilitado em outro sistema, administração e preços.

## Pendências e limitações

- Homologar em aparelhos reais (instalação do PWA, upload de áudio/vídeo do celular) e na Hostinger com dados fictícios.
- Verificar `upload_max_filesize`/`post_max_size` da hospedagem para vídeos.
- Modelos de anamnese, termos e relatórios são exemplos: validar com o responsável técnico e o jurídico.
- `managed_systems.visible=0`: o Speech só aparece no site após você liberar em **Sistemas**.

## Arquivos alterados no núcleo existente

`server/app/Products.php`, `public_html/admin/assets/admin.js`, `public_html/sistema/assets/{actions.js, billing.js}`, `scripts/package.ps1`, `docs/PRODUTOS.md`, `README.md`, `release/README.md`. Cópias anteriores em `release/speech-20261128/previous/`.
