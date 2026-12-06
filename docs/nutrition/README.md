# Vortexis Nutrition

Produto 04 do ecossistema Vortexis Clinic: gestão de nutrição clínica, para nutricionistas autônomos e clínicas. Roda no mesmo projeto, no mesmo banco e com o mesmo login do **Therapy**, do **Aesthetics** e do **Physio**, em PHP + MySQL na Hostinger. Não exige VPS, Node, Docker nem workers.

| Item | Caminho |
|---|---|
| Aplicativo (PWA próprio) | `public_html/nutrition/` → `https://vortexisclinic.com.br/nutrition/` |
| Portal do paciente (opcional) | `public_html/nutrition/portal/` |
| Página comercial | `public_html/vortexis-nutrition/` |
| API JSON | `public_html/api/nutrition.php?r=...` |
| Backend | `server/nutrition/*.php` (fora da pasta pública) |
| Banco | `migrations/010_nutrition.sql` (42 tabelas `nu_*`) |
| Testes | `tests/nutrition/api_integration.py`, `tests/nutrition/pwa.test.mjs` |
| Demonstração local | `tests/nutrition/seed_demo.py` (recusa servidores fora de `development`) |
| Rollback | `docs/nutrition/ROLLBACK.sql` |

Veja também [PERMISSOES-E-ROTAS.md](PERMISSOES-E-ROTAS.md) e [TESTES-E-PENDENCIAS.md](TESTES-E-PENDENCIAS.md).

## O que o sistema faz

- **Pacientes** com busca, arquivamento e **detecção de duplicidade** (CPF, e-mail, telefone ou nome + nascimento) somente dentro da mesma clínica. **Equipe de cuidado** por paciente: o nutricionista só abre o prontuário de quem está na sua equipe (vínculo criado ao agendar, ao cadastrar ou pelo gestor).
- **Agenda** por nutricionista, sala e equipamento, presencial ou **teleatendimento** (link https da sala informado pela clínica; o Vortexis não grava nem transmite). Séries recorrentes inteiras ou nenhuma, conflitos verificados no servidor, falta, cancelamento, reagendamento, reabertura auditada e lembrete por WhatsApp manual. **Alerta de retorno** pelo prazo padrão configurável.
- **Prontuário**: anamnese com campos padrão (queixa, objetivos, histórico alimentar, condições informadas, medicamentos, suplementos, alergias, intolerâncias, preferências, restrições culturais, rotina, sono, atividade física, ingestão hídrica, hábito intestinal) mais **modelos versionados** com campos obrigatórios exigidos na finalização. Registros de consulta e anotações. Rascunho → finalizado → retificação com motivo e histórico. **Marcadores de alergia/restrição** da anamnese finalizada mais recente alimentam os alertas do planejamento.
- **Avaliação antropométrica**: peso, estatura, circunferências, dobras e composição medida por equipamento, com instrumento e técnica. Campo vazio = ausente; **zero é zero**. IMC com fórmula e versão (`nu-calc-1`). Estimativas só por método escolhido pelo nutricionista (Jackson & Pollock 3 dobras + Siri; Mifflin-St Jeor; Harris-Benedict revisada; valor informado com referência), com parâmetros e limitações gravados. O servidor **recusa** equações fora da população e da faixa etária de validação (crianças, adolescentes e gestantes não recebem fórmula de adulto).
- **Evolução**: gráficos e tabelas com valores reais de avaliações finalizadas, **medidas separadas de estimativas**, diferença numérica e nenhuma classificação. Comparação com a avaliação anterior.
- **Metas** individualizadas com situação registrada pelo nutricionista (sem avaliação automática) e histórico. **Exames** transcritos com resultado e referência do laudo, sem interpretação; correção com motivo e anulação.
- **Registros alimentares**: recordatório de 24 h, diário e frequência de consumo. Registros vindos do portal ficam marcados como **autorrelato**.
- **Biblioteca de alimentos** com fonte, versão e código da fonte, base por 100 g, 100 ml ou porção, 18 nutrientes, **dado ausente nunca vira zero** (traço, "tr", "NA" etc. são importados como sem dado), etiquetas de alergênicos, **medidas caseiras com fator específico do alimento** e importação CSV validada (tudo ou nada, com confirmação de direito de uso). **Receitas** com rendimento, composição por 100 g e por porção.
- **Editor de plano alimentar**: refeições, alimentos ou receitas em g/ml ou medida caseira, substituições, orientações, metas e **diferença** em relação à meta, totais por refeição e por dia (com aviso de total incompleto) recalculados no servidor, **alertas de alergia/restrição** do paciente. Rascunho com controle de versão → revisão confirmada (e ciência dos alertas, se houver) → **publicação com a composição congelada**. PDF e **lista de compras** apenas de versões publicadas. Modelos de plano reutilizáveis. **Nada é prescrito automaticamente.**
- **Portal do paciente** (opcional, desligado por padrão): convite de uso único com validade de 7 dias, exige consentimento registrado, autenticação própria (sessão separada da equipe, expiração por inatividade, bloqueio após tentativas). O paciente vê **somente planos publicados**, orientações e as próprias consultas (com link da sala online), baixa o PDF e envia água, adesão, medidas em casa, diário e dúvidas — tudo marcado como autorrelato. Notas do prontuário nunca aparecem.
- **Anexos** cifrados (exames, fotos de evolução com consentimento, encaminhamentos), **documentos** com modelos versionados e aceite, **relatório de evolução** factual cujo PDF só sai após revisão do nutricionista, **prontuário em PDF**.
- **Pacotes de acompanhamento**, **financeiro** (recebíveis, pagamentos parciais com idempotência, estornos, despesas, comissões por tipo de consulta), **relatórios** (financeiro, ocupação, faltas, consultas, retornos, pacientes, recebíveis, pacotes) em JSON/CSV/PDF.
- **Assinatura** por token `VN-`, com carência e somente leitura configuráveis no painel central. Sem pagamento, os dados **não são apagados**.

