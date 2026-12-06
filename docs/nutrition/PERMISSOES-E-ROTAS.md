# Vortexis Nutrition: permissões e rotas

## Perfis e permissões padrão

O gestor pode personalizar as permissões de cada pessoa; alterações ficam auditadas. Além da permissão, o acesso clínico exige **três condições**: permissão clínica, ser nutricionista que atende (`is_professional`) e estar na **equipe de cuidado** do paciente. Não há atalho para o gestor: ele só lê prontuário se também for nutricionista da equipe de cuidado.

| Permissão | Gestor | Nutricionista | Recepção | Financeiro |
|---|:-:|:-:|:-:|:-:|
| dashboard | ✓ | ✓ | ✓ | ✓ |
| patients.read / patients.write | ✓ / ✓ | ✓ / – | ✓ / ✓ | ✓ / – |
| clinical.read / clinical.write (anamnese, consultas, avaliações, metas, exames, registros alimentares, planos) | só se for nutricionista da equipe de cuidado | ✓ (equipe de cuidado) | – | – |
| attachments, documents, portal.manage | idem | ✓ (equipe de cuidado) | – | – |
| foods.manage (alimentos e receitas) | ✓ | ✓ | – | – |
| schedule.read / schedule.write | ✓ | ✓ | ✓ | – |
| services.manage (tipos de consulta) | ✓ | – | – | – |
| packages.read / packages.write | ✓ | ✓ / – | ✓ / ✓ | ✓ / ✓ |
| finance.read / finance.write, commissions.manage | ✓ | – | – | ✓ |
| reports / reports.export | ✓ | – | – | ✓ |
| team.manage (equipe e equipes de cuidado), settings.manage, subscription.manage | ✓ | – | – | – |

- **Recepção:** agenda (presencial e online), cadastra pacientes, vende pacotes; não lê nenhum conteúdo clínico.
- **Financeiro:** cobranças, pagamentos, despesas, comissões e relatórios; não lê prontuário.
- **Administrador da plataforma:** gerencia contas, tokens e preços; não entra nos ambientes nem lê prontuários.
- Registros (anamnese, consulta, avaliação) só são alterados pelo **autor**; metas, exames e planos por qualquer nutricionista da equipe de cuidado, com motivo e histórico quando já finalizados/publicados.
- Remover anexo: somente quem enviou, com acesso clínico. Reabrir consulta concluída/falta/cancelada: somente gestor.
- **Paciente (portal):** sessão própria; vê só os próprios planos publicados, consultas e autorrelatos; não acessa nenhuma rota da equipe.

## Rotas da API (`api/nutrition.php?r=`)

GET lê, POST grava (CSRF e Origin obrigatórios). Toda rota da equipe, exceto conta, ambientes e assinatura, passa pela checagem de assinatura: `402 subscription_required` sem acesso e `402 subscription_readonly` para gravação depois da carência.

| Área | Rotas |
|---|---|
| Conta e ambientes | `me`, `account/register`, `account/logout`, `account/password`, `account/profile`, `workspaces`, `workspaces/select`, `workspaces/{id}/accept`, `workspaces/{id}/decline` |
| Assinatura | `subscription`, `subscription/redeem` (token `VN-`) |
| Equipe e configurações | `team`, `team/{userId}` (perfil, CRN, nutricionista que atende), `settings` (retorno padrão, teleatendimento, portal), `hours` |
| Unidades e recursos | `units`, `units/{id}`, `resources`, `resources/{id}` |
| Tipos de consulta | `services`, `services/{id}` |
| Pacientes | `patients`, `patients/{id}`, `patients/duplicates`, `patients/{id}/archive`, `/restore`, `/history`, `patients/{id}/care-team`, `consents`, `consents/{id}/revoke` |
| Agenda | `appointments` (filtros; POST aceita `mode`, `meeting_url`, `recurrence`), `appointments/{id}`, `/status`, `/reschedule`, `/reopen`, `/reminder`, `/cancel-block` |
| Anamnese e registros | `anamnesis/templates`, `anamnesis/templates/{id}`, `records`, `records/{id}`, `/finalize`, `/revise`, `records/{id}/revisions/{v}`, `patients/{id}/alerts` |
| Avaliações e metas | `assessments/catalog`, `assessments`, `assessments/{id}`, `/finalize`, `/revise`, `assessments/{id}/revisions/{v}`, `patients/{id}/evolution`, `goals`, `goals/{id}` |
| Exames e registros alimentares | `labs`, `labs/{id}`, `labs/{id}/void`, `food-records` |
| Prontuário | `record/timeline`, `record/pdf` |
| Alimentos | `foods/catalog`, `foods`, `foods/{id}`, `foods/import` (multipart CSV), `recipes`, `recipes/{id}` |
| Planos alimentares | `meal-plans` (`templates=1` para modelos), `meal-plans/{id}`, `/preview`, `/publish`, `/archive`, `/duplicate`, `meal-plans/{id}/versions/{v}`, `/pdf`, `/shopping?days=` |
| Portal (equipe) | `patients/{id}/portal`, `patients/{id}/portal/invite`, `patients/{id}/portal/revoke`, `portal-entries/{id}/answer` |
| Portal (paciente) | `portal/activate`, `portal/login`, `portal/logout`, `portal/me`, `portal/plans/{id}`, `portal/plans/{id}/pdf`, `portal/appointments`, `portal/entries` |
| Anexos e documentos | `attachments` (multipart), `attachments/{id}/file`, `attachments/{id}/delete`, `documents/templates`, `documents/templates/{id}`, `documents`, `documents/report` (período e seções), `documents/{id}`, `/pdf`, `/review`, `/accept`, `/void` |
| Pacotes | `packages/plans`, `packages/plans/{id}`, `packages`, `packages/{id}`, `/cancel`, `/extend` |
| Financeiro | `finance/summary`, `finance/receivables`, `finance/receivables/{id}`, `/cancel`, `finance/payments`, `finance/payments/{id}/reverse`, `/reconcile`, `finance/expenses`, `/pay`, `/cancel`, `finance/suppliers`, `commissions`, `commissions/rules`, `commissions/rules/{id}/deactivate`, `commissions/pay` |
| Painel e relatórios | `dashboard`, `alerts`, `alerts/dismiss`, `reports/{financial,occupancy,no_shows,consultations,returns,patients,receivables,packages}` com `format=json|csv|pdf` |

Status HTTP: 401 sem sessão, 403 sem permissão ou fora da equipe de cuidado, 404 registro inexistente ou de outra clínica (não revela existência), 409 conflito de agenda ou de versão, 422 validação (inclui equação fora da população, unidade incompatível, alertas não confirmados na publicação), 402 assinatura.
