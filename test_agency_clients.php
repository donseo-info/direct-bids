<?php
/**
 * Тестовое получение списка клиентских аккаунтов агентства через AgencyClients.get.
 *
 * Использование:
 *  - Открыть в браузере: test_agency_clients.php
 *  - CLI: php test_agency_clients.php
 *
 * Важно:
 *  - Для AgencyClients НЕ нужно передавать Client-Login (см. описание сервиса).
 *  - Токен в config должен быть выдан агентскому представителю (агентский кабинет).
 */

$isCli = PHP_SAPI === 'cli';

$config = require __DIR__ . '/config.php';
$token  = $config['yandex_direct']['token'] ?? null;

// Опционально: отдельный токен именно агентского представителя
// (обычно нужен, чтобы AgencyClients.get отрабатывал без "Нет прав").
// Можно задать в окружении:
//   YANDEX_DIRECT_AGENCY_TOKEN="..."
// и/или переключить в URL параметром ?token_mode=agency
$agencyToken = getenv('YANDEX_DIRECT_AGENCY_TOKEN') ?: null;
$tokenMode = (string)($_GET['token_mode'] ?? 'default');
if ($tokenMode === 'agency' && $agencyToken) {
    $token = $agencyToken;
}

if (!$token) {
    $msg = "Токен не найден в config.php (yandex_direct.token).";
    if ($isCli) {
        fwrite(STDERR, $msg . PHP_EOL);
        exit(1);
    }
    die($msg);
}

$endpoint = 'https://api.direct.yandex.com/json/v5/agencyclients';

$limit  = (int)($_GET['limit'] ?? ($_SERVER['argv'][1] ?? 1000));
$offset = (int)($_GET['offset'] ?? ($_SERVER['argv'][2] ?? 0));
if ($limit <= 0) $limit = 1000;
if ($offset < 0) $offset = 0;

// Запрос делаем "минимальный", чтобы не ошибиться с FieldNames.
// Если API потребует FieldNames — в следующем шаге подберём точный набор по ответу/ошибке.
$requestBody = [
    'method' => 'get',
    'params' => [
        'SelectionCriteria' => [
            // В документации обычно встречаются limit/offset, но точные ключи могут отличаться.
            // Поэтому оставляем блок пустым и даём шанс API вернуть дефолтные значения.
            // Если понадобятся — подставим после первого успешного вызова.
        ],
        // 'FieldNames' => ['ClientLogin', 'ClientId'], // намеренно не задаём
    ],
];

// Заметка: limit/offset оставлены на следующий шаг.
// После первого успешного ответа мы точно подберём правильные поля для получения "всех" клиентов.

