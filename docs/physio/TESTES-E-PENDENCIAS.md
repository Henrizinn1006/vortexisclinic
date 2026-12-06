# Vortexis Physio: testes executados e pendências

Data: 27/11/2026. Ambiente: PHP 8.3 CLI + MariaDB 10.11 locais, bancos descartáveis e somente dados fictícios. **Nada foi publicado nem executado no banco de produção.**

## Resultados reais

| Suíte | Resultado |
|---|---|
| `tests/physio/api_integration.py` (Physio, API real) | **17/17 aprovados**, sem warnings nem erros 500 no log do PHP |
| `tests/physio/pwa.test.mjs` | **3/3 aprovados** |
| Regressão Aesthetics `tests/aesthetics/api_integration.py` | **17/17 aprovados** |
| Regressão Therapy `tests/sistema/api_integration.py`, `billing`, `delivery`, `backup` | **30/30, 7/7, 5/5, 5/5 aprovados** |
| `tests/sistema/dom.test.mjs`, `billing.dom.test.mjs`, `pwa.test.mjs`, `tests/aesthetics/pwa.test.mjs`, `scripts/check.mjs` | aprovados |
| Backup e restauração manual | backup cifrado com anexo do Physio, restaurado em banco vazio: anexos e sessões recuperados, arquivo em `ph-files` restaurado |
| `ROLLBACK.sql` | executado num banco restaurado: removeu as 38 tabelas `ph_*` sem afetar Therapy e Aesthetics |
| Navegador real (Chrome headless + Playwright), 1366 px e 390 px | 17 telas e 13 abas da ficha do paciente sem erro de JavaScript, sem erro 500 e sem rolagem horizontal. Modais de avaliação, plano, sessão, programa, pacote, autorização, agendamento, modelo de avaliação, recurso e equipe abertos. Fluxos pela interface: rascunho de relatório de evolução e registro de sessão com dor |
| Painel central | filtro e catálogo com Physio, configurações de preço/carência do Physio salvas e publicadas em `site.php` sem apagar as do Aesthetics |

### O que a suíte do Physio cobre

- **Contratação/cortesia:** ambiente novo pendente (402). Token do Therapy e token inexistente recusados. Token `VP-` libera e o segundo resgate é idempotente.
- **Sessão, CSRF, XSS e SQLi:** 401 sem login. CSRF inválido e Origin estranha dão 403. Filtro com `' OR 1=1 --` sem efeito. HTML no nome devolvido como dado.
- **Pacientes:** CRUD, busca por nome e telefone, CPF inválido recusado, conflito de versão, arquivar e restaurar, isolamento (outra clínica recebe 404).
- **Agenda:** sala obrigatória, conflito do fisioterapeuta com capacidade 1, atendimento simultâneo com capacidade 3, limite da sala, equipamento com capacidade e em manutenção (`resource_unavailable`), alerta de manutenção e filtro por unidade.
- **Concorrência:** 4 reservas simultâneas no mesmo horário → exatamente 1 aprovada e 3 recusadas.
- **Recorrência:** série com horário ocupado não cria nenhuma sessão. Série de 6 criada, cancelamento aplicado às 5 seguintes. Lembrete do WhatsApp gerado.
- **Pacotes:** parcelas geradas, reserva de saldo, consumo na conclusão, conclusão dupla recusada, falta consumindo pela política do pacote, reabertura devolvendo a sessão, pacote sem política não consome falta, pacote de outro paciente recusado.
- **Convênio:** registro ANS validado, autorização com saldo reservado, falta não consome, conclusão consome, faturamento com controle de versão, aviso de que não há TISS, relatório, isolamento.
- **Clínico:** medida fora da faixa recusada, reavaliação sem plano recusada, finalização e bloqueio de edição, plano rascunho → ativo, alteração sem motivo recusada, versões do plano, sessão ligada a agendamento e plano (duplicada recusada, dor > 10 recusada), retificação com versão, contagem de sessões realizadas, revisão de metas, séries de medidas (diferença calculada só entre medidas compatíveis, lado diferente não comparado), alta exige avaliação final e bloqueia com sessão futura, plano encerrado não editável, linha do tempo, PDF do prontuário, conteúdo cifrado no banco.
- **Exercícios:** mídia `http://` recusada, PDF do programa bloqueado antes da aprovação, revisão exige motivo e volta a rascunho, adesão com nota cifrada.
- **Anexos:** PDF válido aceito; PDF com JavaScript/OpenAction, arquivo PHP disfarçado de JPEG e HTML recusados; arquivo cifrado no disco; outra clínica recebe 404; remoção auditada.
- **Documentos:** modelo preenchido sem placeholders, PDF, aceite registrado uma vez; relatório de evolução nasce rascunho, PDF bloqueado sem revisão, revisão exige confirmação, conteúdo cifrado.
- **Perfis:** a recepção recebe 403 em 12 rotas clínicas, financeiras e de equipe, mas agenda e cadastra. Fisioterapeuta sem vínculo recebe 403 e passa a ter acesso com agendamento; não altera avaliação de outro profissional. Financeiro não lê avaliações.
- **Financeiro:** pagamento parcial, idempotência, forma "convênio", estorno restaura saldo, comissão percentual por modalidade na conclusão, despesa paga.
- **Assinatura:** carência grava; expirado fica somente leitura (GET 200, POST 402); dados preservados.
- **Relatórios:** 9 relatórios em JSON, CSV e PDF; exportação bloqueada para a recepção; painel com indicadores.
- **Produtos separados:** conta só do Physio recebe `product_not_enabled` no Therapy e não acessa o Aesthetics; filtro do painel central por produto; administrador não entra no ambiente; catálogo oculto até publicação; token Physio não vale no Therapy.

