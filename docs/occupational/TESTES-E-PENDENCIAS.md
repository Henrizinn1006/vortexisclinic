# Vortexis Occupational: testes executados e pendências

Executado em 28/11/2026, ambiente local (PHP 8 + MariaDB, Chrome headless). Somente dados fictícios. Nada foi executado no banco da Hostinger.

## Resultados reais

| Suíte | Resultado |
|---|---|
| `tests/occupational/api_integration.py` (API real + banco descartável) | 14/14 OK |
| Regressão Speech / Dental / Nutrition / Physio / Aesthetics | 12/12, 16/16, 14/14, 17/17, 17/17 OK |
| Regressão Therapy (`api`, `billing`, `backup`, `delivery`, `integration`) | 30, 7, 5, 5, 14 OK |
| DOM + PWA de todos os produtos (`node --test ...`) | 82/82 OK |
| `node scripts/check.mjs` | OK |
| Navegação Playwright desktop e celular (390 px): 35 telas + 32 modais; sessão com nível de apoio atualizando o gráfico ordinal; perfil ocupacional com "Não avaliado"; endereço protegido sob demanda; recurso reservado aparecendo no atendimento | sem erros |
| Portal do responsável (convite, ativação, atividade com segurança e duração, adesão com dificuldades, documento liberado, sem dados clínicos, sem rolagem horizontal) | OK desktop e celular |
| Painel administrativo: preço/carência do Occupational salvos sem alterar os outros produtos; preço exibido em `site.php` | OK |
| Página comercial `vortexis-occupational/` | sem erros, sem rolagem horizontal (desktop e celular) |
| Backup cifrado com anexo em `oc-files` → verify → restore em banco vazio | OK (285 tabelas, contagens iguais, arquivo restaurado idêntico) |
| `ROLLBACK.sql` em cópia restaurada | 50 tabelas `oc_*` removidas, 235 restantes intactas, contas Occupational suspensas; 013 reaplicada limpa |

### O que a suíte do Occupational cobre

1. Assinatura pendente → cortesia com token `VO-`; token de outro produto recusado.
2. Sem sessão (401), CSRF inválido e Origin estranha (403).
3. Pacientes com contexto e acessibilidade; endereço cifrado no banco, fora do cadastro, visível só sob demanda e auditado, negado ao financeiro e a outra clínica; responsáveis com papéis, escopo e vigência; SQLi e XSS armazenado como texto.
4. Agenda: conflito, feriado, visita domiciliar e escolar sem autorização recusadas, escola sem local recusada, endereço não copiado, remoto, lista de espera, recorrência, 4 requisições simultâneas → 1 sucesso.
5. Perfis: gestor, recepção e financeiro sem prontuário nem evolução; recepção sem indicador clínico no painel; financeiro sem recursos; profissional fora da equipe bloqueado; membro inativado perde acesso.
6. Perfil ocupacional por contexto e faixa etária com "não avaliado / não se aplica", fonte da informação, obrigatórios do modelo, finalizar, edição recusada, adendo preserva original, marcadores e tecnologia assistiva no alerta, conteúdo cifrado no banco.
7. Avaliações de AVD e AIVD por contexto: instrumento com direitos obrigatórios e de outro domínio recusado; itens com nível de apoio, frequência, adaptações e fonte (relato do cuidador separado da observação); valor sem unidade, nível inexistente e item vazio recusados; min e s não se misturam; "não avaliado" não vira zero.
8. Metas com atividade-alvo, contexto, prioridade e critério de alcance (obrigatório); nível de apoio ordinal na sessão (número recusado como `incompatible_scale`), unidade incompatível recusada, sessão duplicada recusada, sem cobrança; série ordinal com ranks, lacuna e contexto por registro; filtros por ambiente e período; escala reconfigurada não mistura registros antigos (`incompatible`); revisão versionada com meta suspensa; meta atingida; adendo; encaminhamento com justificativa e reabertura.
9. Biblioteca com categoria configurável e supervisão; atribuição sem condição de segurança recusada; portal do responsável restrito ao escopo, com segurança e duração; adesão com dificuldades; revogação imediata.
10. Anexos: vídeo sem autorização e sem responsável legal recusado; imagem de ambiente sem autorização recusada; áudio, arquivo disfarçado, PDF com JavaScript e anexo sem finalidade recusados; relatório só com as metas escolhidas, sem PDF antes da revisão; compartilhamento com escola sem autorização recusado, depois registrado com tipo e finalidade e auditado.
11. Pacotes com requisições simultâneas (sem consumo duplicado), falta sem regra contratual não gera cobrança, pagamento idempotente e estorno.
12. Assinatura vencida em somente leitura, relatórios, CSV, painel com os indicadores do prompt, produto não habilitado em outro sistema, administração e preços.
13. Recursos: tipos, nome duplicado, reserva duplicada e sobreposta recusadas, equipamento principal respeita reserva, devolução com higienização tira de uso até liberar, incidente torna indisponível, remarcação leva a reserva, empréstimo só de recurso emprestável e dentro da quantidade, redução de quantidade abaixo do emprestado recusada, alerta de atraso, devolução com dano, isolamento entre clínicas.
14. Adaptações: resultado obrigatório para concluir, histórico de versões cifrado, encerrada não é alterada, linha do tempo, isolamento; portal do paciente adulto sem prontuário, avaliações, sessões ou adaptações.

## Pendências e limitações

- Homologar em aparelhos reais (instalação do PWA, fotos e vídeos do celular) e na Hostinger com dados fictícios.
- MFA não existe no login central: avaliar antes de dados reais.
- Modelos de perfil, termos e relatórios são exemplos: validar com o responsável técnico e o jurídico (LGPD, COFFITO, representação de menores, retenção).
- `managed_systems.visible=0`: o Occupational só aparece no site após você liberar em **Sistemas**. Preço não foi fixado.

## Arquivos alterados no núcleo existente

`server/app/Products.php`, `public_html/admin/assets/admin.js`, `public_html/sistema/assets/{actions.js, billing.js}`, `scripts/package.ps1`, `docs/PRODUTOS.md`, `README.md`, `release/README.md`. Cópias anteriores em `release/occupational-20261128/previous/`.
