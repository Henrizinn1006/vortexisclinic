# Vortexis Management

Produto 08 do ecossistema Vortexis Clinic: **gestão administrativa** para clínicas de uma ou várias especialidades e unidades. Unidades, equipe, agenda integrada, recepção, salas e equipamentos, financeiro, repasses, estoque e indicadores. **Não tem prontuário**: a parte clínica continua no sistema de cada especialidade (Therapy, Aesthetics, Physio, Nutrition, Dental, Speech, Occupational). Mesmo projeto, banco e login, em PHP + MySQL na Hostinger.

| Item | Caminho |
|---|---|
| Aplicativo (PWA próprio) | `public_html/management/` → `https://vortexisclinic.com.br/management/` |
| Página comercial | `public_html/vortexis-management/` |
| API JSON | `public_html/api/management.php?r=...` |
| Webhook de pagamentos | `public_html/api/management-webhook.php?tenant=ID` |
| Cron | `scripts/management-cron.php` (CLI) |
| Backend | `server/management/*.php` (fora da pasta pública) |
| Banco | `migrations/014_management.sql` (42 tabelas `mg_*`) · [BANCO.md](BANCO.md) |
| Testes | `tests/management/api_integration.py`, `tests/management/pwa.test.mjs` |
| Demonstração local | `tests/management/seed_demo.py` (recusa servidores fora de `development`) |
| Configuração sem segredos | `config/clinic.example.php` (o projeto usa este arquivo no lugar de `.env`; o Management não acrescenta variáveis: o segredo do webhook é gerado na tela e guardado cifrado no banco) |
| Rollback | `docs/management/ROLLBACK.sql` |

Veja também [PERMISSOES-E-ROTAS.md](PERMISSOES-E-ROTAS.md), [TESTES-E-PENDENCIAS.md](TESTES-E-PENDENCIAS.md) e o índice [../PRODUTOS.md](../PRODUTOS.md).

## O que o sistema faz

