# Planos personalizados: testes executados

Ambiente local PHP 8 + MariaDB 10.11, bancos descartáveis, provedor de testes (`sandbox`), somente dados fictícios. Data: 06/12/2026.

| Verificação | Resultado |
|---|---|
| `tests/plans/api_integration.py` | 12/12 OK |
| Regressão: sistema/Therapy (30 + cobrança 7 + entrega 5 + backup 5), Aesthetics 17, Physio 17, Nutrition 14, Dental 16, Speech 12, Occupational 14, Medical 16, Vet 16, Management 21 | todas OK |
| DOM/PWA (99) e `scripts/check.mjs` | OK |
| Backup cifrado → restauração em banco vazio | contagens `plan_*` idênticas |
| `ROLLBACK.sql` no banco restaurado | 0 tabelas `plan_*`, demais dados intactos |
| Navegador (Chrome), desktop e celular 390 px: seleção, R$ 340,00 / R$ 3.672,00 / equivalente R$ 306,00 / economia R$ 1.128,00, remoção de item, cadastro, aceite, checkout de teste, aprovação, Minha conta, simulação e agendamento de alteração, painel comercial (novo preço, faixa inválida recusada) | sem erros de JavaScript nem HTTP 5xx, sem rolagem horizontal |
| Produto liberado pelo plano (Physio): criar ambiente e abrir o painel | OK (produto não contratado continua bloqueado: coberto na suíte de API com o Management) |

Cobertura da suíte: catálogo sem preços (nada vendável), validação do painel (faixas sobrepostas, fora de 10–15%, 1 sistema com desconto, preço zero, produto inválido, acesso só para administradores); 0, 1, 2, 3, 4 e 10 produtos; mensal/anual; preços distintos e arredondamento; rateio que fecha com o total; ordem indiferente; duplicatas; produto inexistente, oculto ou fora da faixa; login obrigatório para orçamento; aceite obrigatório; total adulterado; orçamento de outra pessoa; **preço alterado durante o checkout**; orçamento expirado e reutilizado; assinatura duplicada; nada liberado antes do pagamento; pagamento libera só os produtos comprados (Management continua bloqueado, outra organização não acessa); webhook sem assinatura, com assinatura vencida, duplicado, fora de ordem, com status falso no corpo; estorno revoga acesso; recusa e nova tentativa; cancelamento agendado, desfazer, expiração com dados preservados em somente leitura; renovação gerada uma única vez, mudança de plano aplicada só no próximo ciclo, pagamento da renovação estende o período; inadimplência e expiração; cortesia vitalícia recusada e token fora da contagem; provedor desligado; CSRF; política com vigência futura; conversão de pagamentos do Mercado Pago (aprovado, recusado, estornado, valor ou vendedor divergente); conta criada no configurador entra no login central sem acesso a dados.

Correção incluída: a tela "Escolha o ambiente" dos nove produtos (exibida para quem ainda não tem ambiente, caso comum depois da compra) ficava com os elementos lado a lado; agora empilha.

Pendências: ver "Decisões pendentes" no [README](README.md). Integração com o Mercado Pago não executada contra o provedor real neste ambiente.