Como rodar: `python tests/physio/api_integration.py --php caminho/do/php` e `node --test tests/physio/pwa.test.mjs`.

## Pendências e limitações

1. **Pagamento online do Physio não está implementado.** O acesso é por token, como no Aesthetics. Checkout, webhook e conciliação por produto ficam para a etapa de planos unificados. Por isso **não há teste de webhook do Physio**.
2. **TISS e integração com operadoras:** fora do escopo (pedido pelo prompt). Autorizações e faturamento de convênio são controle manual.
3. **Portal do paciente:** não existe. O programa domiciliar é entregue em PDF (ou impresso) pelo profissional, após aprovação; a adesão é relatada na sessão.
4. **Assinatura digital certificada (ICP-Brasil):** não há. PDFs trazem nome e registro CREFITO informado no cadastro da equipe. Requisitos de prontuário e assinatura devem ser validados com o COFFITO/CREFITO e o jurídico.
5. **Gráficos:** mostram valores e a diferença entre o primeiro e o último registro de medidas compatíveis. Não há interpretação, meta automática nem alerta clínico, por decisão de produto.
6. **Instalação do PWA em aparelhos físicos:** não testada. Manifest, escopo e service worker validados por teste automatizado.
7. **WhatsApp:** apenas link manual com a mensagem pronta.
8. **LGPD:** prazos de retenção, bases legais e exportação estruturada de todos os dados do titular precisam ser definidos com a clínica. Não há exclusão automática.
9. **MFA para contas privilegiadas:** não implementado (o núcleo não tem MFA).
10. **Código duplicado entre Aesthetics e Physio** (agenda, financeiro, assinatura): registrado como dívida técnica no README.
11. **Deploy:** a migration 009 precisa rodar antes de ativar `Auth.php`/`Core.php` novos. O Physio entra no catálogo com `visible=0`.

## Arquivos alterados no núcleo existente

- `server/app/Auth.php`: login aceita contas só do Physio.
- `server/app/Core.php`: `product_not_enabled` considera `ph_memberships`.
- `server/app/Billing.php`: produto `physio` com prefixo `VP-`.
- `server/app/Admin.php`: acesso, contagem de membros e lista de pessoas do Physio; filtro por produto; caminhos fixos `physio/` e `vortexis-physio/`; preços, carência e somente leitura do Physio (campos ausentes mantêm o valor salvo).
- `server/app/Settings.php`: criação de conta Physio pelo painel.
- `server/app/PlatformContent.php`: publica `plans.physio`.
- `public_html/admin/assets/admin.js`, `public_html/sistema/assets/billing.js`, `public_html/sistema/assets/actions.js`: produto Physio nas listas e configurações.
- `scripts/backup.php`: inclui e restaura `ph-files`.
- `README.md`, `scripts/package.ps1`: referência à documentação do Physio.
