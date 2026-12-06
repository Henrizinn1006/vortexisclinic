# Assinaturas e acessos gratuitos

Implementado em 13/11/2026. Código do sistema em `vortexisclinic2.0`. Nenhuma credencial ou cobrança real foi criada nesta entrega.

## Uso

- Responsável pela conta: menu **Minha assinatura** (`/sistema/#assinatura`).
- Administrador da plataforma: **Assinaturas e tokens** (`/sistema/#assinaturas-admin`). Usuários de consultório não podem gerar tokens. A função `platform_admin` já é administrada pelo utilitário privado `scripts/manage-users.php`.
- Mensal: **R$ 45,00**, um mês de acesso. Anual: **R$ 400,00**, doze meses de acesso. Preços vêm do servidor, em centavos.
- Pix: criação via Payments API, QR Code e copia e cola. Renovação manual por período; não é Pix Automático.
- Cartão: assinatura recorrente via `/preapproval`, com preenchimento no checkout hospedado do Mercado Pago, frequência de 1 ou 12 meses e consentimento explícito. Dados de cartão/CVV não passam pelo servidor da Clinic.
- Cadastro continua usando a tela atual. Ao ativar o controle de acesso, quem criar uma conta será direcionado à assinatura até pagar ou resgatar um token. O usuário continua podendo entrar, sair e trocar a senha.
- O responsável paga pelo ambiente (tenant); os membros autorizados compartilham a validade. A assinatura não altera os escopos clínicos dos usuários.

## Tokens

Na administração, clique em **Gerar token**, escolha **Um mês**, **Um ano** ou **Vitalício**, informe um nome e limite de usos (padrão: uma conta). A última data de resgate é opcional e usa UTC.

O código completo aparece somente na criação. Copie-o e entregue-o à pessoa autorizada, que deve entrar/criar sua conta e usar **Minha assinatura → Tem um token de acesso?**. Apenas o hash SHA-256 e um prefixo de identificação ficam armazenados; o código não aparece nas listagens ou na auditoria.

O prazo começa no resgate: um mês/ano civil com ajuste para o último dia do mês. Não é somado a outro token. Resgatar novamente na mesma conta não consome outro uso nem estende a validade. O token vitalício não tem vencimento temporal. Todos os tokens podem ser revogados pelo administrador, encerrando as liberações vinculadas; pagamentos válidos continuam concedendo acesso.

Resgatar token **não cancela uma assinatura recorrente existente**. A interface alerta e permite cancelar as próximas cobranças, conservando o período pago. Isso evita que uma isenção altere silenciosamente um contrato no provedor.

## Estado entregue

`payments_enabled=false` e `enforce_access=false` por padrão: interface e tokens funcionais, cobrança indisponível e acesso atual preservado. A interface identifica a fase de preparação. O bloqueio de acesso foi testado em banco separado com `enforce_access=true`; não foi imposto às contas locais existentes.

Para uma instalação exclusivamente por token, ative somente `enforce_access`: o resgate funciona sem Mercado Pago. Para a operação comercial, configure os pagamentos e depois ative o bloqueio.

## Conectar a conta Mercado Pago

1. Crie/configure a aplicação na conta vendedora e obtenha credenciais de teste, o ID do vendedor (`collector_id`) e a chave secreta de Webhooks. Cadastre a chave Pix nessa conta para receber Pix.
2. Copie `config/billing.example.php` para `config/billing.php`, fora de `public_html`. Esse arquivo é ignorado pelo Git e excluído do pacote de publicação. Defina `access_token`, `collector_id`, `webhook_secret` e `public_url` (HTTPS público, incluindo eventual subpasta). O Access Token é privado. Esta integração usa checkout hospedado para cartão e não exige Public Key no navegador.
3. Execute `php scripts/migrate.php` com o banco correto. As migrations adicionam tabelas de cobrança, sem substituir as tabelas clínicas.
4. Configure o webhook para `https://SEU-DOMINIO/api/mercadopago-webhook.php`, com os eventos **payment**, **subscription_preapproval** e **subscription_authorized_payment**. Inclua a subpasta, se houver. O endereço localhost não recebe notificações do Mercado Pago. Não configure IPN neste endpoint.
5. Ative `payments_enabled=true`. Use `live_mode=false` em homologação e contas de teste compatíveis. Teste Pix, cartão mensal/anual, recusa, cancelamento, notificações repetidas, reembolso e atraso na entrega. Os testes locais desta entrega substituem as respostas do provedor por dados sintéticos e não homologam a conta real.
6. Para produção, configure `environment=production` em `clinic.php`, credenciais reais, `live_mode=true`, HTTPS e `enforce_access=true`. Antes de ligar o bloqueio para contas existentes, conceda os tokens ou períodos pagos aplicáveis. Rode `php scripts/billing-preflight.php`; ele verifica configuração, não movimenta dinheiro nem valida credenciais com o provedor.
7. Agende `php /CAMINHO-PRIVADO/scripts/billing-reconcile.php` no cron da hospedagem, por exemplo a cada hora, para recuperar notificações perdidas. Monitore falhas, sem sobrepor execuções. Webhooks fazem a atualização principal em tempo próximo ao pagamento.

