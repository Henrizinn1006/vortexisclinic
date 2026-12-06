# Vortexis Vet: banco de dados

Migration `migrations/016_vet.sql` (aditiva; não altera tabelas de outros produtos). 64 tabelas com prefixo `vt_`, todas com `tenant_id` e chaves estrangeiras compostas `(tenant_id, id)`, que impedem referência cruzada entre clínicas. Valores em `DECIMAL`, quantidades de estoque e peso com 3 casas, datas em UTC.

| Grupo | Tabelas |
|---|---|
| Ambiente e equipe | `vt_memberships` (papel, CRMV/UF declarados), `vt_settings`, `vt_mfa`, `vt_units`, `vt_work_hours` |
| Tutores e animais | `vt_tutors` (endereço cifrado), `vt_species` (sinais vitais por espécie), `vt_animals` (microchip único por ambiente, `merged_into_id`), `vt_animal_tutors` (papéis, escopo, vigência, revogação), `vt_weights`, `vt_consents` (inclui `reminders` e `portal`), `vt_animal_merges` |
| Agenda e recursos | `vt_appointments`, `vt_appointment_events`, `vt_holidays`, `vt_waitlist`, `vt_return_requests`, `vt_resources` (sala, equipamento, leito), `vt_resource_events`, `vt_reservations`, `vt_services`, `vt_service_professionals` |
| Prontuário | `vt_encounters`, `vt_records`, `vt_revisions`, `vt_addenda`, `vt_allergies`, `vt_medications`, `vt_vitals`, `vt_anamnesis_templates`, `vt_anamnesis_template_versions`, `vt_code_catalogs`, `vt_codes`, `vt_care_team`, `vt_exports` — conteúdo clínico cifrado (`encrypted_payload`, AES-256-GCM com finalidade por registro) |
| Exames e documentos | `vt_exam_orders`, `vt_exam_results`, `vt_documents`, `vt_document_templates`, `vt_document_template_versions`, `vt_attachments` (arquivo cifrado fora da pasta pública; categoria `photo` para identificação) |
| Vacinas e lembretes | `vt_preventive_events` (planned / applied / canceled, lote, validade, próxima dose, `previous_id`), `vt_reminders` (`dedupe_key` único; pending / sent_manual / dismissed / blocked) |
| Estoque | `vt_products` (categoria, `controlled`, preço de venda), `vt_lots` (validade obrigatória, `qty >= 0` por CHECK), `vt_stock_movements` (in / out / consume / loss / adjust, vínculo com animal, atendimento, internação ou preventivo, `idempotency_key`), `vt_suppliers` |
| Orçamentos | `vt_unit_prices`, `vt_quotes` (revisão, validade, desconto e quem autorizou, aceite), `vt_quote_items`, `vt_quote_revisions` (instantâneo congelado no envio) |
| Internação | `vt_admissions` (leito, desfecho, dados cifrados), `vt_admission_entries` (evolution / order / administration / feeding, cifradas, `order_id`, status da ordem) |
| Financeiro | `vt_receivables` (`tutor_id`, `quote_id`), `vt_payments`, `vt_expenses`, `vt_commission_rules`, `vt_commissions`, `vt_package_plans`, `vt_animal_packages`, `vt_package_sessions`, `vt_webhook_events` |
| Portal | `vt_portal_accounts` (um acesso por tutor; convite com hash e validade) |
| Outros | `vt_alert_dismissals` |

Auditoria: todas as ações relevantes (inclusive leituras de prontuário, internação e endereço) entram em `audit_logs` com prefixo `vt.` e cadeia de hash por ambiente.

Backup e restauração: `scripts/backup.php` cobre as tabelas `vt_*` e os anexos (`var/vt-files`). Rollback: [ROLLBACK.sql](ROLLBACK.sql).
