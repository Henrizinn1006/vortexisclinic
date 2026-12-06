# Vortexis Speech

Produto 06 do ecossistema Vortexis Clinic: gestão para fonoaudiólogos autônomos, consultórios e clínicas de fonoaudiologia. Mesmo projeto, banco e login do **Therapy**, **Aesthetics**, **Physio**, **Nutrition** e **Dental**, em PHP + MySQL na Hostinger. Não exige VPS, Node, Docker nem workers.

| Item | Caminho |
|---|---|
| Aplicativo (PWA próprio) | `public_html/speech/` → `https://vortexisclinic.com.br/speech/` |
| Portal do paciente / responsável | `public_html/speech/portal/` |
| Página comercial | `public_html/vortexis-speech/` |
| API JSON | `public_html/api/speech.php?r=...` |
| Backend | `server/speech/*.php` (fora da pasta pública) |
| Banco | `migrations/012_speech.sql` (46 tabelas `sp_*`) |
| Testes | `tests/speech/api_integration.py`, `tests/speech/pwa.test.mjs` |
| Demonstração local | `tests/speech/seed_demo.py` (recusa servidores fora de `development`) |
| Rollback | `docs/speech/ROLLBACK.sql` |

Veja também [PERMISSOES-E-ROTAS.md](PERMISSOES-E-ROTAS.md), [TESTES-E-PENDENCIAS.md](TESTES-E-PENDENCIAS.md) e o índice [../PRODUTOS.md](../PRODUTOS.md).

## O que o sistema faz

- **Pacientes e responsáveis:** cadastro com detecção de duplicidade, área de atendimento, contato de emergência, convênio. Responsáveis com papéis distintos (legal, financeiro, cuidador), escopo (agenda, atividades, documentos, financeiro) e vigência por vínculo; revogação imediata, inclusive do acesso ao portal.
- **Agenda:** visões diária/semanal/mensal, recorrência atômica, feriados (bloqueiam agendamento), lista de espera com encaminhamento para horário, presencial ou remoto, vínculo com episódio, lembrete por WhatsApp manual sem conteúdo clínico.
- **Anamnese:** modelos versionados por área e faixa etária; cada campo aceita valor, "não avaliado" ou "não se aplica". Marcadores de atenção (disfagia, perda auditiva etc.) aparecem no topo da ficha.
- **Avaliações por domínio:** linguagem, fala, fluência, voz, audição, motricidade orofacial, deglutição etc. Instrumentos cadastrados pela clínica com versão e confirmação de licença/direitos; instrumento já usado não tem campos alterados. Audição registra orelha e frequência.
- **Registros finalizados** ficam imutáveis; correções só por **adendo** (o original é preservado). Revisões de rascunho ficam versionadas.
- **Planos terapêuticos:** objetivos gerais e específicos com indicador, unidade, método, linha de base e meta; revisão periódica com alerta; objetivos removidos ficam suspensos (histórico preservado).
- **Sessões:** ligadas ao agendamento (uma por horário) e ao plano; presença, nível de auxílio, medidas por objetivo (unidade incompatível é recusada), rascunho → finalizada → adendo.
- **Evolução:** gráficos apenas com medidas de mesma unidade e método; ausência de registro aparece como lacuna; sem interpretação automática.
- **Atividades:** biblioteca própria com materiais e arquivos; tarefas para casa com frequência e prazo; adesão relatada pelo portal (um registro por dia e origem).
- **Episódios:** abertura, alta, pausa, abandono, encaminhamento (justificativa obrigatória) e reabertura autorizada.
- **Mídias:** áudio, vídeo, imagem e PDF validados por assinatura do arquivo, armazenados cifrados. Exigem consentimento de gravação/uso de imagem; para menores, também responsável legal ativo.
- **Documentos:** modelos versionados (inclui relatório), revisão antes do PDF, liberação para o portal. **Exportação clínica** autorizada registra destinatário, finalidade e seções.
- **Portal:** paciente ou responsável (menores exigem responsável). O responsável vê só o que o escopo do vínculo permite; a validade e o escopo são checados a cada requisição.
- **Pacotes e financeiro:** saldo e validade com controle de concorrência, consumo sem duplicidade; falta só é cobrada se a regra contratual estiver ligada **e** a cobrança for pedida no ato. Recebimentos (inclui convênio), estornos, despesas, repasses.
- **Relatórios:** financeiro, ocupação, faltas, sessões, lista de espera, retornos, pacientes, recebíveis, pacotes. CSV e PDF.