- **Organização e contexto:** a mesma pessoa pode estar em várias clínicas; o seletor de organização é explícito e validado no servidor a cada requisição (sessão), nunca vindo do cliente.
- **Unidades:** endereço, telefone, horário de funcionamento por dia, feriados gerais ou por unidade, salas e equipamentos com capacidade, horários, manutenção e indisponibilidade (nada é cancelado automaticamente: a tela informa quantos agendamentos são afetados).
- **Especialidades e serviços:** especialidade ligada ao produto onde fica o prontuário (inclui Medical e Vet como "futuro"); serviço com duração, intervalo, preço base e exigência de sala.
- **Equipe:** convites por **link temporário de uso único** (só o hash é guardado; validade 1–168 h; revogável); papéis proprietário, gestor, recepção, financeiro, profissional e auditor; permissões granulares por módulo e operação (privilégio mínimo, padrão do papel); escopo por unidade; conselho e registro profissional (**exibido como não verificado**); vínculo; especialidades; jornada por unidade (sem sobreposição entre unidades); suspensão e desligamento sem perder histórico. Só a titular convida e altera gestores.
- **Pacientes:** cadastro administrativo (nome, nascimento, contato, CPF, convênio, carteirinha). CPF mascarado para quem não cadastra. Duplicidade por CPF bloqueia; por nome + nascimento pede confirmação. Sem campos clínicos.
- **Agenda:** visão diária, semanal e mensal por unidade, profissional, sala, especialidade e estado. Estados solicitado → confirmado → aguardando → em atendimento → realizado, mais faltou e cancelado, com **transições autorizadas** e **histórico** (quem, quando, motivo). Recorrência semanal **tudo-ou-nada**, cancelamento da série a partir de uma ocorrência, bloqueios, **encaixe** com motivo obrigatório (nunca sobre bloqueio), remarcação (o antigo fica cancelado com vínculo), lista de espera e encaminhamentos internos. Conflitos de profissional, sala (capacidade), equipamento, jornada, horário da unidade, horário do recurso, manutenção, feriado e escopo de unidade do profissional verificados **no servidor, dentro de transação com trava do tenant** (teste com 4 requisições simultâneas: 1 vence). Cada atendimento tem identificador estável (`uid`). Fuso horário da organização.
- **Agenda integrada com os produtos:** vínculo com o ambiente de um produto especializado só quando a mesma pessoa é titular ou gestora ativa nos dois (verificado no servidor, revalidado a cada leitura). Os eventos do produto entram como **somente leitura**, com origem e identificador `produto:tenant:id`, e **bloqueiam conflito** do mesmo profissional. Lê apenas horário, profissional, sala, serviço, nome do paciente e estado; notas e prontuário nunca. Revogável.
- **Recepção:** esperados, fila por ordem de chegada, em atendimento e encerrados; chegada, chamada e finalização; busca de horário livre; lembretes prontos para WhatsApp (só nome, data, hora e unidade).
- **Financeiro:** contas a receber com **competência, vencimento e baixa separados**; bruto, desconto e acréscimo; parcelamento sem perder centavos; pagamento com alocação em um ou mais lançamentos da mesma unidade, **parcial**, várias formas, taxa, **idempotência** (mesma chave + mesmo conteúdo repete o original; conteúdo diferente é recusado) e saldo nunca ultrapassado (testado com concorrência). **Estorno é lançamento compensatório** negativo (uma vez por pagamento; o original não é apagado). Ajuste de desconto/vencimento só antes de qualquer recebimento, com motivo. Despesas com categoria, centro de custo e fornecedor; recorrências geradas sem duplicar; conciliação de recebimentos e despesas; **caixa por unidade** com definição explícita. Tabela de preços por unidade, profissional e convênio, com vigência (sem edição: encerra-se e cria-se outra). Pacotes com sessões, validade e parcelas; o consumo acontece na conclusão (idempotente). Atendimento realizado gera a cobrança automaticamente. **Não emite nota fiscal** e não simula emissão.
- **Webhook de gateway:** HMAC-SHA256 com timestamp (janela de 5 min), idempotente por provedor + id do evento, conteúdo diferente com o mesmo id é recusado, valor conferido no servidor contra o saldo, estorno que chega antes da confirmação recebe 409 sem gravar nada (o gateway reenvia).
- **Repasses:** regra fixa ou percentual, base bruta, líquida ou recebida, opção de descontar taxas, por profissional, unidade e serviço, com vigência (nova vigência encerra a anterior). A regra é **congelada no item** no momento do cálculo (conclusão do atendimento ou quitação, configurável; base recebida sempre no pagamento). Estornos e cancelamentos geram **itens compensatórios** que entram no próximo lote. Lote aberto → fechado → aprovado → pago (gera despesa paga), cada passo idempotente; a aprovação exige permissão própria e outra pessoa (segregação), exceto a titular. Profissional vê o próprio extrato.
- **Estoque:** itens com código, unidade de medida, mínimo e controle de lote/validade; entradas, saídas, **transferências** entre unidades na mesma transação, **ajustes com justificativa**; saldo por unidade e lote com trava de linha (testado com concorrência); política de saldo negativo configurável (padrão bloqueado); alertas de mínimo, validade e saldo negativo; movimentos nunca apagados.
- **Painel e relatórios:** cartões com **definição, numerador e denominador** e link de detalhe (drill-down) para a agenda ou o financeiro; filtros por unidade, período, especialidade e profissional; quebras por profissional, unidade e especialidade; eventos e receita dos produtos vinculados mostrados à parte (não somados). Relatórios: agendamentos, faltas, ocupação, contas a receber, recebimentos, despesas, caixa, lote de repasse e estoque — a mesma função alimenta tela, CSV e PDF.
- **Exportações protegidas:** exigem senha confirmada há menos de 10 min, geram token de 10 min e até 3 downloads, só para quem pediu, auditadas no pedido e no download; CSV neutraliza fórmulas.
- **Alertas e cron:** atrasos, vencimentos, lotes a aprovar, estoque, manutenção, atendimentos de amanhã não confirmados e notificações com falha. O cron cria lembretes (deduplicados), gera recorrências e processa a fila com **retentativa exponencial** (até 5 tentativas; depois vira alerta).

## Arquitetura

