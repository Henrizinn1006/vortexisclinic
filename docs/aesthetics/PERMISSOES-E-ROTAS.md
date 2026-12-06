# Vortexis Aesthetics: permissões e rotas

## Perfis e permissões padrão

O gestor pode personalizar as permissões de cada pessoa (exceto de gestores, que sempre têm todas). Toda alteração fica auditada (`ae.team.updated`). Além da permissão, o acesso clínico exige vínculo: o **profissional** só vê saúde, anamnese, fotos e documentos de clientes com quem tem agendamento ou atendimento, e só abre os registros de atendimento que ele mesmo fez. Gestores veem o ambiente inteiro.

| Permissão | Gestor | Recepção | Profissional | Financeiro | Estoque |
|---|:-:|:-:|:-:|:-:|:-:|
| dashboard | ✓ | ✓ | ✓ | ✓ | ✓ |
| clients.read / clients.write | ✓ / ✓ | ✓ / ✓ | ✓ / – | ✓ / – | – |
| health.read / health.write (ficha de saúde, anamnese) | ✓ | – | ✓ | – | – |
| clinical.read / clinical.write (atendimentos) | ✓ | – | ✓ | – | – |
| photos, documents | ✓ | – | ✓ | – | – |
| schedule.read / schedule.write | ✓ | ✓ | ✓ | – | – |
| procedures.manage | ✓ | – | – | – | – |
| packages.read / packages.write | ✓ | ✓ / ✓ | ✓ / – | ✓ / ✓ | – |
| finance.read / finance.write, commissions.manage | ✓ | – | – | ✓ | – |
| stock.read / stock.write | ✓ | – | ✓ / – | – | ✓ |
| reports / reports.export | ✓ | – | – | ✓ | – |
| team.manage, settings.manage, subscription.manage | ✓ | – | – | – | – |

**Administrador da plataforma:** gerencia contas, tokens, preços e catálogo pelo painel central. Ele não é membro dos ambientes, não seleciona tenants de clientes e não lê registros clínicos (há teste para isso).

Regras adicionais:
- Estorno de pagamento: só gestor ou financeiro.
- Reabrir atendimento concluído (devolve a sessão do pacote): só gestor.
- Remover foto e alterar validade de pacote: só gestor.
- Saldo negativo de estoque: só gestor autoriza.

## Rotas da API (`api/aesthetics.php?r=`)

GET lê e POST grava (com CSRF e Origin obrigatórios). Toda rota, exceto `me`, `workspaces*`, `account*` e `subscription*`, passa pela checagem de assinatura: `402 subscription_required` quando não há acesso, `402 subscription_readonly` para gravação depois da carência.

| Área | Rotas |
|---|---|
| Conta | `me`, `account/register`, `account/logout`, `account/reauth`, `account/password`, `account/profile` |
| Ambientes | `workspaces` (GET/POST), `workspaces/select`, `workspaces/{id}/accept`, `workspaces/{id}/decline` |
| Assinatura | `subscription`, `subscription/redeem` |
| Equipe | `team` (GET/POST), `team/{userId}` |
| Configurações | `settings` (GET/POST), `rooms`, `rooms/{id}`, `hours` (GET/POST) |
| Clientes | `clients` (GET/POST), `clients/{id}` (GET/POST), `clients/{id}/archive`, `.../restore`, `.../history`, `.../health` (GET/POST) |
| Anamnese | `anamnesis/templates` (GET/POST), `anamnesis/templates/{id}`, `anamnesis/responses` (GET/POST), `anamnesis/responses/{id}` |
| Procedimentos | `procedures` (GET/POST), `procedures/{id}` |
| Agenda | `appointments` (GET/POST), `appointments/{id}` (GET/POST), `.../status`, `.../reschedule`, `.../reopen`, `.../cancel-block`, `.../reminder` (GET/POST) |
| Atendimentos | `encounters` (GET/POST), `encounters/{id}` (GET/POST), `.../finalize`, `.../revise`, `.../revisions/{v}` |
| Fotos | `photos` (GET/POST multipart), `photos/{id}/file`, `photos/{id}/delete` |
| Consentimentos | `consents` (GET/POST), `consents/{id}/revoke` |
| Documentos | `documents/templates` (GET/POST), `documents/templates/{id}`, `documents` (GET/POST), `documents/{id}`, `.../pdf`, `.../accept`, `.../void` |
| Pacotes | `packages/plans` (GET/POST), `packages/plans/{id}`, `packages` (GET/POST), `packages/{id}`, `.../cancel`, `.../extend` |
| Financeiro | `finance/summary`, `finance/receivables` (GET/POST), `finance/receivables/{id}`, `.../cancel`, `finance/payments` (GET/POST), `finance/payments/{id}/reverse`, `.../reconcile`, `finance/expenses` (GET/POST), `.../pay`, `.../cancel`, `finance/suppliers` |
| Comissões | `commissions`, `commissions/rules` (GET/POST), `commissions/rules/{id}/deactivate`, `commissions/pay` |
| Estoque | `stock/items` (GET/POST), `stock/items/{id}`, `stock/movements` (GET/POST), `stock/movements/{id}/reverse` |
| Painel e relatórios | `dashboard`, `alerts`, `alerts/dismiss`, `reports/{financial,procedures,occupancy,receivables,packages,stock}?format=json\|csv\|pdf` |

Mudanças no núcleo compartilhado:
- `auth/login` aceita contas só do Aesthetics.
- `billing/admin/tokens` recebe `product`.
- `admin/accounts` filtra e mostra `product`.
- `admin/settings` traz preços, carência e somente leitura do Aesthetics.
- `platform/tenants` cria conta Therapy ou Aesthetics.
- `site.php` publica os preços do Aesthetics.

## Regras de negócio principais

- **Agenda:** conflitos por profissional e por sala, incluindo bloqueios, validados no servidor sob trava. A jornada de trabalho (com intervalos) é aplicada quando está cadastrada. Estados: agendado, confirmado, em atendimento, concluído, cancelado, falta e reagendado (com histórico).
- **Pacote:** a sessão só é consumida na conclusão, uma única vez por atendimento (saldo líquido). Reabrir o atendimento devolve a sessão. O agendamento reserva saldo e respeita a validade.
- **Atendimento:** o rascunho é editável. Ao finalizar, os produtos usados são baixados do estoque (uma vez só, por lote). Depois de finalizado, só aceita **retificação** com motivo, mantendo todas as versões.
- **Financeiro:** valor vendido (competência) é separado do recebido (caixa). Aceita pagamentos parciais com chave de idempotência. Estorno marca o pagamento, sem apagar. Cobrança com pagamento não pode ser cancelada. Desconto exige motivo.
- **Comissão:** regras imutáveis (uma nova substitui a anterior). Cada comissão guarda uma cópia da regra vigente. O reconhecimento é na conclusão ou no recebimento.
- **Alertas** são calculados, nunca duplicados, e podem ser dispensados: estoque mínimo, lotes vencendo, contas vencidas, pacotes perto da validade e retornos sem agendamento.
