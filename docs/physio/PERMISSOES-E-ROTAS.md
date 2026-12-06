# Vortexis Physio: permissões e rotas

## Perfis e permissões padrão

O gestor pode personalizar as permissões de cada pessoa (gestores sempre têm todas). Alterações ficam auditadas. Além da permissão, o acesso clínico exige **vínculo**: o fisioterapeuta só abre o prontuário de pacientes com quem tem agendamento, avaliação ou plano. Avaliações e sessões só são alteradas pelo autor; planos e programas, pelo autor ou pelo gestor.

| Permissão | Gestor | Recepção | Fisioterapeuta | Financeiro |
|---|:-:|:-:|:-:|:-:|
| dashboard | ✓ | ✓ | ✓ | ✓ |
| patients.read / patients.write | ✓ / ✓ | ✓ / ✓ | ✓ / – | ✓ / – |
| clinical.read / clinical.write (avaliações, planos, sessões, medidas, programas) | ✓ | – | ✓ | – |
| attachments, documents | ✓ | – | ✓ | – |
| exercises.manage | ✓ | – | ✓ | – |
| schedule.read / schedule.write | ✓ | ✓ | ✓ | – |
| modalities.manage | ✓ | – | – | – |
| packages.read / packages.write (pacotes e convênios) | ✓ | ✓ / ✓ | ✓ / – | ✓ / ✓ |
| finance.read / finance.write, commissions.manage | ✓ | – | – | ✓ |
| reports / reports.export | ✓ | – | – | ✓ |
| team.manage, settings.manage, subscription.manage | ✓ | – | – | – |

A recepção agenda, cadastra pacientes, vende pacotes e lança autorizações, mas não lê nenhum conteúdo clínico: na ficha do paciente ela vê só título e estado dos planos. Relatórios não trazem conteúdo clínico. O **administrador da plataforma** gerencia contas, tokens e preços, mas não entra nos ambientes nem lê prontuários.

Regras adicionais: reabrir sessão concluída, com falta ou cancelada (devolve pacote/autorização) é só do gestor; remover anexo é só do gestor; exportar o prontuário em PDF é do gestor ou do fisioterapeuta responsável.

## Rotas da API (`api/physio.php?r=`)

GET lê, POST grava (CSRF e Origin obrigatórios). Toda rota, exceto conta, ambientes e assinatura, passa pela checagem de assinatura: `402 subscription_required` sem acesso e `402 subscription_readonly` para gravação depois da carência.

| Área | Rotas |
|---|---|
| Conta e ambientes | `me`, `account/register`, `account/logout`, `account/password`, `account/profile`, `workspaces`, `workspaces/select`, `workspaces/{id}/accept`, `workspaces/{id}/decline` |
| Assinatura | `subscription`, `subscription/redeem` (token `VP-`) |
| Equipe e configurações | `team`, `team/{userId}` (perfil, capacidade, CREFITO), `settings`, `hours` |
| Unidades e recursos | `units`, `units/{id}`, `resources`, `resources/{id}` (sala ou equipamento, capacidade, manutenção) |
| Modalidades | `modalities`, `modalities/{id}` |
| Pacientes | `patients`, `patients/{id}`, `patients/{id}/archive`, `patients/{id}/restore`, `patients/{id}/history`, `patients/{id}/measures`, `consents`, `consents/{id}/revoke` |
| Agenda | `appointments` (filtros: fisioterapeuta, unidade, sala, equipamento; POST aceita `recurrence`), `appointments/{id}`, `/status` (com `apply_to_series`), `/reschedule`, `/reopen`, `/reminder`, `/cancel-block` |
| Avaliações | `assessments/templates`, `assessments/templates/{id}`, `assessments`, `assessments/{id}`, `/finalize`, `/revise`, `assessments/{id}/revisions/{v}` |
| Planos | `plans`, `plans/{id}`, `plans/{id}/status`, `plans/{id}/versions/{v}` |
| Sessões | `sessions`, `sessions/{id}`, `/finalize`, `/revise`, `sessions/{id}/revisions/{v}` |
| Prontuário | `record` (linha do tempo), `record/pdf` |
| Exercícios | `exercises`, `exercises/{id}`, `programs`, `programs/{id}`, `/approve`, `/archive`, `/adherence`, `/pdf` |
| Anexos | `attachments` (upload multipart), `attachments/{id}/file`, `attachments/{id}/delete` |
| Documentos | `documents/templates`, `documents/templates/{id}`, `documents`, `documents/report`, `documents/{id}`, `/pdf`, `/review`, `/accept`, `/void` |
| Pacotes | `packages/plans`, `packages/plans/{id}`, `packages`, `packages/{id}`, `/cancel`, `/extend` |
| Convênios | `insurance/insurers`, `insurance/insurers/{id}`, `insurance/authorizations`, `insurance/authorizations/{id}`, `/billing`, `/cancel` |
| Financeiro | `finance/summary`, `finance/receivables`, `finance/receivables/{id}`, `/cancel`, `finance/payments`, `finance/payments/{id}/reverse`, `/reconcile`, `finance/expenses`, `/pay`, `/cancel`, `finance/suppliers`, `commissions`, `commissions/rules`, `commissions/rules/{id}/deactivate`, `commissions/pay` |
| Painel e relatórios | `dashboard`, `alerts`, `alerts/dismiss`, `reports/{financial,occupancy,no_shows,sessions,patients,discharges,receivables,packages,insurance}` com `format=json|csv|pdf` |

Status HTTP: 401 sem sessão, 403 sem permissão ou vínculo, 404 registro inexistente ou de outra clínica (não revela existência), 409 conflito de agenda, de capacidade ou de versão, 422 validação, 402 assinatura.