Mesmo desenho dos outros produtos: login central, tenant explícito, `mg_memberships`, chaves compostas `(tenant_id, id)`, trava por tenant em toda escrita, auditoria encadeada com prefixo `mg.`. Registrado em `server/app/Products.php` (prefixo `mg`, namespace `MG`, token `VM-`, sem pasta de arquivos). Módulos: `Core`, `Account`, `Catalog`, `Patients`, `Schedule`, `Integrations` (adaptadores somente leitura, contrato `mg-adapter/1`), `Finance`, `Payouts`, `Stock`, `Reports`, `Notifications`.

## Instalação local

1. MySQL/MariaDB local e `config/clinic.php` com `environment => development`.
2. `php scripts/migrate.php` (aplica a 014).
3. `php -S 127.0.0.1:4173 -t public_html` e acesse `http://127.0.0.1:4173/management/`.
4. Opcional: `python tests/management/seed_demo.py --admin-email SEU_ADMIN --admin-password ...`

## Publicação na Hostinger

1. **Backup antes de tudo:** `php scripts/backup.php create ARQUIVO CHAVE` e `verify`, com cópia externa.
2. Envie `server/management/`, `server/app/Products.php`, `public_html/management/`, `public_html/vortexis-management/`, `public_html/api/management.php`, `public_html/api/management-webhook.php`, `scripts/management-cron.php`, `migrations/014_management.sql`, `public_html/admin/assets/admin.js`, `public_html/sistema/assets/{actions,billing}.js` e a correção de PDF em `server/{dental,speech,occupational}/Domain.php`. Não envie `config/`, `.tools/`, `qa/` nem `tests/`.
3. Rode `php scripts/migrate.php` **antes** de ativar o novo `Products.php`.
4. **Cron** (hPanel › Avançado › Cron Jobs), a cada 15 minutos: `php /home/USUARIO/domains/SEU_DOMINIO/vortexisclinic2.0/scripts/management-cron.php`. Sem cron o sistema funciona; só lembretes automáticos, recorrências e retentativas ficam parados (o botão "Processar agora" em Configurações › Notificações faz o mesmo manualmente).
5. Painel central: **Configurações** (preço e carência do Management) → **Assinaturas e tokens** (tokens `VM-`) → **Sistemas** (visível só após homologação). Nenhum preço foi fixado no código.
6. Webhook: em Configurações › Geral, gere o segredo (mostrado uma vez) e cadastre `https://SEU_DOMINIO/api/management-webhook.php?tenant=ID` no gateway que assinar no formato documentado em [PERMISSOES-E-ROTAS.md](PERMISSOES-E-ROTAS.md).
7. PHP 8.1+ com `sodium`, `pdo_mysql`, `mbstring`; MariaDB 10.6+ ou MySQL 8 (usa `SKIP LOCKED` e `JSON_VALUE`); HTTPS.

## Assinatura e licenças

A assinatura do Management é da organização (token `VM-` ou plano). Ela **não libera** acesso a nenhum produto clínico: cada especialidade tem licença e equipe próprias. Comprar o Management não dá acesso a prontuário.

## Limitações conhecidas

- **Gateway:** contrato genérico de webhook; não há integração pronta com um gateway específico nem cobrança online a pacientes (só a recepção do evento).
- **Nota fiscal:** não emite e não simula.
- **Lembretes:** sem provedor de e-mail/SMS/WhatsApp; a mensagem fica pronta e a recepção envia pelo link do WhatsApp.
- **Estorno parcial:** o estorno é sempre do pagamento inteiro; para devolver parte, estorne e registre novo pagamento.
- **Medical e Vet:** ainda não existem; o contrato de adaptador está pronto, mas os adaptadores não (Vet exigirá tutor/animal).
- **Registro profissional:** informativo, sem verificação junto ao conselho.
- **MFA:** o login central atual não oferece segundo fator.
- **Agenda dos produtos:** o Management lê, mas não cria nem altera agendamentos nos produtos especializados.

## LGPD

Dados administrativos de pacientes são pessoais: acesso por papel e unidade, CPF mascarado, auditoria, exportação controlada e nada no cache do navegador. Nenhum dado clínico é coletado ou lido. Finalidades, bases legais, retenção e atendimento a titulares devem ser validados pela clínica com o jurídico antes de usar dados reais.

## Rollback

- Código: restaure `release/management-*/previous/`. A 014 é aditiva; os outros produtos funcionam com ela aplicada.
- Banco: `ROLLBACK.sql` (apaga somente `mg_*`, com backup verificado antes).
