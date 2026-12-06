# Planos personalizados ("Monte seu plano")

Configurador comercial para contratar um ou mais dos dez produtos (Therapy, Aesthetics, Physio, Nutrition, Dental, Speech, Occupational, Management, Medical e Vet), no plano mensal ou anual, com desconto por combinação. Uma assinatura por organização, uma cobrança por ciclo, e cada PWA continua independente: a assinatura libera **só** os produtos contratados.

| Item | Caminho |
|---|---|
| Página pública | `public_html/planos/` → `https://vortexisclinic.com.br/planos/` (aceita `?sistemas=vet,dental`) |
| Minha conta (assinatura, faturas, alterar, cancelar) | `planos/#conta` |
| Painel comercial | Administração › **Planos e preços** (`public_html/admin/assets/plans-admin.js`) |
| API | `api/clinic.php?r=plans/...` (mesma sessão e CSRF do login central) |
| Webhook | `api/plans-webhook.php?provider=mercadopago` (ou `sandbox` em desenvolvimento) |
| Backend | `server/app/Plans.php` (motor, assinatura, provedor) e `server/app/Entitlements.php` (direito lido pelos produtos) |
| Banco | `migrations/017_plans.sql` (12 tabelas `plan_*`) |
| Cron | `scripts/plans-cron.php`, de hora em hora |
| Testes | `tests/plans/api_integration.py` |
| Rollback | `docs/planos/ROLLBACK.sql` |

## Fluxo

Seleção dos sistemas → mensal/anual → resumo imediato (estimativa no navegador, conferida no servidor em seguida) → entrar ou criar conta → orçamento emitido pelo servidor (validade configurável, padrão 60 min) → nome da organização, CPF/CNPJ opcional, e-mail de cobrança → **aceite** do valor, frequência e renovação → checkout no provedor → confirmação pelo webhook (consultando o provedor) → liberação dos produtos.

Com zero itens o botão Continuar fica desabilitado; itens podem ser removidos no resumo sem recarregar.

## Preços e descontos

- Preço mensal por produto em `plan_prices`, **versionado** (cada alteração é uma nova linha, com vigência, autor e observação; nunca retroage). Visível no catálogo e "conta para a faixa" são configuráveis por produto. **A migration não cadastra preço nenhum**: sem preço o produto aparece como "Preço em definição" e não pode ser contratado.
- Política em `plan_policies` + `plan_policy_tiers` (versões). Inicial: 1 sistema 0%, 2 sistemas 10%, 3 sistemas 12%, 4 a 10 sistemas 15%, anual +10%. O painel valida faixas de 1 a 10 sem buracos nem sobreposição, 0% para um sistema e 10%–15% para combinações; incentivo anual de 0% a 30%.
- Conta só produtos pagos, distintos e elegíveis. Tokens de cortesia não entram na contagem; produto com cortesia **vitalícia** é recusado na seleção (evita cobrança duplicada). Cortesia temporária é informada antes do aceite e **não** vira assinatura sozinha. Sem cupons.

Cálculo (centavos inteiros, arredondamento comercial meio-para-cima, um único arredondamento no total):

```
S = soma dos preços mensais  ·  d = desconto da faixa  ·  a = desconto anual
Mensal = S × (1 − d)
Anual  = 12 × S × (1 − d) × (1 − a)
```

O total é rateado entre os itens pelo método dos maiores restos, de modo que a soma dos itens é sempre igual à cobrança. Exemplo testado: Physio + Nutrition + Dental + Medical a R$ 100,00 → R$ 340,00/mês; anual R$ 3.672,00 (sem incentivo seria R$ 4.080,00; desconto anual R$ 408,00), equivalente a R$ 306,00/mês, economia de R$ 1.128,00/ano. O equivalente mensal é mostrado como referência, nunca como cobrança mensal.

O servidor recusa: seleção vazia, IDs repetidos, produto inexistente/oculto/desativado, período inválido, orçamento expirado ou já usado, **preço ou política alterados depois do orçamento** (o cliente vê os valores novos) e total diferente do exibido (`expected_total_cents`).

## Assinatura, faturas e acesso

Estados: `pending` (aguardando pagamento), `active`, `past_due` (renovação não paga após o fim do período), `cancel_scheduled`, `expired`, `refunded`, `canceled` (contratação abandonada).

