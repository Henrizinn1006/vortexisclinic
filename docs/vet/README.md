# Vortexis Vet

Produto 10 do ecossistema Vortexis Clinic: **clínicas e consultórios veterinários**. Tutores e animais com vínculos e autorizações, agenda e recepção, prontuário veterinário, peso e sinais vitais por espécie, carteira de vacinação e preventivos, exames, documentos verificáveis, estoque por lote e validade, orçamentos versionados, internação opcional, portal do tutor, financeiro e relatórios. Mesmo projeto, banco e login, em PHP + MySQL na Hostinger.

**O sistema não diagnostica, não calcula doses e não prescreve de forma autônoma.** Registra e organiza o que o veterinário escreve. Não sugere condutas, calendários vacinais, faixas de referência nem interpretações; não tem receita eletrônica, assinatura digital certificada nem movimentação de medicamentos de controle especial.

| Item | Caminho |
|---|---|
| Aplicativo (PWA próprio) | `public_html/vet/` → `https://vortexisclinic.com.br/vet/` (manifest, escopo e service worker próprios; nada privado offline) |
| Portal do tutor | `public_html/vet/portal/` |
| Página comercial | `public_html/vortexis-vet/` |
| API JSON | `public_html/api/vet.php?r=...` |
| Webhook de pagamentos | `public_html/api/vet-webhook.php?tenant=ID` |
| Backend | `server/vet/*.php` (fora da pasta pública) |
| Banco | `migrations/016_vet.sql` (64 tabelas `vt_*`) · [BANCO.md](BANCO.md) |
| Cron (opcional, recomendado) | `scripts/vet-cron.php` — de hora em hora |
| Testes | `tests/vet/api_integration.py`, `tests/vet/pwa.test.mjs` |
| Demonstração local | `tests/vet/seed_demo.py` (recusa servidores fora de `development`) |
| Configuração sem segredos | `config/clinic.example.php` (o Vet não acrescenta variáveis: o segredo do webhook e as chaves do segundo fator ficam cifrados no banco) |
| Rollback | `docs/vet/ROLLBACK.sql` |

Veja também [PERMISSOES-E-ROTAS.md](PERMISSOES-E-ROTAS.md), [TESTES-E-PENDENCIAS.md](TESTES-E-PENDENCIAS.md) e o índice [../PRODUTOS.md](../PRODUTOS.md).

## Menu

Painel · Tutores · Animais · Agenda · Atendimentos (fila do dia, internação e busca de prontuário) · Vacinas · Exames · Documentos · Estoque · Financeiro (com Orçamentos) · Relatórios · Configurações (Equipe, Serviços e pacotes, Salas/equipamentos/leitos e Assinatura). Cada item só aparece para quem tem a permissão; o servidor valida tudo de novo.

## O que o sistema faz

