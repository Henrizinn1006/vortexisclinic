# Vortexis Dental: permissões e rotas

## Perfis e permissões padrão

O gestor pode personalizar as permissões de cada pessoa. Acesso clínico exige, além da permissão, estar na **equipe de cuidado** do paciente (entra ao ser agendado como dentista do horário ou por inclusão do gestor). O gestor não tem acesso clínico automático; se também atende (dentista), recebe as permissões clínicas e segue a regra da equipe de cuidado.

| Permissão | Proprietário / gestor | Dentista | Recepção | Auxiliar autorizado | Financeiro | Estoque |
|---|---|---|---|---|---|---|
| Painel (`dashboard`) | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ |
| Consultar pacientes (`patients.read`) | ✓ | ✓ | ✓ | ✓ | ✓ |  |
| Cadastrar e editar pacientes (`patients.write`) | ✓ |  | ✓ |  |  |  |
| Ler prontuário, odontograma e avaliações (`clinical.read`) |  | ✓ |  | ✓ |  |  |
| Registrar prontuário, odontograma e avaliações (`clinical.write`) |  | ✓ |  | ✓ |  |  |
| Validar (finalizar) registros clínicos (`clinical.validate`) |  | ✓ |  |  |  |  |
| Radiografias, fotos intraorais e anexos (`attachments`) |  | ✓ |  | ✓ |  |  |
| Documentos clínicos e termos (`documents`) |  | ✓ |  |  |  |  |
| Portal do paciente (`portal.manage`) |  | ✓ |  |  |  |  |
| Consultar planos de tratamento e orçamentos (`treatment.read`) | ✓ | ✓ | ✓ |  | ✓ |  |
| Elaborar planos de tratamento e executar procedimentos (`treatment.write`) |  | ✓ |  |  |  |  |
| Apresentar orçamentos e registrar aceite (`quotes.manage`) | ✓ | ✓ | ✓ |  | ✓ |  |
| Autorizar descontos acima do limite (`discounts.authorize`) | ✓ |  |  |  |  |  |
| Gerenciar catálogo de procedimentos (`procedures.manage`) | ✓ |  |  |  |  |  |
| Consultar agenda (`schedule.read`) | ✓ | ✓ | ✓ | ✓ |  |  |
| Agendar e alterar horários (`schedule.write`) | ✓ | ✓ | ✓ |  |  |  |
| Convênios, autorizações e repasses (`insurance.manage`) | ✓ |  | ✓ |  | ✓ |  |
| Consultar financeiro (`finance.read`) | ✓ |  | ✓ |  | ✓ |  |
| Lançar cobranças, pagamentos e despesas (`finance.write`) | ✓ |  | ✓ |  | ✓ |  |
| Gerenciar repasses e comissões (`commissions.manage`) | ✓ |  |  |  | ✓ |  |
| Consultar estoque (`inventory.read`) | ✓ | ✓ |  | ✓ |  | ✓ |
| Movimentar estoque (`inventory.write`) | ✓ | ✓ |  | ✓ |  | ✓ |
| Cadastrar itens e autorizar saldo negativo (`inventory.manage`) | ✓ |  |  |  |  | ✓ |
| Relatórios (`reports`) | ✓ |  |  |  | ✓ | ✓ |
| Exportar relatórios (`reports.export`) | ✓ |  |  |  | ✓ |  |
| Gerenciar equipe e equipes de cuidado (`team.manage`) | ✓ |  |  |  |  |  |
| Configurações, cadeiras e equipamentos (`settings.manage`) | ✓ |  |  |  |  |  |
| Assinatura (`subscription.manage`) | ✓ |  |  |  |  |  |

Regras que o servidor aplica independentemente da interface:

- Validar (finalizar) registros clínicos e odontogramas: somente dentista da equipe de cuidado. Auxiliares registram rascunhos.
- Desconto acima do limite da clínica (Configurações): exige `discounts.authorize`; quem autorizou fica no orçamento e na auditoria.
- Política de saldo negativo: só o gestor liga/desliga; cada saída negativa exige `inventory.manage` e marcação explícita.
- Inativar um membro remove seus vínculos de equipe de cuidado na mesma transação.
- Portal: sessão própria, nunca acessa rotas da equipe; vê só os dados do próprio paciente.

## Rotas da API (`api/dental.php?r=`)

Todas as escritas exigem POST com CSRF e Origin válidos. Respostas `{ok,data}` ou `{ok:false,error:{code,message,fields}}`.

- **Account.php:** `account/logout`, `account/password`, `account/profile`, `account/reauth`, `account/register`, `me`, `settings`, `subscription`, `subscription/redeem`, `team`, `team/{id}`, `workspaces`, `workspaces/{id}/(accept|decline)`, `workspaces/select`
- **Patients.php:** `consents`, `consents/{id}/revoke`, `patients`, `patients/{id}`, `patients/{id}/(archive|restore)`, `patients/{id}/care-team`, `patients/{id}/history`, `patients/duplicates`
- **Schedule.php:** `appointments`, `appointments/{id}`, `appointments/{id}/cancel-block`, `appointments/{id}/reminder`, `appointments/{id}/reopen`, `appointments/{id}/reschedule`, `appointments/{id}/status`, `hours`, `procedures`, `procedures/{id}`, `resources`, `resources/{id}`, `units`, `units/{id}`
- **Clinical.php:** `anamnesis/templates`, `anamnesis/templates/{id}`, `ortho-events`, `patients/{id}/alerts`, `record/pdf`, `record/timeline`, `records`, `records/{id}`, `records/{id}(/finalize|/revise)?`, `records/{id}/revisions/{id}`
- **Chart.php:** `charts`, `charts/{id}`, `charts/{id}(/finalize|/addendum)?`, `charts/{id}/pdf`, `charts/catalog`, `charts/compare`
- **Treatment.php:** `plan-items/{id}/(execute|cancel)`, `plans`, `plans/{id}`, `plans/{id}/status`, `plans/{id}/versions/{id}`, `quotes`, `quotes/{id}`, `quotes/{id}(/present|/accept|/reject|/cancel)?`, `quotes/{id}/pdf`
- **Inventory.php:** `inventory/items`, `inventory/items/{id}`, `inventory/movements`
- **Insurance.php:** `insurance/authorizations`, `insurance/authorizations/{id}`, `insurers`, `insurers/{id}`
- **Documents.php:** `attachments`, `attachments/{id}/delete`, `attachments/{id}/file`, `documents`, `documents/{id}(/pdf)?`, `documents/{id}(/review|/accept|/void|/release)?`, `documents/report`, `documents/templates`, `documents/templates/{id}`
- **Finance.php:** `commissions`, `commissions/pay`, `commissions/rules`, `commissions/rules/{id}/deactivate`, `finance/expenses`, `finance/expenses/{id}/(pay|cancel)`, `finance/payments`, `finance/payments/{id}/(reverse|reconcile)`, `finance/receivables`, `finance/receivables/{id}`, `finance/receivables/{id}/cancel`, `finance/summary`, `finance/suppliers`
- **Reports.php:** `alerts`, `alerts/dismiss`, `dashboard`, `reports/(financial|occupancy|no_shows|production|pending_treatments|quotes|returns|patients|receivables|inventory|insurance)`
- **Portal.php:** `patients/{id}/portal`, `patients/{id}/portal/invite`, `portal-accounts/{id}/revoke`, `portal/activate`, `portal/appointments`, `portal/documents`, `portal/documents/{id}/pdf`, `portal/login`, `portal/logout`, `portal/me`, `portal/quotes`, `portal/quotes/{id}/pdf`
