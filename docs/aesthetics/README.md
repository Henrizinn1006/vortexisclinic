# Vortexis Aesthetics

Produto 02 do ecossistema Vortexis Clinic: gestão de clínicas de estética, esteticistas, biomédicos habilitados e profissionais autônomos. Ele roda no mesmo projeto e no mesmo banco do **Vortexis Therapy** (antigo "Sistema para Terapeutas"), em PHP + MySQL na Hostinger. Não exige VPS, Node, Docker nem workers.

| Item | Caminho |
|---|---|
| Aplicativo (PWA próprio) | `public_html/aesthetics/` → `https://vortexisclinic.com.br/aesthetics/` |
| Página comercial | `public_html/vortexis-aesthetics/` |
| API JSON | `public_html/api/aesthetics.php?r=...` |
| Backend | `server/aesthetics/*.php` (fora da pasta pública) |
| Banco | `migrations/007_products.sql`, `migrations/008_aesthetics.sql` (tabelas `ae_*`) |
| Testes | `tests/aesthetics/api_integration.py`, `tests/aesthetics/pwa.test.mjs` |
| Demonstração local | `tests/aesthetics/seed_demo.py` (recusa servidores fora de `development`) |
| Rollback | `docs/aesthetics/ROLLBACK.sql` |

Veja também [PERMISSOES-E-ROTAS.md](PERMISSOES-E-ROTAS.md) e [TESTES-E-PENDENCIAS.md](TESTES-E-PENDENCIAS.md).

## Arquitetura

- **Login central.** Usa as mesmas tabelas `users` e `user_sessions`, o mesmo cookie de sessão e o mesmo CSRF do Therapy. A tela de login do Aesthetics chama `api/clinic.php?r=auth/login`. Contas só do Aesthetics entram sem ambiente Therapy. Se uma delas tentar abrir o Therapy, recebe `product_not_enabled`.
- **Tenant por clínica ou profissional.** Fica em `tenants`, com a nova coluna `product='aesthetics'`. Os vínculos ficam em `ae_memberships`, e uma mesma pessoa pode estar em vários ambientes. A escolha do ambiente é explícita e fica guardada na sessão do servidor (`ae_tenant`). Ela é revalidada a cada requisição. Pessoas que já têm conta recebem **convite** e precisam aceitá-lo.
- **Isolamento.** Toda tabela `ae_*` tem `tenant_id`, chaves compostas `(tenant_id,id)` e chaves estrangeiras compostas. Toda consulta filtra pelo tenant da sessão, inclusive arquivos, PDFs, buscas e exportações. As escritas de um ambiente são serializadas por trava no tenant: isso resolve concorrência de agenda, pacotes, estoque e pagamentos.
- **Dados sensíveis cifrados.** XChaCha20-Poly1305, com as chaves que o sistema já usa. Isso vale para ficha de saúde, anamneses, registros de atendimento e suas versões, e documentos emitidos. As fotos são reprocessadas com GD (EXIF/GPS removidos), cifradas e gravadas em `var/clinic/ae-photos`, fora da raiz pública e com nome aleatório.
- **Dinheiro** em `DECIMAL(12,2)` no banco e centavos inteiros no PHP. Quantidades de estoque em `DECIMAL(12,3)`.
- **Assinatura.** Usa `billing_tokens` (com a nova coluna `product`) e `billing_redemptions`. Tokens Aesthetics começam com `VA-` e não liberam o Therapy (e vice-versa). Estados possíveis: ativo, cortesia (token), em carência, expirado, pendente e cancelado (conta suspensa). Carência e modo somente leitura são configuráveis no painel central. Nenhum dado é apagado por falta de pagamento.
- **PWA.** Manifest próprio (`id ./`, nome "Vortexis Aesthetics"), service worker com escopo `/aesthetics/` e cache `vortexis-aesthetics-offline-v*` (só a página de reconexão e os ícones oficiais). API, fotos e PDFs usam somente a rede.

## Vortexis Therapy (renomeação)

Só o nome exibido mudou: site, página comercial, login, menu, manifest (`name: Vortexis Therapy`, `short_name: Therapy`) e catálogo (migration 007). As URLs `/sistema/` e `/sistema-para-terapeutas/` e o `id` do manifest continuam iguais, então quem já instalou o aplicativo não perde a instalação. `/therapy/` redireciona para `/sistema/`.

## Instalação local

1. MySQL/MariaDB local e `config/clinic.php` com `environment => development` (veja `config/clinic.example.php`; nenhum `.env` novo é necessário).
2. `php scripts/migrate.php`
3. `php -S 127.0.0.1:4173 -t public_html` (ou `INICIAR-SISTEMA.ps1`) e acesse `http://127.0.0.1:4173/aesthetics/`.
4. Opcional, demonstração com dados fictícios: `python tests/aesthetics/seed_demo.py --admin-email SEU_ADMIN --admin-password ...`

## Publicação na Hostinger

1. **Backup antes de tudo:** `php scripts/backup.php create ARQUIVO CHAVE` e `verify`, guardando cópia externa.
2. Envie `server/aesthetics/`, `public_html/aesthetics/`, `public_html/vortexis-aesthetics/`, `public_html/therapy/`, `public_html/api/aesthetics.php`, as migrations 007/008 e os arquivos alterados listados em TESTES-E-PENDENCIAS.md. Não envie `config/` nem `.tools/`.
3. Rode `php scripts/migrate.php` (aplica só 007 e 008; o schema inicial **não** é reimportado). A migration precisa rodar **antes** dos arquivos PHP novos ficarem ativos, porque o login consulta `ae_memberships`.
4. Permissões: pastas `var/clinic`, `var/clinic/ae-photos` e `var/clinic/pdf-cache` com 0700 e fora de `public_html`. Ficam como já está hoje para `documents`.
5. No painel central: **Configurações** (preços do Aesthetics opcionais, carência, somente leitura) → **Assinaturas e tokens** (gerar token com produto "Vortexis Aesthetics") → **Sistemas** (marcar o Aesthetics como visível quando a homologação terminar).
6. Valide em homologação com dados fictícios. Teste instalação real em Android, iPhone e desktop (não testado aqui).

Cron: não é obrigatório. Alertas, vencimento de pacotes e status de assinatura são calculados no acesso. O backup diário continua o mesmo de antes e agora inclui as fotos do Aesthetics (`scripts/backup.php` foi atualizado e testado com restauração).

## Rollback

- Código: restaure os arquivos anteriores (o pacote de release guarda `previous/`). As migrations 007/008 são aditivas: o Therapy funciona com elas aplicadas.
- Banco: `docs/aesthetics/ROLLBACK.sql`, somente com backup verificado e aprovação. Ele apaga os dados do Aesthetics.
