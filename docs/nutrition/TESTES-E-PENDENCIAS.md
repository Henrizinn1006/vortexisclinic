# Vortexis Nutrition: testes executados e pendências

Data: 27/11/2026. Ambiente: PHP 8.3 CLI + MariaDB 10.11 locais, bancos descartáveis e somente dados fictícios. **Nada foi publicado nem executado no banco de produção.**

## Resultados reais

| Suíte | Resultado |
|---|---|
| `tests/nutrition/api_integration.py` (Nutrition, API real) | **14/14 aprovados**, sem warnings nem erros 500 no log do PHP |
| `tests/nutrition/pwa.test.mjs` | **4/4 aprovados** (manifest, cache isolado, rotas não interceptadas, portal sem armazenamento local e token fora da URL) |
| Regressão Physio `tests/physio/api_integration.py` | **17/17 aprovados** |
| Regressão Aesthetics `tests/aesthetics/api_integration.py` | **17/17 aprovados** |
| Regressão Therapy `tests/sistema/api_integration.py`, `billing`, `delivery`, `backup`, `tests/integration.py` | **30/30, 7/7, 5/5, 5/5, 14/14 aprovados** |
| Testes de DOM e PWA (`tests/sistema/dom.test.mjs`, `billing.dom.test.mjs`, `tests/contact*.mjs`, PWAs de Aesthetics, Physio e Nutrition) e `scripts/check.mjs` | **59/59 aprovados**; check OK |
| Backup e restauração manual | backup cifrado com anexo do Nutrition, verificado e restaurado em banco vazio: planos publicados, anexos e arquivo em `nu-files` recuperados (arquivo idêntico byte a byte) |
| `ROLLBACK.sql` | executado no banco restaurado: removeu as 42 tabelas `nu_*` e o registro da migration 010 sem afetar Therapy, Aesthetics e Physio |
| Navegador real (Chrome headless + Playwright), 1366 px e 390 px | 18 telas e 16 abas da ficha do paciente sem erro de JavaScript, sem erro 500 e sem rolagem horizontal. 21 modais abertos (registro, anamnese, avaliação, meta, exame, registro alimentar, equipe de cuidado, convite do portal, pacote, modelo, agendamento, alimento, importação, receita, modelo de anamnese, tipo de consulta, recurso, equipe). Fluxos pela interface: editar quantidade no plano com recálculo dos totais, salvar rascunho, incluir alimento por busca, publicar com confirmação de revisão e ciência de alertas, rascunho de relatório de evolução e anotação |
| Portal do paciente (desktop e celular) | ativação por convite (token removido da URL), plano publicado sem dados internos, PDF, consultas, envio de água, dúvida e diário, saída e novo login |
| Página comercial `vortexis-nutrition/` | sem erros e sem rolagem horizontal em 1366 e 390 px |
| Painel central | Nutrition em sistemas, contas, tokens e configurações; preço e carência do Nutrition salvos e publicados em `site.php` sem alterar os do Physio |

Observação: o único erro de console nas execuções é o `401` esperado da verificação de sessão antes do login.

### O que a suíte do Nutrition cobre

- **Contratação/cortesia:** ambiente novo pendente (402); token do Therapy recusado; token `VN-` libera e o segundo resgate é idempotente.
- **Sessão, CSRF, XSS e SQLi:** 401 sem login; CSRF inválido 403; filtro com `' OR 'x'='x` sem efeito; HTML devolvido como dado.
- **Pacientes:** duplicidade por CPF, e-mail, telefone e nome + nascimento **somente na mesma clínica**; isolamento (outra clínica recebe 404).
- **Agenda:** conflito de horário, teleatendimento exige a opção habilitada e link `https://`, 4 reservas simultâneas → 1 aprovada, série recorrente inteira ou nenhuma.
- **Perfis:** gestor **sem** acesso clínico automático; recepção agenda e cadastra mas recebe 403 nas rotas clínicas; nutricionista fora da equipe de cuidado recebe 403 e ganha acesso ao ser agendado; gestor que não atende não lê prontuário mesmo na equipe.
- **Anamnese:** campo obrigatório do modelo exigido só na finalização; edição de finalizado recusada; retificação exige motivo; marcadores geram alertas.
- **Avaliação:** IMC, Jackson & Pollock + Siri, Mifflin-St Jeor, Harris-Benedict revisada e GET conferidos contra cálculo independente em Python; **zero registrado como zero**; equação fora da faixa etária/população recusada; criança/gestante sem fórmula de adulto; evolução separa medidas de estimativas.
- **Alimentos:** valor negativo recusado; "tr"/vazio importados como ausentes; importação inválida não grava nada (tudo ou nada); licença obrigatória; medida caseira; receita com composição por 100 g.
- **Plano alimentar:** totais e diferença em relação à meta; total incompleto sinalizado; unidade incompatível recusada; alertas de alergia; publicação exige revisão e ciência dos alertas; **versão publicada preserva a composição mesmo após alterar o alimento na biblioteca**; conflito de versão do rascunho; PDF bloqueado antes da publicação; lista de compras; modelos e duplicação.
- **Portal:** convite exige portal ativo e consentimento; uso único; login; paciente vê só planos publicados próprios; autorrelato marcado; sessão do portal não acessa a área da equipe; revogação encerra o acesso; resposta a dúvida.
- **Pacotes e financeiro:** consumo de pacote, pagamento parcial, idempotência, estorno, comissão por tipo de consulta.
- **Anexos, exames e documentos:** foto exige consentimento; exame com correção e anulação; relatório de evolução nasce rascunho e o PDF só sai após revisão.
- **Assinatura:** expirado fica somente leitura (GET 200, POST 402); dados preservados.
- **Relatórios e produtos:** 8 relatórios em JSON e exportação CSV; exportação bloqueada para a recepção; conta só do Nutrition recebe `product_not_enabled` no Therapy; administrador não entra no ambiente; filtro por produto no painel; preços publicados em `site.php`; token Nutrition não vale no Therapy.

