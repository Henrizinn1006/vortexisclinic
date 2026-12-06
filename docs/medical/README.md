# Vortexis Medical

Produto 09 do ecossistema Vortexis Clinic: **consultórios e clínicas médicas**. Agenda e recepção, prontuário com consultas em SOAP, alergias, medicamentos em uso e sinais vitais, exames (laudo separado da interpretação), documentos com código de verificação, portal do paciente, financeiro com convênios e guias, relatórios administrativos. Mesmo projeto, banco e login, em PHP + MySQL na Hostinger.

**O sistema não diagnostica, não prescreve e não decide.** Registra e organiza o que o médico escreve. Não sugere códigos, condutas nem interpretações; não tem receita eletrônica, assinatura digital certificada (ICP-Brasil) nem prescrição de medicamentos controlados.

| Item | Caminho |
|---|---|
| Aplicativo (PWA próprio) | `public_html/medical/` → `https://vortexisclinic.com.br/medical/` (manifest, escopo e service worker próprios; nada privado offline) |
| Portal do paciente | `public_html/medical/portal/` |
| Página comercial | `public_html/vortexis-medical/` |
| API JSON | `public_html/api/medical.php?r=...` |
| Webhook de pagamentos | `public_html/api/medical-webhook.php?tenant=ID` |
| Backend | `server/medical/*.php` (fora da pasta pública) |
| Banco | `migrations/015_medical.sql` (tabelas `md_*`) · [BANCO.md](BANCO.md) |
| Testes | `tests/medical/api_integration.py`, `tests/medical/pwa.test.mjs` |
| Demonstração local | `tests/medical/seed_demo.py` (recusa servidores fora de `development`) |
| Configuração sem segredos | `config/clinic.example.php` (o Medical não acrescenta variáveis: o segredo do webhook e as chaves do segundo fator ficam cifrados no banco) |
| Rollback | `docs/medical/ROLLBACK.sql` |

Veja também [PERMISSOES-E-ROTAS.md](PERMISSOES-E-ROTAS.md), [TESTES-E-PENDENCIAS.md](TESTES-E-PENDENCIAS.md) e o índice [../PRODUTOS.md](../PRODUTOS.md).

## Menu

Painel · Pacientes · Agenda · Consultas · Prontuários · Exames · Documentos · Financeiro · Relatórios · Configurações (Equipe, Serviços e pacotes, Salas e equipamentos e Assinatura ficam dentro de Configurações). Cada item só aparece para quem tem a permissão; o servidor valida tudo de novo.

## O que o sistema faz

