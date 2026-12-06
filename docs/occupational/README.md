# Vortexis Occupational

Produto 07 do ecossistema Vortexis Clinic: gestão para terapeutas ocupacionais, consultórios, clínicas de reabilitação e centros de desenvolvimento infantil. Atende crianças, adolescentes, adultos e idosos em contextos clínico, domiciliar, escolar, laboral e comunitário, sem impor protocolo. Mesmo projeto, banco e login do **Therapy**, **Aesthetics**, **Physio**, **Nutrition**, **Dental** e **Speech**, em PHP + MySQL na Hostinger. Não exige VPS, Node, Docker nem workers.

| Item | Caminho |
|---|---|
| Aplicativo (PWA próprio) | `public_html/occupational/` → `https://vortexisclinic.com.br/occupational/` |
| Portal do paciente / responsável | `public_html/occupational/portal/` |
| Página comercial | `public_html/vortexis-occupational/` |
| API JSON | `public_html/api/occupational.php?r=...` |
| Backend | `server/occupational/*.php` (fora da pasta pública) |
| Banco | `migrations/013_occupational.sql` (50 tabelas `oc_*`) · [BANCO.md](BANCO.md) |
| Testes | `tests/occupational/api_integration.py`, `tests/occupational/pwa.test.mjs` |
| Demonstração local | `tests/occupational/seed_demo.py` (recusa servidores fora de `development`) |
| Configuração sem segredos | `config/clinic.example.php` (o projeto usa este arquivo no lugar de `.env`; o Occupational não acrescenta variáveis) |
| Rollback | `docs/occupational/ROLLBACK.sql` |

Veja também [PERMISSOES-E-ROTAS.md](PERMISSOES-E-ROTAS.md), [TESTES-E-PENDENCIAS.md](TESTES-E-PENDENCIAS.md) e o índice [../PRODUTOS.md](../PRODUTOS.md).

## O que o sistema faz

- **Pacientes e responsáveis:** identificação, contatos, nascimento, contexto de atendimento, encaminhamento, necessidades de acessibilidade e contato de emergência. **Endereço cifrado**, mostrado só sob demanda a quem cadastra ou atende, com auditoria. Representante legal, cuidador e responsável financeiro distintos, com escopo, vigência e revogação.
- **Agenda:** diária, semanal e mensal por profissional, unidade e sala; recorrência atômica, bloqueios, feriados, lista de espera, confirmação, remarcação, cancelamento, falta e realizado, com histórico. Modalidade: consultório, remoto (se habilitado), **visita domiciliar** e **escola** (somente com autorização registrada) ou comunitário. O endereço do domicílio não é copiado para a agenda. Lembrete por WhatsApp manual sem conteúdo clínico. Fuso horário configurável.
- **Perfil ocupacional (anamnese):** queixa, prioridades do paciente e da família, rotina, interesses, histórico de saúde, ambiente, rede de apoio, escolaridade ou trabalho, tecnologias assistivas, barreiras, facilitadores e precauções; modelos versionados por contexto e faixa etária; cada campo aceita valor, "não avaliado" ou "não se aplica"; fonte das informações registrada.
- **Avaliações:** AVD, AIVD, participação (estudo, trabalho, brincar, lazer, convívio) e habilidades (motoras fina e grossa, coordenação bilateral, planejamento motor, processamento sensorial, atenção e organização), por contexto. Cada item registra nível de apoio, frequência, valor com unidade, método, adaptações, observação e **fonte: relato do paciente, relato do cuidador ou observação clínica**. Instrumentos cadastrados com versão, referência e licença (direito de uso confirmado); sem normas embutidas nem diagnóstico automático.
- **Prontuário:** linha do tempo, episódios de cuidado, rascunho → finalizado; depois, só **adendos** com autor, data e justificativa.
- **Metas e planos:** atividade-alvo, contexto, linha de base, nível de apoio, indicador, critério de alcance, prazo, prioridade, revisão e com quem foi acordada. Medida por **nível de apoio (ordinal)**, numérica (unidade) ou qualitativa. A escala de apoio é configurável e fica gravada em cada meta e avaliação.
- **Sessões:** metas trabalhadas, tarefas, materiais, duração, nível de apoio, respostas, barreiras, intercorrências e orientações; ligadas à agenda e ao plano sem duplicar cobrança; rascunho, revisão e finalização.
- **Evolução:** por meta, área, ambiente e período. Níveis de apoio aparecem como **categorias** (sem média nem linha contínua); escalas, unidades ou métodos diferentes nunca se misturam; lacunas de registro aparecem como lacunas; revisões de plano e metas atingidas são indicadas; sem prognóstico.
- **Episódios:** alta, pausa, abandono e encaminhamento com justificativa; reabertura registrada.
- **Atividades:** biblioteca privada com objetivo, contexto, materiais, instruções, adaptações, supervisão, segurança, tags, arquivos e **categorias configuráveis**. Atividades para casa com frequência, duração, orientações, condições de segurança (obrigatórias quando a atividade exige supervisão) e prazo; adesão e dificuldades relatadas.
- **Recursos:** salas, equipamentos, materiais e tecnologias assistivas com localização, quantidade, disponibilidade, higienização, manutenção e incidentes; **reserva por atendimento** (acompanha remarcação; conflito verificado no servidor); **empréstimos** com prazo, condição e devolução.
- **Adaptação ambiental e de rotina:** barreira, adaptação proposta, responsável, contexto, prazo, resultado e acompanhamento do uso do recurso assistivo, versionado.
- **Portal:** paciente ou responsável (menores exigem responsável), escopo por vínculo: horários, atividades liberadas com orientações e segurança, documentos liberados, registro de adesão. Revogação imediata; prontuário nunca é publicado.
- **Documentos:** modelos versionados (relatórios, declarações, orientações de rotina, encaminhamentos, termos), revisão antes do PDF, histórico. **Relatório de evolução** por período e metas selecionadas, rascunho factual revisado pelo profissional. **Compartilhamento com escola ou equipe externa** só com autorização registrada (e responsável legal para menores), destinatário e finalidade.
- **Anexos:** imagem, vídeo e PDF com finalidade, autor, data e autorização (vídeo, imagem do paciente, imagem de ambiente privado); MIME real e conteúdo validados; nomes aleatórios, cifrados fora da pasta pública, sem URL pública, sem análise por IA.
- **Financeiro e pacotes:** serviços, avulso, pacotes com saldo e validade (concorrência e idempotência), parcelas, descontos, convênio, recebimentos, estornos, despesas, repasses, fluxo de caixa; falta só é cobrada com regra contratual.
- **Relatórios e painel:** atendimentos do dia, retornos, pacientes ativos, metas a revisar, registros pendentes, sessões restantes, empréstimos abertos e indicadores financeiros conforme permissão.

