# Vortexis Speech: permissões e rotas

## Perfis e permissões padrão

O gestor pode personalizar as permissões de cada pessoa. Acesso clínico exige, além da permissão, estar na **equipe de cuidado** do paciente (entra ao ser agendado como profissional do horário ou por inclusão do gestor). O gestor não tem acesso clínico automático; se também atende, recebe as permissões clínicas e segue a regra da equipe de cuidado.

| Permissão | Proprietário / gestor | Fonoaudiólogo | Recepção | Financeiro |
|---|---|---|---|---|
| Painel (`dashboard`) | ✓ | ✓ | ✓ | ✓ |
| Consultar pacientes (`patients.read`) | ✓ | ✓ | ✓ | ✓ |
| Cadastrar e editar pacientes e responsáveis (`patients.write`) | ✓ |  | ✓ |  |
| Ler prontuário, avaliações, planos e sessões (`clinical.read`) |  | ✓ |  |  |
| Registrar prontuário, avaliações, planos e sessões (`clinical.write`) |  | ✓ |  |  |
| Áudios, vídeos, imagens e exames (`attachments`) |  | ✓ |  |  |
| Documentos, relatórios e exportação clínica (`documents`) |  | ✓ |  |  |
| Portal do paciente e responsáveis (`portal.manage`) |  | ✓ |  |  |
| Biblioteca de atividades e instrumentos (`activities.manage`) | ✓ | ✓ |  |  |
| Consultar agenda (`schedule.read`) | ✓ | ✓ | ✓ |  |
| Agendar e alterar horários (`schedule.write`) | ✓ | ✓ | ✓ |  |
| Gerenciar serviços (`services.manage`) | ✓ |  |  |  |
| Consultar pacotes de sessões (`packages.read`) | ✓ | ✓ | ✓ | ✓ |
| Vender pacotes (`packages.write`) | ✓ |  | ✓ | ✓ |
| Consultar financeiro (`finance.read`) | ✓ |  |  | ✓ |
| Lançar cobranças, pagamentos e despesas (`finance.write`) | ✓ |  |  | ✓ |
| Gerenciar repasses (`commissions.manage`) | ✓ |  |  | ✓ |
| Relatórios (`reports`) | ✓ |  |  | ✓ |
| Exportar relatórios (`reports.export`) | ✓ |  |  | ✓ |
| Gerenciar equipe e equipes de cuidado (`team.manage`) | ✓ |  |  |  |
| Configurações, salas e feriados (`settings.manage`) | ✓ |  |  |  |
| Assinatura (`subscription.manage`) | ✓ |  |  |  |

Regras que o servidor aplica independentemente da interface:

- Registros, avaliações e sessões finalizados não são reescritos; correção só por adendo.
- Instrumento já utilizado não tem campos alterados (409 `instrument_in_use`); cadastro exige confirmação de direitos (`rights_required`).
- Sessão: uma por agendamento (409 `session_exists`); medida com unidade diferente da do objetivo é recusada (422 `incompatible_unit`).
- Mídias: consentimento de gravação/imagem; menores também exigem responsável legal ativo (`guardian_required`).
- Falta cobrada só com `charge_no_show` ligado (somente o gestor altera) e pedido explícito no ato.
- Agendamento em feriado cadastrado é recusado (409 `holiday`).
- Inativar um membro remove seus vínculos de equipe de cuidado na mesma transação.
- Portal: sessão própria, nunca acessa rotas da equipe; responsável é revalidado (vínculo, vigência e escopo) a cada requisição.

## Rotas da API (`api/speech.php?r=`)

Todas as escritas exigem POST com CSRF e Origin válidos. Respostas `{ok,data}` ou `{ok:false,error:{code,message,fields}}`.

- **Account.php:** `account/logout`, `account/password`, `account/profile`, `account/reauth`, `account/register`, `me`, `settings`, `subscription`, `subscription/redeem`, `team`, `team/{id}`, `workspaces`, `workspaces/{id}/(accept|decline)`, `workspaces/select`
- **Patients.php:** `consents`, `consents/{id}/revoke`, `guardians`, `guardian-links/{id}/revoke`, `patients`, `patients/{id}`, `patients/{id}/(archive|restore)`, `patients/{id}/care-team`, `patients/{id}/guardians`, `patients/{id}/history`, `patients/duplicates`
- **Schedule.php:** `appointments`, `appointments/{id}`, `appointments/{id}/cancel-block`, `appointments/{id}/reminder`, `appointments/{id}/reopen`, `appointments/{id}/reschedule`, `appointments/{id}/status`, `holidays`, `holidays/{id}/delete`, `hours`, `resources`, `resources/{id}`, `services`, `services/{id}`, `units`, `units/{id}`, `waitlist`, `waitlist/{id}/(schedule|cancel)`
- **Packages.php:** `packages`, `packages/{id}`, `packages/{id}/(cancel|extend)`, `packages/plans`, `packages/plans/{id}`
- **Finance.php:** `commissions`, `commissions/pay`, `commissions/rules`, `commissions/rules/{id}/deactivate`, `finance/expenses`, `finance/expenses/{id}/(pay|cancel)`, `finance/payments`, `finance/payments/{id}/(reverse|reconcile)`, `finance/receivables`, `finance/receivables/{id}`, `finance/receivables/{id}/cancel`, `finance/summary`, `finance/suppliers`
- **Clinical.php:** `anamnesis/templates`, `anamnesis/templates/{id}`, `patients/{id}/alerts`, `record/export`, `record/exports`, `record/pdf`, `record/timeline`, `records`, `records/{id}`, `records/{id}(/finalize)?`, `records/{id}/addendum`
- **Assessments.php:** `assessments`, `assessments/{id}(/finalize)?`, `assessments/{id}/addendum`, `instruments`, `instruments/{id}`
- **Therapy.php:** `care-plans`, `care-plans/{id}`, `care-plans/{id}/revisions/{id}`, `care-plans/{id}/status`, `episodes`, `episodes/{id}/(close|reopen)`, `evolution`, `goals/{id}/status`, `sessions`, `sessions/{id}(/finalize)?`, `sessions/{id}/addendum`
- **Activities.php:** `activities`, `activities/{id}`, `assignments`, `assignments/{id}`, `assignments/{id}/adherence`
- **Documents.php:** `attachments`, `attachments/{id}/delete`, `attachments/{id}/file`, `documents`, `documents/{id}(/pdf)?`, `documents/{id}(/review|/accept|/void|/release)?`, `documents/report`, `documents/templates`, `documents/templates/{id}`
- **Reports.php:** `alerts`, `alerts/dismiss`, `dashboard`, `reports/(financial|occupancy|no_shows|sessions|waitlist|returns|patients|receivables|packages)`
- **Portal.php:** `patients/{id}/portal`, `patients/{id}/portal/invite`, `portal-accounts/{id}/revoke`, `portal/activate`, `portal/appointments`, `portal/assignments`, `portal/assignments/{id}/adherence`, `portal/documents`, `portal/documents/{id}/pdf`, `portal/files/{id}`, `portal/login`, `portal/logout`, `portal/me`
