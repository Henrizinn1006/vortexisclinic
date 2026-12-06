<?php
declare(strict_types=1);

use function VortexisClinic\configured;
use function VortexisClinic\rateLimit;
use function VortexisClinic\sendMessage;
use function VortexisClinic\validate;

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex, nofollow');

function respond(int $code, array $payload): never
{
    http_response_code($code);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    exit;
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if (!in_array($method, ['GET', 'POST'], true)) {
    header('Allow: GET, POST');
    respond(405, ['ok' => false, 'message' => 'Método não permitido.']);
}

try {
    require dirname(__DIR__, 2) . '/server/contact-service.php';
    $configPath = dirname(__DIR__, 2) . '/config/contact.php';
    $config = is_file($configPath) ? require $configPath : [];
    if (!is_array($config)) throw new RuntimeException('invalid-config');

    session_name('vc_contact');
    session_start([
        'use_strict_mode' => true, 'use_only_cookies' => true,
        'cookie_httponly' => true, 'cookie_samesite' => 'Strict',
        'cookie_secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    ]);
    if (empty($_SESSION['csrf']) || time() - ($_SESSION['created_at'] ?? 0) > 3600) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
        $_SESSION['created_at'] = time();
    }
    if ($method === 'GET') {
        respond(200, ['available' => configured($config), 'csrf' => $_SESSION['csrf']]);
    }

    if ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 20000) respond(413, ['ok' => false, 'message' => 'A mensagem é muito longa.']);
    if (!str_starts_with(strtolower($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json')) respond(415, ['ok' => false, 'message' => 'Formato de mensagem inválido.']);
    $raw = file_get_contents('php://input', false, null, 0, 20001);
    if ($raw === false || strlen($raw) > 20000) respond(413, ['ok' => false, 'message' => 'A mensagem é muito longa.']);
    try { $input = json_decode($raw, true, 32, JSON_THROW_ON_ERROR); }
    catch (JsonException) { respond(400, ['ok' => false, 'message' => 'Não foi possível ler a mensagem.']); }
    if (!is_array($input) || array_is_list($input)) respond(400, ['ok' => false, 'message' => 'Formato de mensagem inválido.']);
    if (!is_string($input['csrf'] ?? null) || !hash_equals($_SESSION['csrf'], $input['csrf'])) {
        respond(403, ['ok' => false, 'message' => 'Sua sessão expirou. Tente enviar novamente.']);
    }
    if (!configured($config)) respond(503, ['ok' => false, 'message' => 'O canal de envio ainda não está disponível. Sua mensagem não foi enviada.']);
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    if (!in_array($origin, $config['allowed_origins'], true)) respond(403, ['ok' => false, 'message' => 'Origem não autorizada. Reabra o site para continuar.']);

    if (!rateLimit($config, $_SERVER['REMOTE_ADDR'] ?? 'unknown')) {
        header('Retry-After: 3600');
        respond(429, ['ok' => false, 'message' => 'Limite temporário de tentativas atingido. Tente novamente em uma hora.']);
    }
    if (!empty($input['website'])) respond(422, ['ok' => false, 'message' => 'Não foi possível validar o formulário.']);
    [$data, $errors] = validate($input);
    if ($errors) respond(422, ['ok' => false, 'message' => 'Revise os campos indicados.', 'errors' => $errors]);

    sendMessage($config, $data);
    // SMTP aceitou a mensagem. Nunca retornamos sucesso em modo não configurado.
    unset($_SESSION['csrf']);
    respond(200, ['ok' => true]);
} catch (Throwable $error) {
    // Não registre mensagem, e-mail, telefone, senha ou erro SMTP detalhado.
    error_log('Vortexis Clinic: falha interna no canal de contato.');
    respond(503, ['ok' => false, 'message' => 'Não foi possível confirmar o envio. Seu texto foi preservado; tente novamente mais tarde.']);
}
