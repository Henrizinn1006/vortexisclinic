# Vortexis Aesthetics: testes executados e pendências

Data: 26/11/2026. Ambiente: PHP 8.3 CLI + MariaDB 10.11 locais, bancos descartáveis e somente dados fictícios. **Nada foi publicado nem executado no banco de produção.**

## Resultados reais

| Suíte | Resultado |
|---|---|
| `tests/aesthetics/api_integration.py` (Aesthetics, API real) | **17/17 aprovados** |
| `tests/aesthetics/pwa.test.mjs` + `tests/sistema/pwa.test.mjs` | **11/11 aprovados** (o teste do Therapy foi atualizado para o novo nome) |
| `tests/sistema/api_integration.py` (regressão do Therapy) | **30/30 aprovados** com as migrations 007/008 e as mudanças de login |
| `tests/sistema/billing_integration.py` | 7/7 aprovados |
| `tests/sistema/delivery_integration.py` | 5/5 aprovados |
| `tests/sistema/backup_integration.py` | 5/5 aprovados. Também testei manualmente backup e restauração com fotos do Aesthetics em banco vazio: 2 fotos e 12 clientes recuperados |
| `tests/sistema/dom.test.mjs`, `billing.dom.test.mjs`, `tests/contact*.mjs`, `scripts/check.mjs` | aprovados |
| Navegador real (Chrome headless + Playwright), 1280 px e 390 px | 14 telas e 9 abas da ficha sem erro de JavaScript e sem rolagem horizontal. Fluxo completo pela interface aprovado: anamnese, ficha de saúde, consentimento, foto, atendimento com produto e lote, finalização, retificação, documento e PDF, venda de pacote, pagamento, perda de estoque, conclusão, exportação de relatório em PDF e criação de pessoa na equipe |

### O que a suíte do Aesthetics cobre

- **Contratação/cortesia:** ambiente novo fica pendente (402). Token do Therapy é recusado. Token Aesthetics libera, e um segundo resgate é idempotente.
- **Sessão e CSRF:** acesso sem login dá 401. CSRF inválido e Origin estranha dão 403.
- **Clientes:** CRUD, busca por nome, telefone e CPF, CPF inválido recusado, conflito de versão (409), arquivar e restaurar.
- **Ataques simulados:** SQL injection no filtro sem efeito. Texto com `<script>` devolvido como dado, sem execução.
- **Agenda:** conflito por sala e por profissional, bloqueio, jornada com intervalo, sala obrigatória.
- **Concorrência:** 4 reservas simultâneas no mesmo horário → exatamente 1 aprovada e 3 recusadas com 409.
- **Fluxo de status:** confirmar, reagendar (com histórico), cancelar com motivo, versão antiga recusada, lembrete do WhatsApp sem dado clínico.
- **Pacote:** 3 parcelas exatas. Reserva de saldo. Consumo único na conclusão, conclusão dupla recusada, estorno restaura a sessão e nova conclusão consome de novo. Pacote de outro cliente recusado.
- **Atendimento:** um registro por agendamento. Finalização baixa o estoque do lote uma vez só (finalizar de novo não baixa outra vez). Registro finalizado não é sobrescrito. Retificação guarda a versão anterior. Saldo insuficiente bloqueia sem perder o rascunho. Estorno de movimento só uma vez. Conteúdo cifrado no banco.
- **Financeiro:** pagamento parcial, chave de idempotência (repetição igual devolve o mesmo pagamento, com dados diferentes dá 409), pagamento acima do saldo e com data futura recusados, cancelamento bloqueado se há pagamento, estorno mantém o histórico, competência separada do caixa.
- **Comissão:** usa a regra vigente na conclusão mesmo depois de trocada. Repasse não é feito duas vezes.
- **Fotos:** exige autorização de uso clínico, arquivo falso recusado, EXIF/GPS removidos, arquivo cifrado no disco, outra clínica recebe 404, remoção auditada.
- **Documentos:** preenchimento sem placeholders sobrando, versão do modelo preservada, PDF válido, outra clínica recebe 404, aceite registrado uma vez só, conteúdo cifrado.
- **Anamnese:** campo obrigatório validado, nova versão não altera respostas antigas, sinalizações viram alerta, ficha de saúde com controle de versão e cifrada.
- **Permissões:** a recepção recebe 403 em anamnese, saúde, atendimentos, fotos, documentos, financeiro e equipe. Profissional sem vínculo recebe 403 e passa a ter acesso depois de ter agendamento atribuído.
- **Multi-tenant:** convite precisa ser aceito, seleção explícita do ambiente, perfil financeiro aplicado.
- **Produtos separados:** conta só do Aesthetics recebe 403 no Therapy. Conta Therapy cria ambiente Aesthetics sem novo cadastro e o Therapy continua funcionando. Token Aesthetics não vale no Therapy.
- **Assinatura:** carência → expirado em somente leitura (GET 200, POST 402). Token revogado retira o acesso. Nenhum dado apagado.
- **Relatórios:** 6 relatórios, CSV e PDF, exportação bloqueada por perfil.
- **Administração:** filtro por produto, administrador não entra no ambiente do cliente, catálogo oculto até ser publicado.

