<?php
declare(strict_types=1);

namespace VortexisClinic;

function configured(array $config): bool
{
    $smtp = $config['smtp'] ?? [];
    return ($config['enabled'] ?? false) === true
        && !empty($config['allowed_origins'])
        && filter_var($config['recipient'] ?? '', FILTER_VALIDATE_EMAIL)
        && filter_var($config['from_email'] ?? '', FILTER_VALIDATE_EMAIL)
        && !empty($smtp['host']) && !empty($smtp['username']) && !empty($smtp['password'])
        && in_array($smtp['encryption'] ?? '', ['ssl', 'tls'], true)
        && (int) ($smtp['port'] ?? 0) > 0
        && strlen($config['rate_limit_secret'] ?? '') >= 32;
}

function validate(array $input): array
{
    $data = [];
    $errors = [];
    foreach (['name', 'email', 'phone', 'profession', 'message'] as $key) {
        $data[$key] = is_string($input[$key] ?? null) ? trim($input[$key]) : '';
    }
    $length = static fn(string $value): int => preg_match_all('/./us', $value);
    if ($length($data['name']) < 2 || $length($data['name']) > 100 || preg_match('/[\x00-\x1F\x7F]/u', $data['name'])) {
        $errors['name'] = 'Informe seu nome, com 2 a 100 caracteres.';
    }
    $salesForm = array_key_exists('profession', $input);
    if ((!$salesForm || $data['email'] !== '') && (strlen($data['email']) > 254 || !filter_var($data['email'], FILTER_VALIDATE_EMAIL))) {
        $errors['email'] = 'Informe um e-mail válido.';
    }
    $digits = preg_replace('/\D/', '', $data['phone']);
    if ($salesForm && $data['phone'] === '') $errors['phone'] = 'Informe seu WhatsApp com DDD.';
    if ($salesForm && !in_array($data['profession'], ['Dentista', 'Terapeuta', 'Esteticista', 'Massagista', 'Clínica', 'Outra área', 'Psicologia e terapias', 'Fisioterapia', 'Fonoaudiologia', 'Terapia ocupacional', 'Nutrição', 'Estética', 'Medicina', 'Odontologia', 'Gestão de clínicas', 'Massoterapia'], true)) {
        $errors['profession'] = 'Selecione sua profissão ou área.';
    }
    if ($data['phone'] !== '' && (!preg_match('/^[+()\d\s.-]+$/D', $data['phone']) || strlen($digits) < 10 || strlen($digits) > 15 || strlen($data['phone']) > 25 || preg_match('/[\r\n]/', $data['phone']))) {
        $errors['phone'] = 'Informe um telefone com DDD ou deixe o campo vazio.';
    }
    if ($length($data['message']) < 10 || $length($data['message']) > 3000 || str_contains($data['message'], "\0")) {
        $errors['message'] = 'Escreva uma mensagem com 10 a 3.000 caracteres.';
    }
    return [$data, $errors];
}

/** Contador por IP com trava de arquivo. Não armazena IPs, nomes ou mensagens. */
function rateLimit(array $config, string $ip): bool
{
    $directory = $config['rate_limit_directory'] ?? dirname(__DIR__) . '/var';
    if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
        throw new \RuntimeException('rate-limit-directory');
    }
    $handle = fopen($directory . '/contact-rate.json', 'c+');
    if ($handle === false) throw new \RuntimeException('rate-limit-file');
    try {
        if (!flock($handle, LOCK_EX)) throw new \RuntimeException('rate-limit-lock');
        $raw = stream_get_contents($handle);
        $entries = $raw ? json_decode($raw, true, 512, JSON_THROW_ON_ERROR) : [];
        $now = time();
        $entries = array_filter($entries, static fn($entry) => ($entry['expires'] ?? 0) > $now);
        $key = hash_hmac('sha256', $ip, $config['rate_limit_secret']);
        $entry = $entries[$key] ?? ['attempts' => 0, 'expires' => $now + 3600];
        $limit = max(1, min(20, (int) ($config['max_attempts_per_hour'] ?? 5)));
        $allowed = $entry['attempts'] < $limit && (isset($entries[$key]) || count($entries) < 5000);
        if ($allowed) { $entry['attempts']++; $entries[$key] = $entry; }
        rewind($handle);
        if (!ftruncate($handle, 0) || fwrite($handle, json_encode($entries, JSON_THROW_ON_ERROR)) === false || !fflush($handle)) {
            throw new \RuntimeException('rate-limit-write');
        }
        return $allowed;
    } finally {
        flock($handle, LOCK_UN);
        fclose($handle);
    }
}

function sendMessage(array $config, array $data): void
{
    require_once __DIR__ . '/vendor/phpmailer/src/Exception.php';
    require_once __DIR__ . '/vendor/phpmailer/src/PHPMailer.php';
    require_once __DIR__ . '/vendor/phpmailer/src/SMTP.php';
    $mail = new \PHPMailer\PHPMailer\PHPMailer(true);
    $mail->isSMTP();
    $mail->Host = $config['smtp']['host'];
    $mail->Port = (int) $config['smtp']['port'];
    $mail->SMTPAuth = true;
    $mail->Username = $config['smtp']['username'];
    $mail->Password = $config['smtp']['password'];
    $mail->SMTPSecure = $config['smtp']['encryption'];
    $mail->Timeout = 15;
    $mail->SMTPDebug = 0;
    $mail->CharSet = 'UTF-8';
    $mail->setFrom($config['from_email'], $config['from_name'] ?? 'Vortexis Clinic');
    $mail->addAddress($config['recipient']);
    if ($data['email'] !== '') $mail->addReplyTo($data['email'], $data['name']);
    $mail->Subject = 'Contato pelo site — Vortexis Clinic';
    $mail->isHTML(false);
    $mail->Body = "Nome: {$data['name']}\nE-mail: {$data['email']}\nTelefone: "
        . ($data['phone'] ?: 'Não informado') . "\nProfissão: " . ($data['profession'] ?: 'Não informado') . "\n\nMensagem:\n{$data['message']}";
    if (!$mail->send()) throw new \RuntimeException('smtp-send');
}