- **Assinatura e catálogo:** produto `medical` no catálogo central, token `VMD-` (token de outro produto é recusado), assinatura vencida = somente leitura, token revogado não ativa. `managed_systems` entra invisível: a administração decide quando publicar.
- **Segundo fator (TOTP, RFC 6238):** obrigatório para gestor, médico e auditor antes de qualquer dado do ambiente (`428 mfa_required`). Chave cifrada, 8 códigos de recuperação de uso único (só o hash fica guardado), proteção contra reuso do mesmo código, redefinição pelo gestor com senha recente (nunca de si mesmo).
- **Equipe e papéis:** médico, recepção, financeiro, gestor e auditor. CRM/UF e RQE são **declarados e marcados como não verificados**. Convites temporários (1 a 336 h), revogação, a mesma pessoa em várias organizações. A dona do ambiente entra como gestora **sem** acesso clínico; só ganha se também atender e estiver na equipe de cuidado. Recepção, financeiro e auditor **nunca** recebem permissão clínica, nem personalizada.
- **Pacientes:** dados administrativos (nome civil e social, contato, CPF, convênio e carteirinha) separados do prontuário. Detecção de duplicidade (CPF, e-mail, telefone, nome + nascimento) e **unificação autorizada** (gestor, senha recente, motivo): move agenda, financeiro, prontuário, documentos e responsáveis, copia a equipe de cuidado, revoga o portal da origem e registra em `md_patient_merges` + auditoria.
- **Agenda:** dia, semana e mês; recorrência tudo-ou-nada; bloqueios; feriados; retornos; encaixes; lista de espera; intervalo configurável entre consultas; estados agendado, confirmado, aguardando, em atendimento, realizado, faltou e cancelado (o "solicitado" é o pedido de retorno feito pelo portal, que a recepção agenda ou recusa) com transições autorizadas e histórico. Conflitos verificados no servidor com trava do tenant (4 requisições simultâneas: 1 vence). Nenhum motivo clínico aparece na agenda nem na fila.
- **Recepção e fluxo:** a recepção registra a chegada (só no dia, até 12 h antes), a fila segue a ordem de chegada; só o médico do horário abre a consulta (passa a "em atendimento") e só conclui depois de **finalizar** a consulta (`422 encounter_required`).
- **Prontuário:** consulta em SOAP (queixa, anamnese, exame físico, avaliação, hipóteses, conduta, orientações), modelos por especialidade e faixa etária com versão, histórico clínico e anotações. Hipóteses com código só de **catálogo licenciado importado** (CSV `CÓDIGO;descrição`, confirmação de licença, versões imutáveis); o sistema só confere se o código existe. Rascunho → finalizado (hash de integridade) → adendos identificados; versões e auditoria de cada leitura.
- **Alergias, medicamentos e sinais vitais:** cifrados; alergias ativas aparecem em destaque na consulta; dose exige unidade; sinais vitais com unidade e faixa física (pressão exige sistólica e diastólica); nada é classificado como normal ou alterado; medida errada é marcada, não apagada.
- **Exames:** pedidos (solicitado → coletado → com resultado / cancelado), resultados transcritos do laudo com unidade e referência do laboratório, **interpretação do médico separada** e versionada, adendo ao resultado.
- **Documentos:** declaração de comparecimento, atestado, encaminhamento, relatório, prescrição impressa, termo de consentimento e orientações. **Sempre nascem rascunho**; só o autor edita; finalizar exige confirmação de revisão e CRM/UF cadastrado; prescrição exige declarar que não há medicamento controlado. PDF com linha para assinatura manuscrita, aviso de que não há assinatura digital certificada e **código de verificação** (hash), conferível em Documentos › Verificar sem expor o conteúdo. Anulação com motivo.
- **Portal do paciente:** por convite (paciente ou responsável legal vinculado), escopos consultas, documentos e retornos. Mostra só consultas, documentos **finalizados e liberados explicitamente** e pedidos de retorno (um aberto por vez). Prontuário e exames nunca aparecem.
- **Financeiro:** serviços e pacotes, cobranças, pagamentos parciais, idempotência, estornos, despesas, repasses e caixa. Convênios e **guias como registro administrativo** (sem TISS eletrônico e sem envio simulado): aberta, enviada (fora do sistema), paga, paga parcialmente, glosada com motivo, cancelada; pagamento da guia gera recebimento. Webhook de gateway com HMAC, janela de 5 min, deduplicação e estorno fora de ordem recusado.
- **Painel e relatórios:** consultas do dia, retornos pendentes, faltas, recebido, a receber; filtros por médico e unidade com atalhos para os relatórios. Relatórios administrativos (previsto × faturado × recebido, consultas por médico e serviço, ocupação, faltas, retornos, pacientes, recebíveis, pacotes, guias, repasses, despesas) em tela, CSV e PDF, sem conteúdo clínico.
- **Integração com o Management:** adaptador somente leitura (`server/management/Integrations.php`): o Management vê horário, médico, sala, serviço, nome do paciente e estado (inclusive "aguardando"); motivo, notas e prontuário nunca.

## Instalação na Hostinger

1. Backup cifrado verificado (`php scripts/backup.php create ...` e `verify`).
2. Envie os arquivos do pacote `medical-update.tgz` mantendo os caminhos.
3. `php scripts/migrate.php` (aplica `015_medical.sql`).
4. Na administração central, cadastre os preços `medical` e gere tokens `VMD-`. Torne o sistema visível em Sistemas quando quiser publicar.
5. No ambiente da clínica: Configurações › Catálogos (importar o catálogo licenciado), Convênios e, se usar gateway, gerar o segredo do webhook.

## Rollback

1. Restaure os arquivos de `release/medical-<data>/previous/arquivos-antes-medical.tgz` (núcleo alterado) e remova as pastas novas (`server/medical`, `public_html/medical`, `public_html/vortexis-medical`, `public_html/api/medical*.php`).
2. Só se for apagar os dados: backup verificado e `docs/medical/ROLLBACK.sql`. Prontuário tem prazo legal de guarda.
