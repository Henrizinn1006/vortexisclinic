# Vortexis Occupational: banco de dados

Migration `migrations/013_occupational.sql` (MySQL/MariaDB, InnoDB). Todas as tabelas têm `tenant_id` e chave composta `(tenant_id,id)`; chaves estrangeiras compostas impedem ligar registros de clínicas diferentes. Dinheiro em `DECIMAL(12,2)`, datas e horas em UTC. Conteúdo clínico fica em colunas `encrypted_payload` (XChaCha20-Poly1305, com finalidade por registro e versão).

Mapeamento para as entidades do prompt: `occupational_patients` → `oc_patients`, `occupational_anamneses` → `oc_records` (kind anamnesis), `occupational_measures` → itens em `oc_assessments`, `occupational_session_measures` → registros em `oc_sessions`, `occupational_package_usage` → `oc_package_sessions`, `occupational_invoices` → `oc_receivables`; `tenants`, `users`, `managed_systems`, `billing_*` e `audit_logs` são do núcleo compartilhado.

| Tabela | Finalidade |
|---|---|
| `oc_memberships` | Vínculo da pessoa com o ambiente: perfil, registro profissional, permissões, capacidade |
| `oc_settings` | Configurações do ambiente (JSON): lembrete, alertas, níveis de apoio, categorias de atividade, regras |
| `oc_units` | Unidades |
| `oc_resources` | Salas, equipamentos, materiais e tecnologias assistivas: localização, quantidade, disponibilidade, higienização, manutenção, emprestável |
| `oc_work_hours` | Jornada dos profissionais |
| `oc_suppliers` | Fornecedores |
| `oc_services` | Serviços (valor, duração) |
| `oc_service_professionals` | Profissionais habilitados por serviço |
| `oc_patients` | Pacientes: contato, contexto, acessibilidade, encaminhamento; endereço cifrado |
| `oc_guardians` | Responsáveis (cadastro único, reutilizável entre irmãos) |
| `oc_patient_guardians` | Vínculo responsável-paciente: papéis (legal, financeiro, cuidador), escopo, vigência, revogação |
| `oc_consents` | Consentimentos e autorizações (gravação, imagem, ambientes, visita domiciliar/escolar, compartilhamento externo, portal) |
| `oc_package_plans` | Modelos de pacote |
| `oc_patient_packages` | Pacotes vendidos (saldo, validade, política de falta) |
| `oc_appointments` | Agenda: modalidade (consultório, remoto, domiciliar, escola, comunitário), sala, equipamento, episódio, pacote, status |
| `oc_appointment_events` | Histórico de cada horário |
| `oc_package_sessions` | Consumo e estorno de sessões de pacote (idempotente) |
| `oc_document_templates` | Modelos de documento |
| `oc_document_template_versions` | Versões dos modelos |
| `oc_documents` | Documentos e relatórios emitidos (corpo cifrado, revisão, liberação no portal) |
| `oc_receivables` | Contas a receber |
| `oc_payments` | Recebimentos (idempotência, estorno, conciliação) |
| `oc_expenses` | Despesas |
| `oc_commission_rules` | Regras de repasse |
| `oc_commissions` | Repasses |
| `oc_alert_dismissals` | Alertas dispensados |
| `oc_care_team` | Equipe de cuidado (quem acessa o prontuário) |
| `oc_anamnesis_templates` | Modelos de perfil ocupacional por contexto e faixa etária |
| `oc_anamnesis_template_versions` | Versões dos modelos de perfil |
| `oc_records` | Perfil ocupacional e anotações (cifrado, rascunho/finalizado) |
| `oc_revisions` | Versões cifradas (registros, planos, episódios, adaptações) |
| `oc_portal_accounts` | Acessos ao portal (paciente ou responsável) |
| `oc_holidays` | Feriados |
| `oc_waitlist` | Lista de espera |
| `oc_episodes` | Episódios de cuidado (alta, pausa, abandono, encaminhamento, reabertura) |
| `oc_instruments` | Instrumentos cadastrados pela clínica (versão, referência, licença) |
| `oc_assessments` | Avaliações por domínio e contexto (itens, nível de apoio, fonte; cifrado) |
| `oc_care_plans` | Planos terapêuticos (cifrado, versionado) |
| `oc_goals` | Metas: área, contexto, prioridade, prazo, revisão; conteúdo e escala de apoio cifrados |
| `oc_sessions` | Sessões (uma por horário; cifrado; rascunho/finalizada) |
| `oc_addenda` | Adendos após finalização (autor, data, justificativa; cifrado) |
| `oc_activities` | Biblioteca de atividades (categoria, contexto, adaptações, supervisão, segurança) |
| `oc_attachments` | Anexos (imagem, vídeo, PDF) cifrados fora da pasta pública, com finalidade e autor |
| `oc_assignments` | Atividades domiciliares (frequência, duração, prazo, segurança; cifrado) |
| `oc_assignment_adherence` | Adesão relatada (portal ou equipe; uma por dia e origem) |
| `oc_exports` | Compartilhamentos autorizados (destinatário, tipo, finalidade, seções) |
| `oc_resource_events` | Histórico do recurso: manutenção, higienização, incidente, empréstimo, devolução |
| `oc_reservations` | Reservas de recursos por atendimento (acompanham remarcação) |
| `oc_loans` | Empréstimos ao paciente (prazo, condição, devolução, extravio) |
| `oc_adaptations` | Plano de adaptação ambiental e de rotina (cifrado, versionado) |

## Controles

- Concorrência: escritas passam por trava do tenant (`write()`), versões (`version`) em pacientes, planos, sessões, recursos e adaptações; conflitos de agenda, sala, equipamento, reservas e empréstimos verificados dentro da trava.
- Unicidade: uma sessão por agendamento, um registro de adesão por dia e origem, nomes de recurso únicos por tipo, acessos ao portal únicos por paciente e e-mail.
- Nada é apagado por inadimplência; anexos removidos ficam marcados (`deleted_at`) e o original cifrado é preservado.
- Rollback: [ROLLBACK.sql](ROLLBACK.sql).
