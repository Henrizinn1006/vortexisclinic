<?php
declare(strict_types=1);
// Copie para billing.php nesta pasta privada. Nunca coloque credenciais em public_html.
return [
    // Ative após configurar e homologar. Sem ativação, a interface informa modo de preparação.
    'enforce_access' => false,
    'payments_enabled' => false,
    'monthly_cents' => 4500,
    'annual_cents' => 40000,
    'access_token' => '',
    'webhook_secret' => '',
    'collector_id' => '', // ID da conta vendedora Mercado Pago.
    'live_mode' => false, // true somente com credenciais de produção e homologação concluída.
    'public_url' => '', // Ex.: https://clinic.exemplo.com (inclua subpasta, sem barra final).
    // Planos personalizados ("Monte seu plano"): provedor de pagamento das assinaturas combinadas.
    // 'mercadopago' usa as credenciais acima (Checkout Pro) e o webhook /api/plans-webhook.php?provider=mercadopago.
    // 'sandbox' é o provedor de TESTES e só funciona com environment=development. 'none' desliga o checkout.
    'plans_provider' => 'none',
    'plans_sandbox_secret' => '', // Somente desenvolvimento: 32+ caracteres aleatórios.
];
