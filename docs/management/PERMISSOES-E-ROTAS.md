# Vortexis Management: permissões e rotas

## Papéis e permissões padrão

Permissões validadas no servidor a cada requisição; a interface só esconde o que o servidor já recusa. Personalização por pessoa substitui o padrão do papel (privilégio mínimo). A titular tem tudo. **Nenhuma permissão dá acesso a prontuário**: o Management não tem dados clínicos.

| Permissão | Proprietário | Gestor | Recepção | Financeiro | Profissional | Auditor |
|---|:-:|:-:|:-:|:-:|:-:|:-:|
| `dashboard` (painel operacional) | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ |
| `dashboard.finance` | ✓ | ✓ | | ✓ | | ✓ |
| `units.manage` (unidades, feriados, especialidades, serviços, convênios) | ✓ | ✓ | | | | |
| `team.manage` | ✓ | ✓¹ | | | | |
| `patients.read` | ✓ | ✓ | ✓ | ✓² | | ✓² |
| `patients.write` | ✓ | ✓ | ✓ | | | |
| `schedule.read` | ✓ | ✓ | ✓ | | ✓³ | ✓ |
| `schedule.write` (agendar, remarcar, cancelar, bloquear) | ✓ | ✓ | ✓ | | | |
| `reception.operate` (chegada, fila, disponibilidade) | ✓ | ✓ | ✓ | | | |
| `referrals` | ✓ | ✓ | ✓ | | ✓ | |
| `resources.manage` | ✓ | ✓ | | | | |
| `finance.read` / `finance.write` | ✓ | ✓ | | ✓ | | leitura |
| `prices.manage` (preços, convênios, pacotes) | ✓ | ✓ | | ✓ | | |
| `payouts.read` / `payouts.manage` | ✓ | ✓ | | ✓ | | leitura |
| `payouts.approve` | ✓ | | | | | |
| `stock.read` / `stock.write` | ✓ | ✓ | | leitura | | leitura |
| `reports` (relatórios e exportações) | ✓ | ✓ | | ✓ | | ✓ |
| `integrations.manage` | ✓ | ✓ | | | | |
| `audit.read` | ✓ | ✓ | | | | ✓ |
| `settings.manage` | ✓ | ✓ | | | | |
| `subscription.manage` | ✓ | | | | | |

¹ Só a titular convida, altera ou suspende gestores. ² CPF mascarado sem `patients.write`. ³ O profissional sem `schedule.write` vê só a própria agenda; pode registrar chegada/início/realização dos próprios atendimentos, mas não cancelar.

Regras adicionais: escopo por unidade em agenda, recepção, financeiro, estoque e repasses (fora do escopo = 404); aprovação de lote por pessoa diferente de quem fechou (exceto titular); política de estoque negativo só por gestão; senha confirmada há menos de 10 min para exportar, estornar, gerar segredo do webhook e vincular produto.

## Rotas da API (`api/management.php?r=`)

Todas exigem sessão, CSRF e `Origin` em POST, organização selecionada e assinatura ativa (escrita bloqueada em somente leitura), salvo indicação.

| Área | Rotas |
|---|---|
| Conta | `me`, `account/register`, `account/register-invite` (público), `account/invite-info` (público), `account/reauth`, `account/password`, `account/profile`, `account/logout`, `workspaces` (GET/POST), `workspaces/select`, `workspaces/accept-invite`, `subscription`, `subscription/redeem` |
| Equipe | `team`, `team/invites`, `team/invites/{id}/revoke`, `team/{userId}` |
| Configurações | `settings` (GET/POST parcial), `settings/webhook-secret` |
| Cadastros | `units`, `units/{id}`, `professionals/{id}/hours`, `holidays`, `holidays/{id}/delete`, `specialties`, `specialties/{id}`, `services`, `services/{id}`, `insurers`, `insurers/{id}`, `prices`, `prices/{id}/end`, `prices/quote`, `resources`, `resources/{id}`, `resources/{id}/events` |
| Pacientes | `patients`, `patients/{id}` (GET/POST com `version`), `patients/{id}/archive`, `patients/{id}/restore` |
| Agenda | `appointments` (GET com `external`, POST com `recurrence`), `appointments/{id}`, `appointments/{id}/{confirm,check_in,start,complete,cancel,no_show,reopen}` (com `version`), `appointments/{id}/reschedule`, `appointments/{id}/reminder`, `availability`, `reception`, `waitlist`, `waitlist/{id}/{schedule,cancel}`, `referrals`, `referrals/{id}/{schedule,decline,cancel}` |
| Integrações | `integrations` (GET candidatos/vínculos, POST vincular), `integrations/{id}/revoke` |
| Financeiro | `finance/entries`, `finance/entries/{id}`, `finance/entries/{id}/adjust`, `finance/entries/{id}/cancel`, `finance/payments`, `finance/payments/{id}/refund`, `finance/{payments,expenses}/{id}/reconcile`, `finance/expenses`, `finance/expenses/{id}/{pay,cancel}`, `finance/recurring`, `finance/recurring/{id}/stop`, `finance/recurring/generate`, `finance/cash`, `finance/{categories,cost-centers,suppliers}`, `finance/package-plans`, `finance/packages`, `finance/packages/{id}/cancel` |
| Repasses | `payouts/mine`, `payouts/rules`, `payouts/rules/{id}/end`, `payouts/items`, `payouts/batches`, `payouts/batches/{id}`, `payouts/batches/{id}/{refresh,close,approve,pay,cancel}` |
| Estoque | `stock`, `stock/items`, `stock/{in,out,adjust}`, `stock/transfer`, `stock/movements` |
| Painel e relatórios | `dashboard`, `alerts`, `alerts/dismiss`, `reports`, `reports/{appointments,no_shows,occupancy,receivables,payments,expenses,cash,payout_batch,stock}`, `reports/exports` (POST), `reports/exports/download?token=` |
| Notificações | `notifications/reminders`, `notifications`, `notifications/{id}/retry`, `notifications/run` |

### Contrato do adaptador (`mg-adapter/1`)

Evento externo: `{uid: "produto:tenant:id", origin, link_id, read_only: true, kind, unit_id, specialty_id, professional_id, professional_name, patient_name, service_name, room_name, start_at, end_at, status, source_status}`. Estados mapeados para o vocabulário do Management (Therapy `missed` → `no_show`; `rescheduled` → `canceled`). Receita: soma de pagamentos não estornados do produto no período, apenas com "incluir financeiro". Medical e Vet: previstos, não implementados.

### Webhook (`api/management-webhook.php?tenant=ID`)

```
POST  Content-Type: application/json
X-Vortexis-Signature: t=<unix>,v1=<hex HMAC-SHA256(segredo, "<t>.<corpo bruto>")>
{"id":"evt_123","provider":"meugateway","type":"payment.confirmed","occurred_at":"2026-12-01T12:00:00Z",
 "data":{"entry_id":42,"amount":"150.00","fee":"3.50","method":"pix","reference":"..."}}
{"id":"evt_124","provider":"meugateway","type":"payment.refunded","occurred_at":"...","data":{"payment_event_id":"evt_123"}}
```

Respostas: 200 `processed` / `rejected` (registrado, não reenviar) / `duplicate`; 401 assinatura inválida ou fora da janela de 5 min; 409 `out_of_order` (estorno antes da confirmação, nada gravado: reenviar) ou `event_conflict` (mesmo id, conteúdo diferente).