Como rodar: `python tests/aesthetics/api_integration.py --php caminho/do/php` (usa a mesma estrutura de `.tools/mysql-root.json` dos testes do Therapy) e `node --test tests/aesthetics/pwa.test.mjs`.

## Pendências e limitações

1. **Pagamento online do Aesthetics não está implementado.** Hoje o acesso é por token (o mesmo modelo em produção no Therapy). A integração com Mercado Pago existe só para os planos do Therapy. Para o Aesthetics, faltam plano e checkout por produto, webhook e conciliação. Ficam para a etapa "Monte seu plano" do PDF. Os preços do Aesthetics são opcionais no painel e, sem valor, aparecem como "Sob consulta".
2. **Instalação do PWA em aparelhos físicos (Android, iPhone, desktop) não foi testada.** Manifest, escopo e service worker foram validados por teste automatizado.
3. **WhatsApp:** só o link manual (wa.me) com a mensagem pronta, e o envio é marcado à mão. Envio automático exige a API oficial, consentimento e credenciais.
4. **Documentos:** não têm assinatura digital certificada (ICP-Brasil). O aceite é registrado (presencial ou via física). Os modelos de termo precisam ser revisados pela responsável técnica e pelo jurídico.
5. **LGPD e normas profissionais:** bases legais, prazos de retenção e atendimento a direitos do titular precisam ser definidos com a clínica. Não há exclusão automática. A exportação estruturada de todos os dados de um titular ainda não existe (há PDFs, relatórios e consulta na ficha).
6. **MFA para contas privilegiadas:** não implementado (o núcleo atual não tem MFA).
7. **Filtro por unidade nos relatórios:** não há cadastro de unidades (multi-unidade). A clínica usa salas, e uma unidade pode ser modelada como ambiente separado.
8. **Produtos usados em atendimento finalizado:** a correção é feita por estorno ou ajuste no Estoque, com auditoria. A retificação do registro não reprocessa o estoque.
9. **Ponto de atenção do deploy:** a migration 007 precisa rodar antes de ativar o novo `Auth.php`, porque o login consulta `ae_memberships`.
10. **Catálogo:** o Aesthetics entra no catálogo com `visible=0`. Ative em **Sistemas** quando a homologação terminar.

## Arquivos alterados no núcleo existente

- `server/app/Auth.php`: login aceita contas só do Aesthetics. O ambiente de administração do Therapy filtra `product='therapy'`.
- `server/app/Core.php`: mensagem `product_not_enabled` para quem não tem o Therapy.
- `server/app/Billing.php`: tokens com produto (`VA-` para o Aesthetics). O resgate no Therapy recusa token de outro produto.
- `server/app/Admin.php`, `server/app/Settings.php`, `public_html/admin/assets/admin.js`, `public_html/sistema/assets/billing.js`, `public_html/sistema/assets/actions.js`: produto nas contas, tokens e configurações.
- `server/app/PlatformContent.php`, `public_html/assets/js/managed-site.js`, `public_html/index.html`: catálogo de sistemas e preços públicos.
- `scripts/backup.php`: inclui e restaura as fotos do Aesthetics.
- Renomeação para Vortexis Therapy: `public_html/sistema/{index.html,offline.html,manifest.webmanifest,assets/app.js}` e `public_html/sistema-para-terapeutas/index.html`.
