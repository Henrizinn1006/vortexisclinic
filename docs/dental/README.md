# Vortexis Dental

Produto 05 do ecossistema Vortexis Clinic: gestão de consultórios e clínicas odontológicas. Roda no mesmo projeto, no mesmo banco e com o mesmo login do **Therapy**, **Aesthetics**, **Physio** e **Nutrition**, em PHP + MySQL na Hostinger. Não exige VPS, Node, Docker nem workers.

| Item | Caminho |
|---|---|
| Aplicativo (PWA próprio) | `public_html/dental/` → `https://vortexisclinic.com.br/dental/` |
| Portal do paciente / responsável | `public_html/dental/portal/` |
| Página comercial | `public_html/vortexis-dental/` |
| API JSON | `public_html/api/dental.php?r=...` |
| Backend | `server/dental/*.php` (fora da pasta pública) |
| Banco | `migrations/011_dental.sql` (41 tabelas `dt_*`) |
| Testes | `tests/dental/api_integration.py`, `tests/dental/pwa.test.mjs` |
| Demonstração local | `tests/dental/seed_demo.py` (recusa servidores fora de `development`) |
| Rollback | `docs/dental/ROLLBACK.sql` |

Veja também [PERMISSOES-E-ROTAS.md](PERMISSOES-E-ROTAS.md), [TESTES-E-PENDENCIAS.md](TESTES-E-PENDENCIAS.md) e o índice geral [../PRODUTOS.md](../PRODUTOS.md).

## O que o sistema faz

- **Pacientes:** cadastro com detecção de duplicidade (CPF, e-mail, telefone, nome + nascimento), responsável legal, convênio e carteirinha, consentimentos (WhatsApp, tratamento de dados, uso de imagem, portal) com revogação.
- **Agenda:** por dentista, cadeira e equipamento; finalidade (consulta, procedimento, retorno, manutenção ortodôntica, urgência), séries recorrentes atômicas, bloqueios, reagendamento com histórico, lembrete por WhatsApp manual, retorno periódico (meses configuráveis).
- **Prontuário:** anamnese configurável e versionada com marcadores de atenção (alergias, anticoagulantes etc.), evolução, exames, anotações, periograma (6 sítios: profundidade, recessão, sangramento, mobilidade, furca, placa), avaliação ortodôntica com medidas, histórico de aparelhos e retornos, radiografias e fotos intraorais (fotos exigem consentimento de imagem). Registros de auxiliares ficam em rascunho até a validação do dentista.
- **Odontograma interativo:** numeração FDI, dentição permanente, decídua ou mista; faces validadas no servidor (incisal só em anteriores, oclusal só em posteriores); estados configurados; existente, planejado e executado diferenciados por cor, símbolo e texto; versão por atendimento; adendos com motivo após finalizar (o original é preservado); comparação entre versões; PDF com legenda. Operável por teclado.
- **Planos de tratamento:** itens por procedimento, dente, faces, região, etapa, prioridade e responsável; situações (rascunho → apresentado → aceito → em execução → concluído, suspenso, cancelado); versões congeladas e cifradas; execução só de itens aceitos, com baixa de materiais e comissão.
- **Orçamentos:** gerados do plano, validade, desconto com limite e autorização registrada, parcelas, aceite total ou parcial com evidência (quem, como, observação), desconto proporcional ao aceito, contas a receber, PDF, vencimento automático. **O aceite comercial não substitui o consentimento clínico** (termo em Documentos).
- **Financeiro:** contas a receber, recebimentos (inclui repasse de convênio), estorno, despesas, fornecedores, comissões por execução ou recebimento.
- **Convênios:** operadoras, autorizações e guias, elegibilidade, faturamento (a faturar, faturada, paga, parcial, glosada).
- **Estoque:** itens, lotes e validade, entradas, consumo por procedimento (idempotente, lote de validade mais próxima, bloqueio de lote vencido), ajustes e descartes com motivo; saldo negativo bloqueado, salvo política explícita do gestor e autorização caso a caso, ambas auditadas.
- **Portal:** paciente ou responsável legal (menores exigem responsável); só horários, orçamentos apresentados e documentos liberados. Prontuário e odontograma nunca aparecem.
- **Relatórios:** financeiro, produção por dentista/procedimento, tratamentos pendentes, orçamentos e taxa de aceite, ocupação de agenda e cadeiras, faltas, retornos, pacientes, recebíveis, consumo e perdas de estoque, convênios. CSV e PDF.

## Arquitetura

