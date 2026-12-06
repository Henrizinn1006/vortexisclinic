<?php
declare(strict_types=1);
// Copie para clinic.php FORA de public_html. Não versione credenciais.
return [
    'environment' => 'production',
    'origin' => 'https://DOMINIO-A-CONFIRMAR',
    'base_path' => '', // '/subpasta' somente se o site estiver em subdiretório.
    'registration_enabled' => false,
    'db' => ['host' => '127.0.0.1', 'port' => 3306, 'name' => '', 'user' => '', 'password' => ''],
    'timezone' => 'America/Sao_Paulo',
    // Chaves base64 de 32 bytes, geradas por scripts/configure.php.
    'active_key' => 'k1',
    'keys' => ['k1' => ''],
    'audit_key' => '',
    'rate_limit_key' => '',
    'storage' => __DIR__ . '/../var/clinic',
    'idle_minutes' => 30,
    'session_hours' => 8,
    // Retenção sem expurgo automático: avaliação profissional/jurídica obrigatória.
    'retention_policy' => 'Sem expurgo automático. Prazos e bloqueios de guarda devem ser validados pelo responsável.',
];