## Arquitetura

Mesmo desenho dos outros produtos: login central, sessão com tenant explícito, `sp_memberships` com convite, chaves compostas `(tenant_id,id)`, trava por tenant nas escritas e conteúdo clínico cifrado (XChaCha20-Poly1305) por registro e versão: anamneses, avaliações, planos, objetivos, sessões, episódios, adendos, tarefas e adesão, documentos e mídias. Acesso clínico exige permissão **e** estar na equipe de cuidado do paciente.

Registrado em `server/app/Products.php` (prefixo `sp`, namespace `SP`, token `VS-`, arquivos `sp-files`). Assinatura, administração, backup e preços públicos reconhecem o produto pelo registro.

## Instalação local

1. MySQL/MariaDB local e `config/clinic.php` com `environment => development`.
2. `php scripts/migrate.php` (aplica a 012).
3. `php -S 127.0.0.1:4173 -t public_html` e acesse `http://127.0.0.1:4173/speech/`.
4. Opcional: `python tests/speech/seed_demo.py --admin-email SEU_ADMIN --admin-password ...`

## Publicação na Hostinger

1. **Backup antes de tudo:** `php scripts/backup.php create ARQUIVO CHAVE` e `verify`, com cópia externa.
2. Envie `server/speech/`, `server/app/Products.php`, `public_html/speech/`, `public_html/vortexis-speech/`, `public_html/api/speech.php`, `public_html/admin/assets/admin.js`, `public_html/sistema/assets/{actions,billing}.js` e `migrations/012_speech.sql`. Não envie `config/`, `.tools/`, `qa/` nem `tests/`.
3. Rode `php scripts/migrate.php` **antes** de ativar o novo `Products.php` (o núcleo passa a consultar `sp_memberships`).
4. Pasta `var/clinic/sp-files` com 0700, fora de `public_html` (criada no primeiro upload). O backup já inclui `sp-files`.
5. Painel central: **Configurações** (preço e carência do Speech) → **Assinaturas e tokens** (tokens `VS-`) → **Sistemas** (visível só após homologação).
6. PHP 8.1+ com `sodium`, `pdo_mysql`, `mbstring`, `gd`, `fileinfo`; HTTPS; `upload_max_filesize`/`post_max_size` suficientes para os áudios e vídeos (sugestão: ≥ 32 MB).

**Cron:** não é obrigatório. Alertas de revisão de plano, sessões sem registro, pacotes e carência são calculados no acesso.

## Limitações conhecidas

- **Sem gravação, transcrição ou biometria:** o sistema recebe arquivos já gravados; não grava, não transcreve e não analisa voz/fala automaticamente.
- **Sem interpretação:** escores e medidas são os informados pelo profissional; não há normas, percentis nem sugestão diagnóstica. Instrumentos protegidos só podem ser cadastrados com direitos confirmados pela clínica.
- **Assinatura digital:** documentos e relatórios não têm assinatura qualificada (ICP-Brasil).
- **Teleatendimento:** o sistema só marca a sessão como remota e registra o consentimento; não fornece vídeo nem garante conformidade com as resoluções do CFFa sobre telefonoaudiologia.

## LGPD e CFFa/CRFa

- Dados de saúde e de crianças são sensíveis: conteúdo clínico cifrado, acesso só pela equipe de cuidado, auditoria encadeada, consentimentos com revogação, mídias exigem autorização de gravação/imagem e, para menores, responsável legal ativo.
- Responsáveis só veem o que o escopo do vínculo permite; revogar o vínculo derruba o portal na hora.
- O sistema **não diagnostica nem prescreve**. Prazo de guarda do prontuário, bases legais, termos e atendimento a titulares devem ser definidos pela clínica com o responsável técnico e o jurídico, conforme o Código de Ética da Fonoaudiologia e as resoluções do CFFa. Não há exclusão automática.

## Rollback

- Código: restaure `release/speech-*/previous/`. A 012 é aditiva; os outros produtos funcionam com ela aplicada.
- Banco: `docs/speech/ROLLBACK.sql`, somente com backup verificado e aprovação (apaga os dados do Speech). Testado localmente: remove as 46 tabelas `sp_*` sem tocar nos demais produtos, e a 012 reaplica limpa.