O PHP precisa de PDO MySQL, OpenSSL, `allow_url_fopen` e uma cadeia de certificados válida para HTTPS de saída. Não desative a validação TLS. Backend, configuração, migrations e scripts ficam fora de `public_html`. O empacotador inclui somente modelos de configuração, nunca segredos.

## Confirmação, renovação e recuperação

- O retorno do navegador não ativa acesso. A confirmação vem da consulta autenticada à API do Mercado Pago. Uma assinatura `authorized`, por si só, também não libera acesso: exige uma fatura efetivamente paga.
- O webhook verifica HMAC, ID assinado, timestamp (janela de 10 minutos) e correspondência com o corpo. O corpo não é utilizado como prova de pagamento. Eventos tardios rejeitados podem ser recuperados pela conciliação.
- Pagamentos são validados contra referência interna, vendedor, moeda BRL, valor, ambiente teste/produção e relação com a fatura recorrente. Os dados recebidos nunca escolhem o tenant diretamente.
- Cada pagamento tem ID único e período persistido. Eventos repetidos não somam meses. Datas de atualização preservam microssegundos; eventos antigos não sobrescrevem estados novos. Reembolso, inclusive parcial, e chargeback removem a liberação daquele pagamento; o histórico é preservado.
- No Pix, uma renovação antecipada começa após o último período pago. No cartão, o período é ancorado na data de débito da fatura. Cancelar a recorrência mantém o período já pago.
- Uma assinatura recorrente ativa impede criar outra cobrança concorrente. Para trocar de plano, cancele a renovação e aguarde terminar o período pago antes de iniciar outra assinatura no cartão.
- A tela verifica a confirmação salva pelo webhook a cada 30 segundos por até dez minutos, enquanto está visível e há cobrança pendente. `Atualizar status` consulta também o provedor. Se a criação tiver resultado incerto (timeout), a ordem fica em confirmação e não gera outra assinatura automaticamente. A conciliação procura a referência no provedor. Se nenhuma ordem for encontrada, um operador deve confirmar no Mercado Pago que a criação não ocorreu antes de liberar nova tentativa; não marque como rejeitada por suposição.
- O sistema não envia mensagens/e-mails de renovação nesta etapa. O assinante acompanha validade e situação em Minha assinatura.

## Verificação

```text
python tests/sistema/billing_integration.py
node --test tests/sistema/billing.dom.test.mjs
node --test tests/sistema/dom.test.mjs
```

Os testes de integração criam banco MySQL e arquivos de execução separados em `qa/test-runtime`. Usam usuários fictícios, configuração de bloqueio e respostas sintéticas do provedor; não criam cobrança no Mercado Pago. Cobrem autorização, CSRF, validade, revogação, limite de uso, idempotência, isolamento de contas, valores, assinaturas, estorno, assinatura de webhook e falhas de criação. Os testes DOM cobrem planos, condições, indisponibilidade sem credenciais, formulários de token e permissões.

## Referências oficiais consultadas

- [Assinaturas pendentes e checkout hospedado](https://www.mercadopago.com.br/developers/pt/docs/subscriptions/integration-configuration/subscription-no-associated-plan/pending-payments)
- [Pix com Payments API](https://www.mercadopago.com.br/developers/pt/docs/checkout-api-payments/integration-configuration/integrate-pix)
- [Webhooks de assinaturas](https://www.mercadopago.com.br/developers/pt/docs/subscriptions/additional-content/your-integrations/notifications/webhooks)
- [Faturas recorrentes](https://www.mercadopago.com.br/developers/pt/reference/online-payments/subscriptions/get-authorized-payment/get)

O adaptador usa a Payments API documentada para Pix e a API de Assinaturas para recorrência. O Mercado Pago também oferece a Orders API; migrar para ela exige adaptar contratos e notificações e não faz parte desta versão.