Como rodar: `python tests/nutrition/api_integration.py --php caminho/do/php` e `node --test tests/nutrition/pwa.test.mjs`.

## Pendências e limitações

1. **Pagamento online do Nutrition não está implementado.** Acesso por token, como Aesthetics e Physio. Sem gateway próprio do produto, **não há webhook do Nutrition para testar**; o webhook existente do Therapy segue coberto pela regressão.
2. **Nenhuma tabela de composição oficial é distribuída.** A clínica precisa importar uma base com licença adequada ou cadastrar alimentos. Os valores do demo são fictícios.
3. **Sem IA e sem prescrição automática**, por decisão do prompt: o sistema não sugere alimentos, quantidades, metas nem cardápios.
4. **Equações disponíveis são poucas** (IMC, Jackson & Pollock 3 dobras + Siri, Mifflin-St Jeor, Harris-Benedict revisada). Pediatria e gestação: não há curvas (IMC para idade, ganho de peso gestacional); o nutricionista informa os valores manualmente com a referência.
5. **Portal:** sem recuperação de senha por e-mail (o paciente pede novo convite); sem notificações; o link do convite é entregue manualmente pela clínica. Instalação do portal como app não é oferecida.
6. **Teleatendimento:** o Vortexis guarda o link e o consentimento; não cria salas, não grava e não transmite.
7. **Assinatura digital certificada (ICP-Brasil):** não há. PDFs trazem nome e CRN informados no cadastro da equipe. Requisitos de prontuário, guarda e assinatura devem ser validados com o CFN/CRN e o jurídico.
8. **Instalação do PWA em aparelhos físicos:** não testada. Manifest, escopo e service worker validados por teste automatizado.
9. **LGPD:** prazos de retenção, bases legais e exportação estruturada de todos os dados do titular precisam ser definidos com a clínica. Não há exclusão automática.
10. **MFA para contas privilegiadas:** não implementado (o núcleo não tem MFA).
11. **Código duplicado** entre Aesthetics, Physio e Nutrition (agenda, financeiro, pacotes, assinatura): dívida técnica registrada no README.
12. **Deploy:** a migration 010 precisa rodar antes de ativar `Auth.php`/`Core.php` novos. O Nutrition entra no catálogo com `visible=0`.

## Arquivos alterados no núcleo existente

- `server/app/Auth.php`: login aceita contas só do Nutrition.
- `server/app/Core.php`: `product_not_enabled` considera `nu_memberships`.
- `server/app/Billing.php`: produto `nutrition` com prefixo `VN-`.
- `server/app/Admin.php`: acesso, contagem de membros e pessoas do Nutrition; filtro por produto; caminhos fixos `nutrition/` e `vortexis-nutrition/`; slug reservado; preços, carência e somente leitura do Nutrition (campos ausentes mantêm o valor salvo).
- `server/app/Settings.php`: criação de conta Nutrition pelo painel.
- `server/app/PlatformContent.php`: publica `plans.nutrition`.
- `public_html/admin/assets/admin.js`, `public_html/sistema/assets/billing.js`, `public_html/sistema/assets/actions.js`: produto Nutrition nas listas e configurações.
- `scripts/backup.php`: inclui e restaura `nu-files`.
- `README.md`, `scripts/package.ps1`: referência à documentação do Nutrition.