## Arquitetura

Mesmo desenho dos outros produtos (login central, tenant explícito, `oc_memberships`, chaves compostas, trava por tenant, conteúdo clínico cifrado por registro e versão). Registrado em `server/app/Products.php` (prefixo `oc`, namespace `OC`, token `VO-`, arquivos `oc-files`). Módulos novos deste produto: `Resources.php` (recursos, reservas, empréstimos) e `Adaptations.php`.

## Instalação local

1. MySQL/MariaDB local e `config/clinic.php` com `environment => development`.
2. `php scripts/migrate.php` (aplica a 013).
3. `php -S 127.0.0.1:4173 -t public_html` e acesse `http://127.0.0.1:4173/occupational/`.
4. Opcional: `python tests/occupational/seed_demo.py --admin-email SEU_ADMIN --admin-password ...`

## Publicação na Hostinger

1. **Backup antes de tudo:** `php scripts/backup.php create ARQUIVO CHAVE` e `verify`, com cópia externa.
2. Envie `server/occupational/`, `server/app/Products.php`, `public_html/occupational/`, `public_html/vortexis-occupational/`, `public_html/api/occupational.php`, `public_html/admin/assets/admin.js`, `public_html/sistema/assets/{actions,billing}.js` e `migrations/013_occupational.sql`. Não envie `config/`, `.tools/`, `qa/` nem `tests/`.
3. Rode `php scripts/migrate.php` **antes** de ativar o novo `Products.php`.
4. Pasta `var/clinic/oc-files` com 0700, fora de `public_html` (criada no primeiro upload). O backup já inclui `oc-files`.
5. Painel central: **Configurações** (preço e carência do Occupational) → **Assinaturas e tokens** (tokens `VO-`) → **Sistemas** (visível só após homologação). Nenhum preço foi fixado no código.
6. PHP 8.1+ com `sodium`, `pdo_mysql`, `mbstring`, `gd`, `fileinfo`; HTTPS; `upload_max_filesize`/`post_max_size` ≥ 16 MB.

**Cron:** não é obrigatório. Alertas (metas a revisar, registros pendentes, empréstimos atrasados, recursos indisponíveis, adaptações vencidas) são calculados no acesso.

## Limitações conhecidas

- **Sem IA e sem recomendações automáticas:** o sistema não sugere atividades, dispositivos, adaptações nem exposição sensorial e não gera prognóstico.
- **Instrumentos:** sem testes protegidos nem normas embutidas; só o que a clínica cadastrar com direito de uso.
- **Assinatura digital:** documentos sem assinatura qualificada (ICP-Brasil); aceite registrado não equivale a ela.
- **Teleatendimento:** só marca a sessão como remota com link manual; não fornece vídeo nem garante conformidade.
- **MFA:** o login central atual não oferece segundo fator; se for exigência, precisa ser implementado no núcleo antes de dados reais.
- **Webhooks de cobrança clínica:** não há integração de pagamento para cobranças aos pacientes; a assinatura do software segue o fluxo central existente.

## LGPD e COFFITO/CREFITO

- Dados de saúde e de crianças são sensíveis: conteúdo clínico e endereço cifrados, acesso só pela equipe de cuidado, auditoria sem conteúdo clínico, consentimentos com revogação, imagens e vídeos exigem autorização e, para menores, responsável legal ativo; compartilhamento externo exige autorização e finalidade.
- Responsáveis veem só o escopo do vínculo; revogar derruba o portal na hora. Quem sai da equipe perde o acesso.
- Expiração da assinatura não apaga dados (somente leitura).
- O sistema **não diagnostica nem prescreve**. Finalidades, bases legais, retenção do prontuário, representação de menores e atendimento a titulares devem ser validados pela clínica com o responsável técnico e o jurídico, conforme as normas do COFFITO. Não publique com dados reais sem essa validação e sem HTTPS e backups cifrados testados.

## Rollback

- Código: restaure `release/occupational-*/previous/`. A 013 é aditiva; os outros produtos funcionam com ela aplicada.
- Banco: `docs/occupational/ROLLBACK.sql`, somente com backup verificado e aprovação (apaga os dados do Occupational). Testado localmente: remove as 50 tabelas `oc_*` sem tocar nos demais produtos, e a 013 reaplica limpa.