function callAgencyClients(string $endpoint, string $token, array $body): array
{
    $ch = curl_init();
    curl_setopt_array($ch, [
        CURLOPT_URL            => $endpoint,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_HTTPHEADER     => [
            'Authorization: Bearer ' . $token,
            'Content-Type: application/json; charset=utf-8',
            'Accept-Language: ru',
        ],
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

$result = callAgencyClients($endpoint, $token, $requestBody);

$pretty = function ($v): string {
    $json = json_encode($v, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    return $json === false ? print_r($v, true) : $json;
};

// Пытаемся извлечь список клиентов из наиболее вероятных ключей.
$rawResult = $result['result'] ?? null;
$possibleLists = [];
if (is_array($rawResult)) {
    foreach (['Clients', 'AgencyClients', 'Items', 'ClientsList', 'Advertisers', 'Organizations'] as $k) {
        if (isset($rawResult[$k]) && is_array($rawResult[$k])) {
            $possibleLists[] = $rawResult[$k];
        }
    }

    // fallback: если в result лежит массив объектов без явного ключа
    // (например: result => [ {..}, {..} ])
    if (empty($possibleLists) && array_is_list($rawResult)) {
        $possibleLists[] = $rawResult;
    }
}

$clients = $possibleLists[0] ?? null;

function mapClientRow(array $c): array
{
    return [
        'login' => $c['ClientLogin'] ?? $c['Login'] ?? $c['ChiefRepresentativeLogin'] ?? null,
        'id'    => $c['ClientId'] ?? $c['Id'] ?? null,
        'name'  => $c['OrganizationName'] ?? $c['Name'] ?? null,
        'raw'   => $c, // для дебага
    ];
}

if ($isCli) {
    echo "AgencyClients.get\n";
    echo "Endpoint: {$endpoint}\n";
    echo "HTTP: " . ($result['__http'] ?? 'n/a') . " | time: " . ($result['__ms'] ?? 'n/a') . "ms\n";
    if (isset($result['error'])) {
        echo "API error: " . json_encode($result['error'], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . PHP_EOL;
    }

    echo "\nRequest:\n";
    echo $pretty($requestBody) . "\n\n";

    echo "Raw response:\n";
    echo $pretty($result) . "\n\n";

    if (is_array($clients)) {
        echo "Parsed clients (best-effort):\n";
        $i = 0;
        foreach ($clients as $c) {
            $row = mapClientRow((array)$c);
            $i++;
            echo "- {$i}. login=" . ($row['login'] ?? '—') . " id=" . ($row['id'] ?? '—') . "\n";
            if ($i >= 50) {
                echo "(truncated, >50)\n";
                break;
            }
        }
    }

    exit;
}

// HTML-вывод
header('Content-Type: text/html; charset=utf-8');
?>
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>AgencyClients.get — тест</title>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css">
    <style>
        pre { white-space: pre-wrap; word-break: break-word; background:#f8f9fa; border:1px solid #dee2e6; border-radius:6px; padding:1rem; font-size:0.8rem; }
        .mono { font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, "Liberation Mono", "Courier New", monospace; }
    </style>
</head>
<body class="p-3">
<div class="container-fluid">
    <h4 class="mb-3">AgencyClients.get — тест</h4>

    <div class="alert alert-info">
        <div><strong>Endpoint:</strong> <span class="mono"><?= htmlspecialchars($endpoint, ENT_QUOTES, 'UTF-8') ?></span></div>
        <div><strong>HTTP:</strong> <span class="mono"><?= htmlspecialchars((string)($result['__http'] ?? 'n/a'), ENT_QUOTES, 'UTF-8') ?></span> | 
            <strong>time:</strong> <span class="mono"><?= htmlspecialchars((string)($result['__ms'] ?? 'n/a'), ENT_QUOTES, 'UTF-8') ?>ms</span></div>
    </div>

    <?php if (isset($result['error'])): ?>
        <div class="alert alert-danger">
            <div><strong>API error:</strong></div>
            <pre class="mono"><?= htmlspecialchars(json_encode($result['error'], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), ENT_QUOTES, 'UTF-8') ?></pre>
        </div>
    <?php endif; ?>

    <?php if (isset($result['__curl_error']) || isset($result['__json_error'])): ?>
        <div class="alert alert-danger">
            <div><strong>Transport/JSON error:</strong></div>
            <pre class="mono"><?= htmlspecialchars($pretty($result), ENT_QUOTES, 'UTF-8') ?></pre>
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

    <hr>

    <h6>Parsed clients (best-effort, может быть неточно)</h6>
    <?php if (is_array($clients)): ?>
        <ul>
            <?php foreach (array_slice($clients, 0, 50) as $c): ?>
                <?php $row = mapClientRow((array)$c); ?>
                <li>
                    <span class="mono"><?= htmlspecialchars((string)($row['login'] ?? '—'), ENT_QUOTES, 'UTF-8') ?></span>
                    &nbsp; id:
                    <span class="mono"><?= htmlspecialchars((string)($row['id'] ?? '—'), ENT_QUOTES, 'UTF-8') ?></span>
                </li>
            <?php endforeach; ?>
        </ul>
        <?php if (count($clients) > 50): ?>
            <div class="text-muted small">Показано первых 50 из <?= htmlspecialchars((string)count($clients), ENT_QUOTES, 'UTF-8') ?>.</div>
        <?php endif; ?>
    <?php else: ?>
        <div class="text-muted">Не удалось распарсить список клиентов — см. Raw response.</div>
    <?php endif; ?>
</div>
</body>
</html>

