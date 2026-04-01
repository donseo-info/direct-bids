<?php
/**
 * Сценарий: токен управляющего (MCC / агентство) → список подопечных → чтение ставок по клиенту.
 *
 * Важно про «все управляющие аккаунты»:
 * - Отдельного метода API «перечислить все MCC/управляющие аккаунты в системе» нет.
 * - Один OAuth-токен всегда привязан к конкретному пользователю-контексту.
 * - Clients.get — кто вы по типу аккаунта и (для MCC) поле ManagedLogins со списком подчинённых логинов.
 * - AgencyClients.get — список клиентов агентства (только токен представителя агентства; без заголовка Client-Login).
 *   Док: https://yandex.ru/dev/direct/doc/ref-v5/agencyclients/ru/agencyclients/get.html
 *
 * Запуск (CLI):
 *   YANDEX_DIRECT_CLIENT_LOGIN="логин_клиента" php test_manager_client_flow.php [keywordId]
 *
 * Переменные окружения:
 *   YANDEX_DIRECT_TOKEN          — базовый токен (или из config.php)
 *   YANDEX_DIRECT_MCC_TOKEN      — опционально: токен именно управляющего/MCC
 *   YANDEX_DIRECT_CLIENT_LOGIN   — логин подопечного клиента (обязателен для шага 3)
 *
 * Шаг 3 только читает ставки (KeywordBids.get), без изменений в аккаунте.
 */

$isCli = PHP_SAPI === 'cli';

$config = require __DIR__ . '/config.php';
$token  = $config['yandex_direct']['token'] ?? null;
$mccToken = getenv('YANDEX_DIRECT_MCC_TOKEN') ?: getenv('YANDEX_DIRECT_MAIN_TOKEN') ?: null;
if ($mccToken) {
    $token = $mccToken;
}

$clientLogin = getenv('YANDEX_DIRECT_CLIENT_LOGIN') ?: ($config['yandex_direct']['client_login'] ?? null);

if ($isCli) {
    $keywordId = (int)($argv[1] ?? 0);
} else {
    $keywordId = (int)($_GET['keyword_id'] ?? $_GET['id'] ?? 0);
}

if (!$token) {
    $msg = 'Токен не найден: задайте yandex_direct.token в config или YANDEX_DIRECT_MCC_TOKEN.';
    if ($isCli) {
        fwrite(STDERR, $msg . PHP_EOL);
        exit(1);
    }
    die($msg);
}