Mesmo desenho dos outros produtos: login central, sessão com tenant explícito, `dt_memberships` com convite, chaves compostas `(tenant_id,id)` em todas as tabelas `dt_*`, trava por tenant nas escritas e conteúdo clínico cifrado (XChaCha20-Poly1305) por registro e versão: anamneses, evoluções, periogramas, odontogramas e adendos, planos e versões, eventos ortodônticos, documentos e anexos. Dinheiro em `DECIMAL(12,2)`, quantidades de estoque em `DECIMAL(14,3)`.

**Registro de produtos (novo):** `server/app/Products.php` é o ponto único que descreve Aesthetics, Physio, Nutrition e Dental (prefixo, namespace, token, pasta de arquivos). Assinatura, administração, backup, preços públicos e criação de ambientes leem esse registro. Um produto novo entra ali, e não mais em cópias espalhadas pelo núcleo. Isso atende à dívida técnica registrada no Nutrition.

Testes de API novos herdam de `tests/common/api_base.py` (servidor, banco descartável, clínicas A e B).

## Instalação local

1. MySQL/MariaDB local e `config/clinic.php` com `environment => development`.
2. `php scripts/migrate.php` (aplica a 011).
3. `php -S 127.0.0.1:4173 -t public_html` e acesse `http://127.0.0.1:4173/dental/`.
4. Opcional: `python tests/dental/seed_demo.py --admin-email SEU_ADMIN --admin-password ...`

## Publicação na Hostinger

1. **Backup antes de tudo:** `php scripts/backup.php create ARQUIVO CHAVE` e `verify`, com cópia externa.
2. Envie `server/dental/`, `server/app/` (inclui o novo `Products.php`), `public_html/dental/`, `public_html/vortexis-dental/`, `public_html/api/dental.php`, `public_html/admin/assets/admin.js`, `public_html/sistema/assets/{actions,billing}.js`, `scripts/backup.php` e `migrations/011_dental.sql`. Não envie `config/`, `.tools/`, `qa/` nem `tests/`.
3. Rode `php scripts/migrate.php` **antes** de ativar o novo núcleo, porque `Auth.php`/`Core.php` consultam `dt_memberships`.
4. Pasta `var/clinic/dt-files` com 0700, fora de `public_html` (criada no primeiro upload). O backup já inclui `dt-files`.
5. Painel central: **Configurações** (preço, carência e somente leitura do Dental) → **Assinaturas e tokens** (produto "Vortexis Dental", tokens `VD-`) → **Sistemas** (visível só após homologação).
6. PHP 8.1+ com `sodium`, `pdo_mysql`, `mbstring`, `gd`, `fileinfo`; HTTPS; `upload_max_filesize`/`post_max_size` ≥ 16 MB.

**Cron:** não é obrigatório. Vencimento de orçamentos e autorizações, alertas de estoque, retornos e carência são calculados no acesso.

## Limitações conhecidas

- **TISS/convênios:** não há envio eletrônico de guias nem integração com operadoras. O sistema registra autorizações, guias e faturamento manualmente.
- **Assinatura digital:** documentos, orçamentos e termos não têm assinatura certificada (ICP-Brasil); o aceite é registrado com evidência informada pela clínica.
- **Imagens:** radiografias e fotos são arquivos (JPEG/PNG/WEBP/PDF); não há visualizador DICOM nem integração com sensores.
- Não há cálculo de índices periodontais nem sugestão diagnóstica: o sistema registra o que o profissional informa.

## LGPD e CFO/CRO

- Dados de saúde são sensíveis: conteúdo clínico cifrado, acesso só pela equipe de cuidado, auditoria encadeada, consentimentos com revogação, uso de imagem exigido para fotos intraorais, portal restrito ao que a clínica libera.
- Quem sai da equipe perde o acesso na hora (vínculos de cuidado são removidos ao inativar).
- O sistema **não diagnostica nem prescreve**. Responsabilidade técnica, prazo de guarda do prontuário (Código de Ética Odontológica e resoluções do CFO), bases legais e atendimento a titulares devem ser definidos pela clínica com o responsável técnico e o jurídico. Não há exclusão automática.

## Rollback

- Código: restaure `release/dental-*/previous/`. A 011 é aditiva; os outros produtos funcionam com ela aplicada.
- Banco: `docs/dental/ROLLBACK.sql`, somente com backup verificado e aprovação (apaga os dados do Dental). Testado localmente: remove as 41 tabelas `dt_*` sem tocar nos demais produtos, e a 011 reaplica limpa.
