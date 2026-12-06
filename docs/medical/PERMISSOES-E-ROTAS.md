# Vortexis Medical: permissões e rotas

Todas as rotas passam por `public_html/api/medical.php` (`?r=rota`), exigem sessão, CSRF e `Origin` válidos nas escritas, ambiente selecionado e assinatura ativa (vencida = somente leitura). Gestor, médico e auditor precisam do segundo fator confirmado na sessão (`428 mfa_required`); só `me`, `workspaces`, `account/*` e `subscription` respondem antes disso.

## Papéis padrão

| Permissão | Gestor | Médico | Recepção | Financeiro | Auditor |
|---|---|---|---|---|---|
| Painel | ✓ | ✓ | ✓ | ✓ | ✓ |
| Pacientes (ler / gravar) | ✓ / ✓ | ✓ / ✓ | ✓ / ✓ | ✓ / — | ✓ / — |
| Unificar cadastros | ✓ | — | — | — | — |
| Prontuário (ler / gravar), documentos, anexos | **só se atender** | ✓ (equipe de cuidado) | **nunca** | **nunca** | **nunca** |
| Portal (convidar / revogar) | ✓ | ✓ | ✓ | — | — |
| Agenda (ler / gravar), chegada e fila | ✓ | ✓ | ✓ | — | ler |
| Serviços, convênios, salas | ✓ | — | — | serviços | — |
| Financeiro, guias, repasses | ✓ | — | — | ✓ | ler |
| Relatórios / exportar | ✓ | — | — | ✓ | ler |
| Auditoria | ✓ | — | — | — | ✓ |
| Equipe, configurações, assinatura | ✓ | — | — | — | — |

Regras que o servidor aplica além da tabela:

- Acesso clínico exige **relação assistencial** (médico na equipe de cuidado do paciente) **e** segundo fator. Gestor só tem se for marcado como "também atende" e estiver na equipe. Recepção, financeiro e auditor perdem permissões clínicas mesmo se personalizadas.
- Só o médico do agendamento abre a consulta daquele horário, inicia e conclui o atendimento; só o autor edita o rascunho de consulta, resultado ou documento.
- Concluir atendimento exige consulta finalizada; finalizar documento exige CRM/UF cadastrado e confirmação; prescrição exige declarar ausência de controlados.
- Exportação do prontuário para terceiros exige consentimento de compartilhamento externo.

## Rotas (módulo → arquivo)

| Módulo | Arquivo | Principais rotas |
|---|---|---|
| Conta e equipe | `Account.php`, `Mfa.php` | `me`, `workspaces/*`, `account/mfa`, `account/mfa/setup|confirm|verify`, `team`, `team/{id}`, `team/{id}/mfa-reset`, `settings`, `settings/webhook-secret`, `subscription/*` |
| Pacientes | `Patients.php` | `patients`, `patients/{id}`, `patients/duplicates`, `patients/{id}/merge`, `patients/{id}/care-team`, `consents`, `guardians`, `patients/{id}/guardians` |
| Agenda | `Schedule.php` | `appointments`, `appointments/{id}`, `appointments/{id}/status|reschedule|reminder`, `reception`, `holidays`, `waitlist`, `services`, `hours`, `units` |
| Salas | `Resources.php` | `resources`, `resources/{id}`, `resources/{id}/events`, `reservations` |
| Prontuário | `Clinical.php` | `records`, `records/{id}`, `records/{id}/finalize|addendum`, `anamnesis/templates`, `record/timeline`, `record/pdf`, `record/export` |
| Consultas e resumo | `Encounters.php` | `encounters`, `encounters/{id}`, `encounters/{id}/finalize|addendum|versions/{v}`, `allergies`, `medications`, `vitals`, `codes`, `catalogs` |
| Exames | `Exams.php` | `exams`, `exams/pending`, `exams/orders`, `exams/orders/{id}/collected|cancel`, `exams/results`, `exams/results/{id}[/finalize]`, `exams/results/{id}/interpretation|addendum` |
| Documentos | `Documents.php` | `documents`, `documents/{id}`, `documents/{id}/finalize|pdf|release|void|accept`, `documents/verify`, `documents/templates`, `attachments` |
| Portal | `Portal.php` | equipe: `patients/{id}/portal[/invite]`, `portal-accounts/{id}/revoke`, `portal-returns[/{id}/schedule|decline]`; paciente: `portal/activate|login|logout|me|appointments|documents|returns` |
| Financeiro | `Finance.php`, `Packages.php`, `Insurance.php` | `finance/*`, `commissions/*`, `packages/*`, `insurers`, `guides`, `guides/{id}` |
| Painel e relatórios | `Reports.php` | `dashboard`, `alerts`, `reports/{financial|sessions|occupancy|no_shows|waitlist|returns|patients|receivables|packages|guides|commissions|expenses}` |
| Webhook | `public_html/api/medical-webhook.php` | `POST ?tenant=ID` com `X-Vortexis-Signature: t=…,v1=…` |
