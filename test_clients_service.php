<?php
/**
 * Тестовый вызов Clients.get для управляющего аккаунта (MCC).
 *
 * Цель:
 *  - понять, может ли API перечислять клиентов без AgencyClients
 *  - либо показывает только информацию по текущему/указанному Client-Login
 *
 * Usage:
 *  - CLI: php test_clients_service.php
 *  - HTML: test_clients_service.php
 *
 * Опционально:
 *  - env YANDEX_DIRECT_CLIENT_LOGIN — подставить заголовок Client-Login.
 *  - Веб: ?no_client_login=1 — принудительно без Client-Login (даже если в config задан client_login).
 */

$isCli = PHP_SAPI === 'cli';

$config = require __DIR__ . '/config.php';
$token  = $config['yandex_direct']['token'] ?? null;
$configClientLogin = $config['yandex_direct']['client_login'] ?? null;

// Опционально: тестировать другим токеном (например, токен именно MCC/управляющего).
// Можно задать env:
//   YANDEX_DIRECT_MCC_TOKEN="..."
//   или YANDEX_DIRECT_MAIN_TOKEN="..."
$tokenOverride = getenv('YANDEX_DIRECT_MCC_TOKEN') ?: getenv('YANDEX_DIRECT_MAIN_TOKEN') ?: null;
if ($tokenOverride) {
    $token = $tokenOverride;
}

if (!$token) {
    $msg = "Токен не найден в config.php (yandex_direct.token).";
    if ($isCli) {
        fwrite(STDERR, $msg . PHP_EOL);
        exit(1);
    }
    die($msg);
}

$endpoint = 'https://api.direct.yandex.com/json/v5/clients';

$clientLoginOverride = getenv('YANDEX_DIRECT_CLIENT_LOGIN') ?: $configClientLogin;
if (!$isCli && isset($_GET['no_client_login']) && (string)$_GET['no_client_login'] === '1') {
    $clientLoginOverride = null;
}

$requestBody = [
    'method' => 'get',
    'params' => [
        // FieldNames обязателен для Clients.get.
        // Пытаемся взять минимально-популярные поля, по которым удобно проверить результат.
        'FieldNames' => ['ClientId', 'Login', 'Type', 'Subtype', 'ManagedLogins', 'Grants', 'Restrictions'],
    ],
];

function callDirect(string $endpoint, string $token, array $body, ?string $clientLogin = null): array
{
    $headers = [
        'Authorization: Bearer ' . $token,
        'Content-Type: application/json; charset=utf-8',
        'Accept-Language: ru',
    ];
    if ($clientLogin) {
        $headers[] = 'Client-Login: ' . $clientLogin;
    }

    $ch = curl_init();
    curl_setopt_array($ch, [
        CURLOPT_URL            => $endpoint,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_POSTFIELDS     => json_encode($body, JSON_UNESCAPED_UNICODE),
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_CONNECTTIMEOUT => 20,
        CURLOPT_TIMEOUT        => 60,
    ]);

    $t0        = microtime(true);
    $response  = curl_exec($ch);
    $ms        = round((microtime(true) - $t0) * 1000, 2);
    $httpCode  = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr   = curl_error($ch);
    curl_close($ch);

    if ($curlErr) {
        return ['__curl_error' => $curlErr, '__http' => $httpCode, '__ms' => $ms, '__raw' => $response];
    }

    $decoded = json_decode($response, true);
    if (json_last_error() !== JSON_ERROR_NONE) {
        return [
            '__json_error' => json_last_error_msg(),
            '__http' => $httpCode,
            '__ms' => $ms,
            '__raw' => $response,
        ];
    }

    $decoded['__http'] = $httpCode;
    $decoded['__ms'] = $ms;
    return $decoded;
}

$result = callDirect($endpoint, $token, $requestBody, $clientLoginOverride);

$pretty = function ($v): string {
    $json = json_encode($v, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    return $json === false ? print_r($v, true) : $json;
};

if ($isCli) {
    echo "Clients.get\n";
    echo "Endpoint: {$endpoint}\n";
    echo "Client-Login header: " . ($clientLoginOverride ?: '—') . "\n";
    echo "HTTP: " . ($result['__http'] ?? 'n/a') . " | time: " . ($result['__ms'] ?? 'n/a') . "ms\n\n";

    echo "Request:\n" . $pretty($requestBody) . "\n\n";
    echo "Raw response:\n" . $pretty($result) . "\n";
    exit;
}

header('Content-Type: text/html; charset=utf-8');
?>
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Clients.get — тест</title>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css">
    <style>
        pre { white-space: pre-wrap; word-break: break-word; background:#f8f9fa; border:1px solid #dee2e6; border-radius:6px; padding:1rem; font-size:0.8rem; }
        .mono { font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, "Liberation Mono", "Courier New", monospace; }
    </style>
</head>
<body class="p-3">
<div class="container-fluid">
    <h4 class="mb-3">Clients.get — тест</h4>

    <p class="small mb-2">
        <a href="?no_client_login=1" class="btn btn-sm btn-primary">Без Client-Login</a>
        <a href="?" class="btn btn-sm btn-outline-secondary">С client_login из config</a>
    </p>

    <div class="alert alert-info">
        <div><strong>Endpoint:</strong> <span class="mono"><?= htmlspecialchars($endpoint, ENT_QUOTES, 'UTF-8') ?></span></div>
        <div><strong>Client-Login header:</strong> <span class="mono"><?= htmlspecialchars($clientLoginOverride ?: '—', ENT_QUOTES, 'UTF-8') ?></span></div>
        <div><strong>HTTP:</strong> <span class="mono"><?= htmlspecialchars((string)($result['__http'] ?? 'n/a'), ENT_QUOTES, 'UTF-8') ?></span> |
            <strong>time:</strong> <span class="mono"><?= htmlspecialchars((string)($result['__ms'] ?? 'n/a'), ENT_QUOTES, 'UTF-8') ?>ms</span></div>
    </div>

    <?php if (isset($result['error'])): ?>
        <div class="alert alert-danger">
            <strong>API error:</strong>
            <pre class="mono"><?= htmlspecialchars($pretty($result['error']), ENT_QUOTES, 'UTF-8') ?></pre>
        </div>
    <?php endif; ?>

    <div class="row g-3">
        <div class="col-md-6">
            <h6>Request</h6>
            <pre class="mono"><?= htmlspecialchars($pretty($requestBody), ENT_QUOTES, 'UTF-8') ?></pre>
        </div>
        <div class="col-md-6">
            <h6>Raw response</h6>
            <pre class="mono"><?= htmlspecialchars($pretty($result), ENT_QUOTES, 'UTF-8') ?></pre>
        </div>
    </div>
</div>
</body>
</html>

