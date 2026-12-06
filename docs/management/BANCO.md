# Vortexis Management: banco de dados

Migration `migrations/014_management.sql`: 42 tabelas `mg_*`, aditivas. Todas têm `tenant_id` e chave composta `(tenant_id, id)`; as chaves estrangeiras usam o par, então nenhum registro aponta para outra clínica. Moeda em `DECIMAL(12,2)` BRL (centavos inteiros no código), quantidades de estoque em `DECIMAL(12,3)`, datas e horas em UTC.

| Grupo | Tabelas |
|---|---|
| Organização e equipe | `mg_settings`, `mg_units`, `mg_memberships`, `mg_membership_units`, `mg_invites` |
| Catálogo | `mg_specialties`, `mg_professional_specialties`, `mg_holidays`, `mg_work_hours`, `mg_services`, `mg_insurers`, `mg_prices` |
| Recursos | `mg_resources`, `mg_resource_hours`, `mg_resource_events` |
| Pacientes e agenda | `mg_patients`, `mg_appointments`, `mg_appointment_status_history`, `mg_waitlist`, `mg_referrals`, `mg_product_links` |
| Financeiro | `mg_cost_centers`, `mg_categories`, `mg_suppliers`, `mg_package_plans`, `mg_packages`, `mg_package_usage`, `mg_billing_entries`, `mg_payments`, `mg_payment_allocations`, `mg_webhook_events`, `mg_recurring_expenses`, `mg_expenses` |
| Repasses | `mg_payout_rules`, `mg_payout_batches`, `mg_payout_items` |
| Estoque | `mg_inventory_items`, `mg_inventory_balances`, `mg_stock_movements` |
| Operação | `mg_notification_jobs`, `mg_exports`, `mg_alert_dismissals` |

Reaproveita do núcleo: `users`, `tenants` (`product='management'`), `user_sessions`, `audit_logs`, `billing_*` e `managed_systems` (linha `management`, `visible=0`).

## Controles no banco

- **Convites:** só `token_hash` (SHA-256); `expires_at`, `used_at`, `revoked_at`.
- **Agenda:** `uid` CHAR(26) único (identificador estável), `CHECK(end_at>start_at)`, estados e tipos por `CHECK`, `version` para concorrência otimista, histórico em tabela própria.
- **Cobrança:** `CHECK(amount = gross - discount + surcharge)`, `CHECK(amount>=0)`, `UNIQUE(tenant_id, appointment_id, installment_no)` (uma cobrança por atendimento).
- **Pagamentos:** `UNIQUE(tenant_id, idempotency_key)`, `request_hash`, `CHECK(amount<>0)`, estorno por `reversal_of_id` **único** (um estorno por pagamento), `source` manual/webhook.
- **Webhooks:** `UNIQUE(tenant_id, provider, event_id)`, `payload_hash`, `occurred_at`.
- **Despesas recorrentes:** `UNIQUE(tenant_id, recurring_id, competence_date)` (gerar de novo não duplica).
- **Repasses:** regras com `CHECK` de tipo, base, percentual ≤ 100 e vigência; itens com `UNIQUE(tenant_id, source_key)` e `rule_snapshot` JSON.
- **Estoque:** saldo com PK `(tenant_id, item_id, unit_id, lot)`; movimentos com `CHECK(qty<>0)`, `transfer_key` e `UNIQUE(tenant_id, idempotency_key)`.
- **Fila:** `UNIQUE(tenant_id, dedupe_key)`, `attempts`, `next_attempt_at`.
- **Exportações:** `token_hash` único, `expires_at`, `downloads`.

## Integridade fora do banco (transação com trava do tenant)

Conflitos de agenda, saldo de pagamentos, saldo de estoque, consumo de pacote, fechamento de lote e geração de itens são validados dentro de `write()` (transação com `SELECT ... FOR UPDATE` no tenant e nas linhas envolvidas). A fila usa `FOR UPDATE SKIP LOCKED` para crons simultâneos.

## Retenção

Nada é apagado por inadimplência (modo somente leitura). Cancelamentos, estornos e ajustes são registros novos; o histórico permanece.
