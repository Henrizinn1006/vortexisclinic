# Produtos do ecossistema Vortexis Clinic

Um projeto, um banco, um login. Cada produto tem PWA, API, backend, migration, testes e documentação próprios, com o mesmo desenho de pastas:

| # | Produto | App | Página comercial | API | Backend | Prefixo / token | Migration | Docs |
|---|---|---|---|---|---|---|---|---|
| 01 | Vortexis Therapy | `public_html/sistema/` | `sistema-para-terapeutas/` | `api/clinic.php` | `server/app/` | — | 001–007 | [sistema/](sistema/) |
| 02 | Vortexis Aesthetics | `public_html/aesthetics/` | `vortexis-aesthetics/` | `api/aesthetics.php` | `server/aesthetics/` | `ae_` / `VA-` | 008 | [aesthetics/](aesthetics/README.md) |
| 03 | Vortexis Physio | `public_html/physio/` | `vortexis-physio/` | `api/physio.php` | `server/physio/` | `ph_` / `VP-` | 009 | [physio/](physio/README.md) |
| 04 | Vortexis Nutrition | `public_html/nutrition/` | `vortexis-nutrition/` | `api/nutrition.php` | `server/nutrition/` | `nu_` / `VN-` | 010 | [nutrition/](nutrition/README.md) |
| 05 | Vortexis Dental | `public_html/dental/` | `vortexis-dental/` | `api/dental.php` | `server/dental/` | `dt_` / `VD-` | 011 | [dental/](dental/README.md) |
| 06 | Vortexis Speech | `public_html/speech/` | `vortexis-speech/` | `api/speech.php` | `server/speech/` | `sp_` / `VS-` | 012 | [speech/](speech/README.md) |
| 07 | Vortexis Occupational | `public_html/occupational/` | `vortexis-occupational/` | `api/occupational.php` | `server/occupational/` | `oc_` / `VO-` | 013 | [occupational/](occupational/README.md) |
| 08 | Vortexis Management | `public_html/management/` | `vortexis-management/` | `api/management.php` (+ `api/management-webhook.php`) | `server/management/` | `mg_` / `VM-` | 014 | [management/](management/README.md) |
| 09 | Vortexis Medical | `public_html/medical/` | `vortexis-medical/` | `api/medical.php` (+ `api/medical-webhook.php`) | `server/medical/` | `md_` / `VMD-` | 015 | [medical/](medical/README.md) |
| — | Planos personalizados ("Monte seu plano") | `public_html/planos/` | — | `api/clinic.php?r=plans/...` (+ `api/plans-webhook.php`, cron `scripts/plans-cron.php`) | `server/app/Plans.php` | `plan_` | 017 | [planos/](planos/README.md) |
| 10 | Vortexis Vet | `public_html/vet/` | `vortexis-vet/` | `api/vet.php` (+ `api/vet-webhook.php`, cron `scripts/vet-cron.php`) | `server/vet/` | `vt_` / `VVT-` | 016 | [vet/](vet/README.md) |

## Onde cada coisa fica

```text
public_html/<produto>/            PWA (index, sw.js, manifest, assets/, portal/)
public_html/vortexis-<produto>/   página comercial
public_html/api/<produto>.php     roteador da API
server/<produto>/                 regras de negócio (fora da pasta pública)
server/app/Products.php           REGISTRO ÚNICO dos produtos integrados
migrations/0NN_<produto>.sql      tabelas do produto
tests/<produto>/                  API, PWA e demonstração
tests/common/                     base compartilhada dos testes de API
docs/<produto>/                   README, permissões e rotas, testes, ROLLBACK.sql
release/<produto>-<data>/         pacote entregue + previous/ (arquivos antes da troca)
var/clinic/<prefixo>-files/       anexos cifrados (fora da pasta pública, no backup)
qa/                               resultados locais de teste (não publicar)
```

## Novo produto

1. Acrescente a entrada em `server/app/Products.php` (nome, prefixo, namespace, token, pastas).
2. Crie `server/<produto>/`, `public_html/api/<produto>.php`, a migration e o PWA.
3. Testes de API herdam de `tests/common/api_base.py`.
4. Acrescente a pasta de docs em `scripts/package.ps1`.

Assinatura, painel administrativo, preços públicos, backup e criação de ambientes passam a reconhecer o produto pelo registro.
