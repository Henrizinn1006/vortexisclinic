# Vortexis Physio

Produto 03 do ecossistema Vortexis Clinic: gestão de fisioterapia e reabilitação, para fisioterapeutas autônomos e clínicas. Roda no mesmo projeto, no mesmo banco e com o mesmo login do **Vortexis Therapy** e do **Vortexis Aesthetics**, em PHP + MySQL na Hostinger. Não exige VPS, Node, Docker nem workers.

| Item | Caminho |
|---|---|
| Aplicativo (PWA próprio) | `public_html/physio/` → `https://vortexisclinic.com.br/physio/` |
| Página comercial | `public_html/vortexis-physio/` |
| API JSON | `public_html/api/physio.php?r=...` |
| Backend | `server/physio/*.php` (fora da pasta pública) |
| Banco | `migrations/009_physio.sql` (tabelas `ph_*`) |
| Testes | `tests/physio/api_integration.py`, `tests/physio/pwa.test.mjs` |
| Demonstração local | `tests/physio/seed_demo.py` (recusa servidores fora de `development`) |
| Rollback | `docs/physio/ROLLBACK.sql` |

Veja também [PERMISSOES-E-ROTAS.md](PERMISSOES-E-ROTAS.md) e [TESTES-E-PENDENCIAS.md](TESTES-E-PENDENCIAS.md).

## O que o sistema faz

- **Agenda** por fisioterapeuta, unidade, sala e equipamento. Visões dia, semana e mês. Capacidade de atendimento simultâneo por fisioterapeuta (1 a 20) e por sala ou equipamento. Equipamento em manutenção fica indisponível. Séries recorrentes (até 60 sessões) criadas inteiras ou não criadas. Fluxo agendado → confirmado → em atendimento → concluído, com falta, cancelamento (inclusive da série), reagendamento e reabertura auditada. Lembrete por WhatsApp manual, sem dado clínico.
- **Avaliações e reavaliações** com modelos por especialidade (ortopédica, esportiva, neurológica, respiratória, outra) e versões. Medidas tipadas: dor 0–10, amplitude em graus, força 0–5, equilíbrio, capacidade funcional, mobilidade e numérica livre, com faixa validada no servidor, instrumento e lado. Rascunho → finalizada → retificações versionadas com motivo.
- **Gráficos longitudinais** que comparam somente medidas compatíveis (mesma chave, unidade, instrumento e lado). Mostram valores e diferença numérica, sem interpretação.
- **Plano terapêutico** com objetivos, indicadores, metas e prazos, frequência, intervenções e precauções. Estados rascunho/ativo/suspenso/alta/encerrado. Cada alteração vira versão com motivo. Alta exige avaliação final vinculada e nenhuma sessão futura no plano.
- **Sessões realizadas** ligadas ao agendamento e ao plano: previstas × realizadas × faltas, dor antes/depois, técnicas, parâmetros, exercícios, resposta, intercorrências e orientações. Retificação com histórico.
- **Biblioteca de exercícios** da clínica (mídia só https). **Programa domiciliar** com PDF liberado apenas após aprovação, revisão que volta a rascunho e registro de adesão.
- **Prontuário cronológico** e exportação em PDF com o registro CREFITO do profissional.
- **Anexos privados** (exames, imagens, encaminhamentos): imagens reprocessadas com GD, PDFs com conteúdo ativo recusados, tudo cifrado em `var/clinic/ph-files`.
- **Documentos** (consentimento, orientação, declaração, encaminhamento) com modelos versionados e registro de aceite. **Relatório de evolução**: o sistema monta um rascunho factual (datas, contagens, medidas) e o PDF só sai depois que o fisioterapeuta edita e confirma a revisão.
- **Pacotes** com validade e política de falta e de cancelamento tardio. **Convênios** com autorizações (número, guia, sessões, validade, valor por sessão) e status de faturamento manual, sem TISS.
- **Financeiro**: contas a receber e a pagar, pagamentos parciais com idempotência, estornos, forma "convênio", comissões por modalidade (na conclusão ou no recebimento).
- **Relatórios**: ocupação (jornada × capacidade), faltas, sessões, pacientes ativos, altas, pacotes, recebíveis, convênios, receitas, despesas e resultado. Exportação em CSV e PDF.
- **Assinatura** por token `VP-`, com carência e modo somente leitura configuráveis no painel central.

## Arquitetura

O desenho é o mesmo do Aesthetics: login central, sessão com tenant explícito (`ph_tenant`), `ph_memberships` com convite, chaves compostas `(tenant_id,id)` em todas as tabelas `ph_*`, trava por tenant nas escritas e conteúdo clínico cifrado com XChaCha20-Poly1305 (avaliações, planos e suas versões, sessões e retificações, programas, notas de adesão, documentos e anexos). Dinheiro em `DECIMAL(12,2)` no banco e centavos no PHP.

**Dívida técnica registrada:** os módulos `server/physio/` foram criados a partir dos do Aesthetics (mesmo padrão, prefixos diferentes). Isso mantém os produtos independentes, mas duplica código de agenda, financeiro e assinatura. Um núcleo compartilhado por produto é a refatoração recomendada antes do Produto 04 crescer.

## Instalação local

1. MySQL/MariaDB local e `config/clinic.php` com `environment => development`.
2. `php scripts/migrate.php` (aplica a 009).
3. `php -S 127.0.0.1:4173 -t public_html` e acesse `http://127.0.0.1:4173/physio/`.
4. Opcional: `python tests/physio/seed_demo.py --admin-email SEU_ADMIN --admin-password ...`

## Publicação na Hostinger

1. **Backup antes de tudo:** `php scripts/backup.php create ARQUIVO CHAVE` e `verify`, com cópia externa.
2. Envie `server/physio/`, `public_html/physio/`, `public_html/vortexis-physio/`, `public_html/api/physio.php`, `migrations/009_physio.sql` e os arquivos alterados do núcleo (lista em TESTES-E-PENDENCIAS.md). Não envie `config/` nem `.tools/`.
3. Rode `php scripts/migrate.php` **antes** de ativar o novo `Auth.php`/`Core.php`, porque eles consultam `ph_memberships`.
4. Pasta `var/clinic/ph-files` com 0700, fora de `public_html` (é criada no primeiro upload).
5. Painel central: **Configurações** (preços, carência e somente leitura do Physio) → **Assinaturas e tokens** (produto "Vortexis Physio") → **Sistemas** (deixar visível só após homologação).
6. Homologue com dados fictícios e teste a instalação do PWA em aparelhos reais.

Cron: não é obrigatório. Vencimento de pacotes e autorizações, alertas e assinatura são calculados no acesso. O backup diário passa a incluir `ph-files`.

## Rollback

- Código: restaure os arquivos de `release/physio-*/previous/`. A migration 009 é aditiva: Therapy e Aesthetics funcionam com ela aplicada.
- Banco: `docs/physio/ROLLBACK.sql`, somente com backup verificado e aprovação. Ele apaga os dados do Physio.
