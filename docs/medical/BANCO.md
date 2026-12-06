# Vortexis Medical: banco de dados

Migration `migrations/015_medical.sql`, 53 tabelas com prefixo `md_`, todas com `tenant_id` (isolamento por organização; toda consulta filtra pelo tenant da sessão). Usuários, sessões, assinatura, tokens e auditoria são as tabelas centrais já existentes (`users`, `tenants`, `billing_*`, `audit_logs`).

## Mapa (nome no prompt → tabela)

| Conceito | Tabela(s) |
|---|---|
| Organizações e vínculos | `tenants` (central), `md_memberships` (papel, CRM/UF/RQE declarados, convite com validade), `md_units` |
| Segundo fator | `md_mfa` (chave TOTP cifrada, último passo usado, hashes dos códigos de recuperação) |
| Pacientes | `md_patients` (administrativo; endereço cifrado; `merged_into_id`), `md_patient_merges`, `md_guardians`, `md_patient_guardians`, `md_consents`, `md_care_team` |
| Convênios | `md_insurers`, `md_insurance_guides` |
| Agenda | `md_appointments` (`is_return`, `arrived_at`), `md_appointment_events`, `md_holidays`, `md_waitlist`, `md_work_hours`, `md_services`, `md_service_professionals`, `md_resources`, `md_resource_events`, `md_reservations` |
| Prontuário | `md_encounters` (SOAP cifrado, `content_hash`), `md_records` (histórico e anotações), `md_anamnesis_templates` + `_versions`, `md_revisions`, `md_addenda` |
| Resumo clínico | `md_allergies`, `md_medications`, `md_vitals` (conteúdo cifrado) |
| Códigos | `md_code_catalogs` (nome, versão, licença), `md_codes` |
| Exames | `md_exam_orders`, `md_exam_results` (resultado e `encrypted_interpretation` separados) |
| Documentos | `md_documents` (cifrado, `content_hash`, `professional_json`, anulação), `md_document_templates` + `_versions`, `md_attachments` (PDF/JPEG/PNG cifrados fora da pasta pública), `md_exports` |
| Portal | `md_portal_accounts`, `md_return_requests` |
| Financeiro | `md_receivables`, `md_payments` (idempotência, origem, estorno), `md_expenses`, `md_suppliers`, `md_commission_rules`, `md_commissions`, `md_package_plans`, `md_patient_packages`, `md_package_sessions`, `md_webhook_events` |
| Configuração e alertas | `md_settings`, `md_alert_dismissals` |

## Cifragem

Conteúdo clínico (consultas, histórico, alergias, medicamentos, sinais vitais, pedidos, resultados, interpretação, documentos, anexos, endereço) é cifrado com a chave do servidor e um *purpose* por registro e versão (`{tenant}:md_<entidade>:{id}:{versão}`): um texto cifrado copiado para outra linha não decifra. O segredo do webhook e a chave TOTP também ficam cifrados.

## Integridade

Consulta e documento finalizados guardam `content_hash` (SHA-256 sobre conteúdo, autor, data e versão). Alterações posteriores só entram como adendo (`md_addenda`) e cada versão anterior fica em `md_revisions`.