function callJson(string $url, string $token, array $body, ?string $clientLogin = null): array
{
    $headers = [
        'Authorization: Bearer ' . $token,
        'Content-Type: application/json; charset=utf-8',
        'Accept-Language: ru',
    ];
    if ($clientLogin !== null && $clientLogin !== '') {
        $headers[] = 'Client-Login: ' . $clientLogin;
    }

    $ch = curl_init();
    curl_setopt_array($ch, [
        CURLOPT_URL            => $url,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_POSTFIELDS     => json_encode($body, JSON_UNESCAPED_UNICODE),
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_CONNECTTIMEOUT => 20,
        CURLOPT_TIMEOUT        => 90,
    ]);

    $t0       = microtime(true);
    $response = curl_exec($ch);
    $ms       = round((microtime(true) - $t0) * 1000, 2);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr  = curl_error($ch);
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

function pretty($v): string
{
    $j = json_encode($v, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    return $j === false ? print_r($v, true) : $j;
}

// ─── Шаг 1: Clients.get (без Client-Login — контекст владельца токена) ─────────
$clientsUrl = 'https://api.direct.yandex.com/json/v5/clients';
$clientsBody = [
    'method' => 'get',
    'params' => [
        'FieldNames' => [
            'ClientId', 'Login', 'Type', 'Subtype', 'ManagedLogins', 'Grants', 'Restrictions',
        ],
    ],
];
$step1 = callJson($clientsUrl, $token, $clientsBody, null);

// ─── Шаг 2: AgencyClients.get (только агентский токен; Client-Login не передаём) ─
$agencyUrl = 'https://api.direct.yandex.com/json/v5/agencyclients';
$agencyBody = [
    'method' => 'get',
    'params' => [
        'SelectionCriteria' => new stdClass(),
        'FieldNames'        => ['Login', 'ClientId', 'Type', 'Archived'],
        'Page'              => ['Limit' => 100, 'Offset' => 0],
    ],
];
$step2 = callJson($agencyUrl, $token, $agencyBody, null);

// ─── Шаг 3: KeywordBids.get по подопечному логину ─────────────────────────────
$step3 = null;
if ($keywordId > 0 && $clientLogin) {
    $bidsUrl = 'https://api.direct.yandex.com/json/v5/keywordbids';
    $bidsBody = [
        'method' => 'get',
        'params' => [
            'SelectionCriteria' => ['KeywordIds' => [$keywordId]],
            'FieldNames'        => ['KeywordId', 'AdGroupId', 'CampaignId', 'ServingStatus', 'StrategyPriority'],
            'SearchFieldNames'  => ['Bid', 'AutotargetingSearchBidIsAuto', 'AuctionBids'],
            'NetworkFieldNames' => ['Bid', 'Coverage'],
        ],
    ];
    $step3 = callJson($bidsUrl, $token, $bidsBody, $clientLogin);
} elseif ($keywordId > 0 && !$clientLogin) {
    $step3 = [
        'skipped' => true,
        'reason'  => 'Задайте YANDEX_DIRECT_CLIENT_LOGIN для запроса ставок от имени клиента.',
    ];
}

if ($isCli) {
    echo "=== Тест: управляющий аккаунт → клиент → ставки ===\n\n";
    echo "Токен: " . ($mccToken ? 'YANDEX_DIRECT_MCC_TOKEN' : 'config / YANDEX_DIRECT_TOKEN') . "\n";
    echo "Client-Login (для шага 3): " . ($clientLogin ?: '—') . "\n";
    echo "KeywordId: " . ($keywordId > 0 ? (string)$keywordId : '— (не задан)') . "\n\n";

    echo "--- Шаг 1: Clients.get (контекст токена) ---\n";
    echo pretty($step1) . "\n\n";

    echo "--- Шаг 2: AgencyClients.get (клиенты агентства; если не агентство — ожидается ошибка прав) ---\n";
    echo pretty($step2) . "\n\n";

    echo "--- Шаг 3: KeywordBids.get (токен MCC + Client-Login = клиент) ---\n";
    echo pretty($step3) . "\n";

    exit(0);
}

header('Content-Type: text/html; charset=utf-8');
?>
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Тест MCC → клиент → ставки</title>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css">
    <style>
        pre { white-space: pre-wrap; word-break: break-word; background:#f8f9fa; border:1px solid #dee2e6; border-radius:6px; padding:1rem; font-size:0.75rem; max-height: 420px; overflow:auto; }
        .mono { font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace; }
    </style>
</head>
<body class="p-3">
<div class="container-fluid">
    <h4 class="mb-2">Тест: управляющий → клиент → KeywordBids.get</h4>
    <p class="text-muted small">
        Добавьте в URL <code>?keyword_id=...</code> и задайте <code>YANDEX_DIRECT_CLIENT_LOGIN</code>.
        Отдельного API «список всех управляющих аккаунтов» нет — только контекст вашего токена (Clients.get) и
        <a href="https://yandex.ru/dev/direct/doc/ref-v5/agencyclients/ru/agencyclients/get.html" target="_blank" rel="noopener">AgencyClients</a> для агентств.
    </p>

    <div class="alert alert-info small">
        <strong>Client-Login:</strong> <span class="mono"><?= htmlspecialchars($clientLogin ?: '—', ENT_QUOTES, 'UTF-8') ?></span>
        &nbsp;|&nbsp; <strong>KeywordId:</strong> <span class="mono"><?= $keywordId > 0 ? (int)$keywordId : '—' ?></span>
    </div>

    <h6>Шаг 1 — Clients.get</h6>
    <pre class="mono"><?= htmlspecialchars(pretty($step1), ENT_QUOTES, 'UTF-8') ?></pre>

    <h6 class="mt-3">Шаг 2 — AgencyClients.get</h6>
    <pre class="mono"><?= htmlspecialchars(pretty($step2), ENT_QUOTES, 'UTF-8') ?></pre>

    <h6 class="mt-3">Шаг 3 — KeywordBids.get</h6>
    <pre class="mono"><?= htmlspecialchars(pretty($step3), ENT_QUOTES, 'UTF-8') ?></pre>
</div>
</body>
</html>
