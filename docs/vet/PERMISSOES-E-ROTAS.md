# Vortexis Vet: permissões e rotas

Toda rota passa por `public_html/api/vet.php` (sessão, CSRF, `Origin`, assinatura e segundo fator quando ativado) e é validada de novo no servidor. Permissões personalizadas nunca dão acesso clínico a recepção e financeiro, nem prontuário ao auxiliar.

## Permissões padrão

| Permissão | Gestor | Veterinário | Auxiliar | Recepção | Financeiro |
|---|:-:|:-:|:-:|:-:|:-:|
| Painel | ✓ | ✓ | ✓ | ✓ | ✓ |
| Consultar tutores e animais | ✓ | ✓ | ✓ | ✓ | ✓ |
| Cadastrar tutores, animais e vínculos | ✓ | ✓ | | ✓ | |
| Unificar duplicados | ✓ | | | | |
| Prontuário (ler e registrar), atendimentos, vacinas, exames, ordens de internação | só se atender | ✓ | | | |
| Apoio clínico (peso, sinais vitais, administração e alimentação) | só se atender | ✓ | ✓ | | |
| Anexos e documentos | só se atender | ✓ | | | |
| Portal do tutor | ✓ | ✓ | | ✓ | |
| Agenda (ler / alterar) | ✓ / ✓ | ✓ / ✓ | ✓ / — | ✓ / ✓ | |
| Recepção (chegada e fila) | ✓ | ✓ | ✓ | ✓ | |
| Orçamentos | ✓ | ✓ | | ✓ | ✓ |
| Autorizar descontos | ✓ | | | | ✓ |
| Estoque (ler / movimentar) | ✓ / ✓ | ✓ / — | ✓ / ✓ | | ✓ / — |
| Financeiro, repasses, relatórios | ✓ | | | | ✓ |
| Serviços, preços, espécies, salas/leitos, equipe, configurações | ✓ | | | | serviços e preços |

O gestor (inclusive a dona do ambiente) não tem acesso clínico automático: só se marcado como "também atende". CRMV/UF são declarados e marcados como não verificados.

## Rotas (`api/vet.php?r=`)

| Área | Rotas |
|---|---|
| Conta e equipe | `me`, `workspaces…`, `account/…` (senha, segundo fator), `team`, `team/{id}`, `settings`, `settings/webhook-secret`, `subscription`, `subscription/redeem` |
| Tutores | `tutors` (GET busca/POST), `tutors/{id}` (GET/POST), `tutors/{id}/address`, `tutors/{id}/portal`, `tutors/{id}/portal/invite` |
| Animais | `species`, `species/{id}`, `animals` (busca por nome, microchip, tutor, telefone; filtros espécie e situação), `animals/{id}`, `animals/{id}/status`, `animals/{id}/history`, `animals/{id}/tutors`, `animals/{id}/merge`, `animals/{id}/weights`, `animals/{id}/alerts`, `animals/duplicates`, `tutor-links/{id}/revoke`, `weights`, `weights/{id}/error`, `consents`, `consents/{id}/revoke` |
| Agenda | `units`, `services`, `hours`, `appointments…`, `holidays`, `waitlist`, `reception`, `resources`, `reservations` |
| Prontuário | `encounters…` (finalize, addendum), `records…`, `record/timeline`, `record/pdf`, `record/export`, `anamnesis…`, `allergies`, `medications`, `vitals`, `codes`, `catalogs` |
| Exames e documentos | `exams/orders`, `exams/results…`, `documents…` (finalize, release, void, pdf, verify), `documents/templates…`, `attachments…` |
| Vacinas e lembretes | `preventive` (GET/POST), `preventive/{id}/apply`, `preventive/{id}/cancel`, `preventive/due`, `reminders`, `reminders/{id}/sent`, `reminders/{id}/dismiss` |
| Estoque | `stock`, `stock/products…`, `suppliers`, `stock/in`, `stock/out`, `stock/consume`, `stock/loss`, `stock/adjust`, `stock/movements` |
| Orçamentos | `prices`, `prices/quote`, `quotes`, `quotes/{id}`, `quotes/{id}/send|revise|accept|reject|cancel|charge` |
| Internação | `admissions`, `admissions/{id}`, `admissions/{id}/entries`, `admissions/{id}/bed`, `admissions/{id}/close`, `admission-entries/{id}/suspend|complete` |
| Financeiro | `packages…`, `finance/…` (receivables, payments, reverse, expenses, summary, suppliers), `commissions…` |
| Relatórios | `dashboard`, `alerts`, `alerts/dismiss`, `reports/{tipo}` (CSV/PDF): financial, sessions, occupancy, no_shows, waitlist, returns, patients, receivables, packages, delinquency, preventive, stock, commissions, expenses |
| Portal (tutor) | `portal/activate`, `portal/login`, `portal/logout`, `portal/me`, `portal/appointments`, `portal/vaccines`, `portal/documents`, `portal/documents/{id}/pdf`, `portal/returns` — sempre com `animal_id` e checagem de vínculo + escopo + consentimento a cada requisição |
| Webhook | `api/vet-webhook.php?tenant=ID` (HMAC-SHA256 `t=…,v1=…`, janela de 5 min, deduplicação) |