## Arquitetura

Mesmo desenho do Aesthetics e do Physio: login central, sessão com tenant explícito (`nu_tenant`), `nu_memberships` com convite, chaves compostas `(tenant_id,id)` em todas as tabelas `nu_*`, trava por tenant nas escritas e conteúdo clínico cifrado com XChaCha20-Poly1305 por registro e versão (anamneses, consultas, avaliações, metas, exames, registros alimentares, rascunhos e versões publicadas de planos, autorrelatos do portal e respostas, documentos e anexos). Dinheiro em `DECIMAL(12,2)`. Quantidades nutricionais em `DECIMAL`/texto decimal, somadas sem arredondamento; o arredondamento é só de apresentação.

O **gestor não tem acesso clínico automático**: administra equipe, agenda, financeiro e configurações; só lê prontuários se também for nutricionista e estiver na equipe de cuidado do paciente. O administrador da plataforma não entra nos ambientes.

**Dívida técnica registrada:** agenda, financeiro, pacotes e assinatura foram derivados do Physio (mesmo padrão, prefixos diferentes). Isso mantém os produtos independentes, mas a duplicação cresce a cada produto; um núcleo compartilhado por produto é a refatoração recomendada antes do Produto 05.

## Fontes nutricionais

O sistema **não inclui nenhuma tabela de composição** (TACO, TBCA, USDA etc.). A clínica cadastra alimentos ou importa uma base em CSV **para a qual tenha direito de uso**; a importação exige essa confirmação e grava fonte e versão em cada alimento. O demo usa alimentos fictícios. Colunas aceitas: `name`, `base_unit` (g/ml), `base_quantity`, `food_group`, `source_code`, `allergens` e as chaves de nutrientes listadas em `foods/catalog`.

## Instalação local

1. MySQL/MariaDB local e `config/clinic.php` com `environment => development` (o projeto usa `config/clinic.php`, a partir de `config/clinic.example.php`; não há `.env`).
2. `php scripts/migrate.php` (aplica a 010).
3. `php -S 127.0.0.1:4173 -t public_html` e acesse `http://127.0.0.1:4173/nutrition/`.
4. Opcional: `python tests/nutrition/seed_demo.py --admin-email SEU_ADMIN --admin-password ...`

## Publicação na Hostinger

1. **Backup antes de tudo:** `php scripts/backup.php create ARQUIVO CHAVE` e `verify`, com cópia externa.
2. Envie `server/nutrition/`, `public_html/nutrition/` (inclui `portal/`), `public_html/vortexis-nutrition/`, `public_html/api/nutrition.php`, `migrations/010_nutrition.sql` e os arquivos alterados do núcleo (lista em TESTES-E-PENDENCIAS.md). Não envie `config/` nem `.tools/`.
3. Rode `php scripts/migrate.php` **antes** de ativar o novo `Auth.php`/`Core.php`, porque eles consultam `nu_memberships`.
4. Pasta `var/clinic/nu-files` com 0700, fora de `public_html` (criada no primeiro upload).
5. Painel central: **Configurações** (preços, carência e somente leitura do Nutrition) → **Assinaturas e tokens** (produto "Vortexis Nutrition") → **Sistemas** (deixar visível só após homologação).
6. Verifique na hospedagem: PHP 8.1+ com `sodium`, `pdo_mysql`, `mbstring`, `gd` e `fileinfo`; HTTPS ativo (portal e cookies seguros); `upload_max_filesize` e `post_max_size` de pelo menos 16 MB (imagens até 12 MB, PDFs até 15 MB).
7. Homologue com dados fictícios e teste a instalação do PWA em aparelhos reais.

**Cron:** não é obrigatório. Vencimentos, alertas de retorno, carência e assinatura são calculados no acesso. O backup diário passa a incluir `nu-files`.

## LGPD e CFN/CRN

- Dados de saúde são dados sensíveis: conteúdo clínico cifrado, acesso por equipe de cuidado, auditoria de leitura e escrita, consentimentos registrados (WhatsApp, tratamento de dados, fotos, portal, teleatendimento) com revogação.
- O sistema registra e calcula; **não diagnostica, não interpreta exames e não prescreve**. A responsabilidade técnica pelo conteúdo é do nutricionista.
- Prazo de guarda do prontuário, bases legais, política de retenção e atendimento a pedidos do titular precisam ser definidos pela clínica com o responsável técnico e o jurídico, à luz das resoluções do CFN e da LGPD. Não há exclusão automática.
- Teleatendimento: a ferramenta de vídeo, o consentimento e o registro seguem as regras do CFN vigentes; o Vortexis só guarda o link e o consentimento.

## Rollback

- Código: restaure os arquivos de `release/nutrition-*/previous/`. A migration 010 é aditiva: Therapy, Aesthetics e Physio funcionam com ela aplicada.
- Banco: `docs/nutrition/ROLLBACK.sql`, somente com backup verificado e aprovação. Ele apaga os dados do Nutrition.