- **Acesso** só depois da confirmação do pagamento. Cada produto contratado ganha um direito (`plan_entitlements`) válido até o fim do período pago, ligado ao ambiente do titular naquele produto (o existente mais antigo ou o primeiro criado depois — licença de 1 ambiente por produto). O `access()` de cada produto e o do Therapy consultam esse direito; nada libera outro produto nem outra organização. Comprar o Management não libera os outros PWAs.
- **Renovação:** o cron gera a fatura do próximo ciclo alguns dias antes (padrão 7) e o titular paga pelo link em Minha conta. Não há cobrança automática no cartão nesta versão — nada é cobrado em silêncio.
- **Inadimplência:** fatura não paga → `past_due` no fim do período; cada produto aplica a carência dele (padrão 7 dias) e depois fica **somente leitura** (dados e prontuários nunca são apagados); a assinatura expira após a carência da política.
- **Cancelamento:** agendado para o fim do período pago, com acesso até lá; pode ser desfeito. Contratação pendente pode ser cancelada.
- **Alterar plano:** incluir/remover sistemas e trocar mensal/anual com simulação do novo valor e aceite explícito. Entra em vigor no **próximo ciclo** (a fatura de renovação já sai com o novo plano). Removidos continuam liberados até o fim do período pago. Upgrade imediato com pró-rata não foi implementado.
- **Estorno:** revoga na hora os direitos daquela fatura e marca a assinatura como estornada.

## Provedor de pagamento

Interface substituível em `Plans.php` (`planGatewayCreate`, `planGatewayStatus`). Configuração em `config/billing.php` (fora de `public_html`):

| `plans_provider` | Uso |
|---|---|
| `none` (padrão) | Checkout desligado; a página mostra "contratação online em preparação". |
| `mercadopago` | Checkout Pro do Mercado Pago com as credenciais já existentes do Therapy (`access_token`, `webhook_secret`, `collector_id`, `live_mode`, `public_url` https). Webhook com a assinatura `x-signature` do Mercado Pago; o pagamento é sempre consultado na API e conferido (valor, moeda, vendedor, modo). |
| `sandbox` | Provedor de **testes**, só com `environment=development`: página `planos/teste-pagamento.html` com Aprovar/Recusar/Estornar; o servidor processa como notificação e consulta o estado antes de liberar. Recusado em produção. |

Webhooks: autenticação (HMAC, janela de 5 min), deduplicação por id do evento, eventos fora de ordem ignorados, estorno nunca é desfeito, status do corpo nunca é usado. Não armazenamos dados de cartão.

## Instalação na Hostinger

1. Backup cifrado e verificado.
2. Envie os arquivos do pacote e rode `php scripts/migrate.php` (aplica a 017).
3. Cadastre os preços em Administração › Planos e preços (e revise a política) — **após aprovação comercial**.
4. Mercado Pago: credenciais de teste primeiro (`live_mode=false`), `plans_provider='mercadopago'`, webhook do painel do Mercado Pago apontando para `https://SEU_DOMINIO/api/plans-webhook.php?provider=mercadopago` (evento *Pagamentos*). Faça uma compra de teste ponta a ponta antes de `live_mode=true`.
5. Cron de hora em hora: `php /home/USUARIO/domains/SEU_DOMINIO/vortexisclinic2.0/scripts/plans-cron.php`.
6. Depois de mudar `config/billing.php`, aguarde alguns segundos (cache de PHP).

Rollback: [ROLLBACK.sql](ROLLBACK.sql) e restauração dos arquivos de `release/planos-*/previous`.

## Decisões pendentes (aprovação comercial antes da produção)

- Preços individuais de cada produto (nenhum está cadastrado).
- Provedor de pagamento definitivo e homologação do Mercado Pago com credenciais de teste reais — **a integração com o Mercado Pago está implementada, mas não foi executada contra o Mercado Pago neste ambiente** (sem acesso à internet daqui); a conversão das respostas foi testada com dados simulados.
- Limites de usuários/unidades por plano (hoje: 1 ambiente por produto por assinatura; usuários convidados seguem as regras de cada produto).
- Política definitiva de alterações (upgrade imediato/pró-rata), renovação automática no cartão e parcelamento anual (não implementados).
- Texto dos Termos de Uso para assinaturas combinadas.
