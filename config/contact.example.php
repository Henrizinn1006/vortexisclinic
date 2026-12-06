<?php
declare(strict_types=1);

// Copie para contact.php, FORA de public_html. Nunca publique credenciais.
return [
    'enabled' => false,
    // Origem completa, sem barra final. Ex.: https://seu-dominio-confirmado
    'allowed_origins' => [],
    'recipient' => '',
    'from_email' => '', // Caixa postal autenticada no domínio, não o e-mail do visitante.
    'from_name' => 'Vortexis Clinic',
    'smtp' => [
        'host' => '', // Consulte os dados exatos no seu hPanel.
        'port' => 465,
        'encryption' => 'ssl', // ssl (465) ou tls (587), conforme o provedor.
        'username' => '',
        'password' => '',
    ],
    // Gere um segredo aleatório: php -r "echo bin2hex(random_bytes(32));"
    'rate_limit_secret' => '',
    // Apenas contadores antiabuso; nenhuma mensagem é gravada aqui.
    'rate_limit_directory' => __DIR__ . '/../var',
    'max_attempts_per_hour' => 5,
];