- **Assinatura e catálogo:** produto `vet`, token `VVT-` (token de outro produto é recusado), assinatura vencida = somente leitura com dados preservados, token revogado não ativa.
- **Segundo fator (TOTP):** opcional no Vet. Quem ativar passa a ter o código exigido antes de qualquer dado do ambiente (`428 mfa_required`).
- **Equipe e papéis:** veterinário, auxiliar, recepção, financeiro e gestor. **CRMV/UF declarados e marcados como não verificados.** A dona do ambiente entra como gestora **sem** acesso clínico; só ganha se também atender. Recepção e financeiro **nunca** recebem permissão clínica, nem personalizada. O auxiliar registra peso, sinais vitais, estoque e administração/alimentação da internação, **sem** abrir prontuário, atendimentos, exames ou documentos.
- **Tutores:** cadastro com contato, CPF opcional e endereço cifrado (lido sob demanda, com auditoria). Um tutor pode ter vários animais.
- **Animais:** espécie configurável (lista inicial editável, com os sinais vitais exibidos por espécie), raça, sexo, nascimento conhecido ou estimado, histórico de peso, pelagem, microchip (único no ambiente), situação reprodutiva, foto opcional (anexo cifrado), situação ativo / arquivado / óbito / transferido. Todo animal nasce com um tutor (existente ou novo).
- **Vínculos tutor-animal:** vários tutores por animal com papéis distintos — principal, responsável financeiro, autorizado a receber informações —, escopo (agenda, vacinas, documentos, retornos, financeiro) e vigência. Agenda/vacinas/documentos exigem "autorizado a receber informações". Revogar preserva o histórico; o último vínculo não pode ser revogado.
- **Duplicidade:** microchip repetido é recusado; mesmo tutor + nome + espécie pede confirmação. **Unificação** só pelo gestor, com motivo e mesma espécie; move agenda, financeiro, prontuário, vacinas, pesagens, documentos e vínculos.
- **Agenda:** dia, semana e mês, bloqueios, feriados, retornos, encaixes, lista de espera, salas e equipamentos. Estados agendado, confirmado, em atendimento, concluído, faltou e cancelado. Conflitos verificados no servidor dentro de transação (4 requisições simultâneas: 1 vence).
- **Atendimento (prontuário):** queixa, anamnese, alimentação e ambiente, histórico, exame físico, sinais vitais com unidade, avaliação, hipóteses, procedimentos, conduta, orientações e plano de retorno, todos escritos pelo veterinário. Modelos por espécie e contexto. Rascunho → finalizado (hash de integridade) → adendos. Alergias e medicamentos em uso; anexos cifrados; linha do tempo. Nenhuma recomendação automática.
- **Internação (opcional, ativada em Configurações):** leitos com capacidade, entrada com motivo e autorização do tutor, evolução e **ordens escritas pelo veterinário**, administração e alimentação **registradas por quem executou, sempre contra uma ordem ativa** (não feito/parcial exige justificativa), suspensão e conclusão de ordens, troca de leito, alta / transferência / óbito. Sem monitoramento em tempo real nem alarmes simulados.
- **Vacinas e preventivos:** carteira com **previsto separado de aplicado**, lote, fabricante, validade e próxima dose — todas as datas definidas pelo veterinário (sem calendário automático). Lote vencido é recusado; aplicação com lote do estoque dá baixa automática.
- **Lembretes:** fila de vacinas/preventivos previstos e horários. Sem autorização ("lembretes") ou com tutor "não contatar" o lembrete fica bloqueado. Envio **manual** (WhatsApp abre com texto sem detalhes clínicos) e marcado como enviado por quem enviou. Nada é dado como entregue automaticamente.
- **Exames:** pedidos e resultados transcritos, interpretação do veterinário separada.
- **Documentos:** declaração de atendimento, encaminhamento, relatório, receita impressa, termo de consentimento e orientações ao tutor, com animal, tutor, veterinário (CRMV), clínica, data e versão. Sempre nascem rascunho; finalizar exige CRMV cadastrado e confirmação; receita exige declarar ausência de controlados. PDF com código de verificação e aviso de que não há validade jurídica de assinatura digital.
- **Portal do tutor:** convite temporário (1 a 336 h) por tutor; mostra só animais com vínculo vigente, autorização para receber informações e consentimento de portal, e só as áreas do escopo: agenda, carteira de vacinação, documentos liberados e pedidos de retorno. Revogar o vínculo ou o acesso tem efeito na requisição seguinte.
- **Estoque:** produtos (medicamento, vacina, insumo, item de venda), lotes com validade obrigatória, entradas, saídas, consumo vinculado ao animal/atendimento/internação, perdas (com motivo) e ajustes (±, com motivo). **Sem saldo negativo** (concorrência testada), **lote vencido bloqueado** (exceto descarte), **controle especial bloqueado**, chave de idempotência e alertas de mínimo e validade.
- **Orçamentos:** preço por unidade (ou preço base), itens recalculados no servidor, desconto e alteração de preço só com "autorizar descontos", validade, revisões congeladas no envio, aceite registrado (forma e observação) e vencimento automático. **Aceite não é pagamento:** a cobrança (à vista ou parcelada) é gerada à parte, uma única vez.
- **Financeiro:** cobranças ligadas ao tutor financeiro, pagamentos parciais com idempotência, estornos, despesas, repasses, caixa e webhook de gateway com HMAC e deduplicação. Relatórios de inadimplência, comissões, estoque e preventivos.
- **Integração com o Management:** somente dados administrativos da agenda (horário e situação), somente leitura, sem nome do animal nem motivo.

## Instalação na Hostinger

1. Backup cifrado e verificado (`php scripts/backup.php create ...` e `verify ...`).
2. Envie os arquivos do pacote mantendo a estrutura (`server/`, `public_html/`, `migrations/`, `scripts/`, `docs/`).
3. `php scripts/migrate.php` (aplica a 016).
4. Cron de hora em hora (opcional, recomendado): `php /home/USUARIO/domains/SEU_DOMINIO/vortexisclinic2.0/scripts/vet-cron.php`.
5. Gere um token Vet no painel administrativo e resgate no ambiente da clínica.
6. Publique o Vet no site (sistemas gerenciados) quando decidir.

Rollback: [ROLLBACK.sql](ROLLBACK.sql) depois de backup verificado e aprovação; restaure os arquivos de `release/vet-*/previous`.
