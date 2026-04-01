<?php
/**
 * Тестовый файл: сравнение двух форматов KeywordBids.get
 *
 * Запуск: php test_auction_bids.php [keywordId]
 * Или откройте в браузере: test_auction_bids.php?id=56632034453
 *
 * Сравниваем:
 *   ВАРИАНТ A — наш текущий формат (SearchFieldNames)
 *   ВАРИАНТ B — формат из инструкции (FieldNames + AuctionBids: ["search"])
 */

$isCli = PHP_SAPI === 'cli';

// Получаем KeywordId
if ($isCli) {
    $keywordId = (int)($argv[1] ?? 56632034453);
} else {
    $keywordId = (int)($_GET['id'] ?? 56632034453);
    header('Content-Type: text/html; charset=utf-8');
}

$config = require __DIR__ . '/config.php';
$token  = $config['yandex_direct']['token'] ?? null;
$apiUrl = 'https://api.direct.yandex.com/json/v5/keywordbids';

if (!$token) {
    die("Токен не найден в config.php\n");
}

// ─────────────────────────────────────────────────────────────────────────────
// Утилиты
// ─────────────────────────────────────────────────────────────────────────────

function callApi(string $url, string $token, array $body): array
{
    $ch = curl_init();
    curl_setopt_array($ch, [
        CURLOPT_URL            => $url,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_HTTPHEADER     => [
            'Authorization: Bearer ' . $token,
            'Content-Type: application/json; charset=utf-8',
            'Accept-Language: ru',
        ],
        CURLOPT_POSTFIELDS     => json_encode($body, JSON_UNESCAPED_UNICODE),
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT        => 30,
    ]);
    $t0       = microtime(true);
    $response = curl_exec($ch);
    $ms       = round((microtime(true) - $t0) * 1000);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr  = curl_error($ch);
    curl_close($ch);

    if ($curlErr) {
        return ['__error' => "CURL: $curlErr", '__ms' => $ms, '__http' => $httpCode];
    }
    $decoded = json_decode($response, true);
    if (json_last_error() !== JSON_ERROR_NONE) {
        return ['__error' => 'JSON decode: ' . json_last_error_msg(), '__ms' => $ms, '__http' => $httpCode, '__raw' => substr($response, 0, 500)];
    }
    $decoded['__ms']   = $ms;
    $decoded['__http'] = $httpCode;
    return $decoded;
}

function rublesFromMicro(?int $v): ?float
{
    return $v !== null ? $v / 1_000_000 : null;
}

function fmt(?float $v): string
{
    return $v !== null ? number_format($v, 2, '.', ' ') . ' ₽' : '—';
}

// ─────────────────────────────────────────────────────────────────────────────
// ВАРИАНТ A — наш текущий формат
// ─────────────────────────────────────────────────────────────────────────────

$requestA = [
    'method' => 'get',
    'params' => [
        'SelectionCriteria' => ['KeywordIds' => [$keywordId]],
        'FieldNames'        => ['KeywordId', 'AdGroupId', 'CampaignId', 'ServingStatus', 'StrategyPriority'],
        'SearchFieldNames'  => ['Bid', 'AutotargetingSearchBidIsAuto', 'AuctionBids'],
        'NetworkFieldNames' => ['Bid', 'Coverage'],
    ],
];

// ─────────────────────────────────────────────────────────────────────────────
// ВАРИАНТ B — формат из инструкции
// ─────────────────────────────────────────────────────────────────────────────

$requestB = [
    'method' => 'get',
    'params' => [
        'SelectionCriteria' => ['KeywordIds' => [$keywordId]],
        'FieldNames'        => ['KeywordId', 'Bid', 'AuctionBids'],
        'AuctionBids'       => ['search'],
    ],
];

// ─────────────────────────────────────────────────────────────────────────────
// Выполняем оба запроса
// ─────────────────────────────────────────────────────────────────────────────

$resultA = callApi($apiUrl, $token, $requestA);
$resultB = callApi($apiUrl, $token, $requestB);

// ─────────────────────────────────────────────────────────────────────────────
// Парсинг AuctionBids из каждого ответа
// ─────────────────────────────────────────────────────────────────────────────

function extractAuctionBidsA(array $result): array
{
    // Наш формат: KeywordBids[0].Search.AuctionBids.AuctionBidItems
    $kb = $result['result']['KeywordBids'][0] ?? null;
    if (!$kb) return [];
    $items = $kb['Search']['AuctionBids']['AuctionBidItems'] ?? [];
    return array_map(fn($i) => [
        'traffic' => $i['TrafficVolume'] ?? null,
        'bid'     => rublesFromMicro($i['Bid']   ?? null),
        'price'   => rublesFromMicro($i['Price'] ?? null),
    ], $items);
}

function extractAuctionBidsB(array $result): array
{
    // Формат из инструкции: KeywordBids[0].AuctionBids.search (массив?)
    // или KeywordBids[0].AuctionBids (объект с ключом "search")
    $kb = $result['result']['KeywordBids'][0] ?? null;
    if (!$kb) return [];

    // Пробуем разные возможные структуры
    $raw = $kb['AuctionBids']['search'] ?? $kb['AuctionBids'] ?? [];
    if (!is_array($raw) || empty($raw)) return [];

    // Если это вложенный объект вида {"search": [...]}
    if (isset($raw[0])) {
        // Массив напрямую
        return array_map(fn($i) => [
            'traffic' => $i['TrafficVolume'] ?? null,
            'bid'     => rublesFromMicro($i['Bid']   ?? null),
            'price'   => rublesFromMicro($i['Price'] ?? null),
        ], $raw);
    }

    return [];
}

$auctionA = extractAuctionBidsA($resultA);
$auctionB = extractAuctionBidsB($resultB);

// Сортируем по убыванию трафика для наглядности
usort($auctionA, fn($a, $b) => ($b['traffic'] ?? 0) <=> ($a['traffic'] ?? 0));
usort($auctionB, fn($a, $b) => ($b['traffic'] ?? 0) <=> ($a['traffic'] ?? 0));

// ─────────────────────────────────────────────────────────────────────────────
// Вывод
// ─────────────────────────────────────────────────────────────────────────────

if ($isCli) {
    echo "=======================================================\n";
    echo "  KeywordBids.get — тест сравнения форматов\n";
    echo "  KeywordId: $keywordId\n";
    echo "=======================================================\n\n";

    // ── Запросы ──────────────────────────────────────────────
    echo "── ЗАПРОС A (текущий, SearchFieldNames) ──\n";
    echo json_encode($requestA, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n\n";

    echo "── ЗАПРОС B (инструкция, AuctionBids: [search]) ──\n";
    echo json_encode($requestB, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n\n";

    // ── Статус ───────────────────────────────────────────────
    echo "── HTTP / время ──\n";
    printf("  A: HTTP %d, %d ms\n", $resultA['__http'], $resultA['__ms']);
    printf("  B: HTTP %d, %d ms\n", $resultB['__http'], $resultB['__ms']);
    echo "\n";

    // ── Ошибки API ───────────────────────────────────────────
    foreach (['A' => $resultA, 'B' => $resultB] as $label => $r) {
        if (!empty($r['__error'])) {
            echo "  CURL-ошибка $label: " . $r['__error'] . "\n";
        }
        if (isset($r['error'])) {
            echo "  API-ошибка $label: " . json_encode($r['error'], JSON_UNESCAPED_UNICODE) . "\n";
        }
    }

    // ── Текущая ставка (из варианта A) ───────────────────────
    $bidA = rublesFromMicro($resultA['result']['KeywordBids'][0]['Search']['Bid'] ?? null);
    echo "── Текущая ставка (Search.Bid из A) ──\n";
    echo "  " . fmt($bidA) . "\n\n";

    // ── AuctionBids ─────────────────────────────────────────
    $printTable = function (string $label, array $items) {
        echo "── AuctionBids $label ──\n";
        if (empty($items)) {
            echo "  (пусто или не найдено)\n\n";
            return;
        }
        printf("  %-10s %-14s %-14s\n", 'Трафик%', 'Ставка', 'Цена');
        echo "  " . str_repeat('-', 42) . "\n";
        foreach ($items as $i) {
            printf("  %-10s %-14s %-14s\n",
                ($i['traffic'] ?? '—') . '%',
                fmt($i['bid']),
                fmt($i['price'])
            );
        }
        echo "\n";
    };

    $printTable('(вариант A — SearchFieldNames)', $auctionA);
    $printTable('(вариант B — инструкция)',       $auctionB);

    // ── Сравнение при 75% ────────────────────────────────────
    echo "── Проверка 75% ──\n";
    foreach (['A' => $auctionA, 'B' => $auctionB] as $label => $items) {
        $row75 = array_values(array_filter($items, fn($i) => ($i['traffic'] ?? null) === 75));
        if ($row75) {
            printf("  %s: ставка %s, цена %s\n", $label, fmt($row75[0]['bid']), fmt($row75[0]['price']));
        } else {
            echo "  $label: нет данных для 75%\n";
        }
    }
    echo "\n";

    // ── Порядок элементов из API (до сортировки) ──────────────
    echo "── Порядок traffic_volume в сыром ответе A (до usort) ──\n";
    $rawItems = $resultA['result']['KeywordBids'][0]['Search']['AuctionBids']['AuctionBidItems'] ?? [];
    $vols = array_map(fn($i) => $i['TrafficVolume'] ?? '?', $rawItems);
    echo "  [" . implode(', ', $vols) . "]\n\n";

    // ── Полный сырой ответ ────────────────────────────────────
    echo "── Сырой ответ A (KeywordBids[0]) ──\n";
    $kbA = $resultA['result']['KeywordBids'][0] ?? null;
    unset($resultA['__ms'], $resultA['__http']);
    echo json_encode($kbA, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n\n";

    echo "── Сырой ответ B (KeywordBids[0]) ──\n";
    $kbB = $resultB['result']['KeywordBids'][0] ?? null;
    echo json_encode($kbB, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n\n";

} else {
    // HTML-версия
    $e = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    $bidA = rublesFromMicro($resultA['result']['KeywordBids'][0]['Search']['Bid'] ?? null);
    $rawOrder = $resultA['result']['KeywordBids'][0]['Search']['AuctionBids']['AuctionBidItems'] ?? [];
    $rawVols  = array_map(fn($i) => $i['TrafficVolume'] ?? '?', $rawOrder);
?><!DOCTYPE html>
<html lang="ru">
<head>
<meta charset="UTF-8">
<title>Тест KeywordBids.get — KeywordId <?= $e($keywordId) ?></title>
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css">
<style>
pre { background:#f8f9fa; border:1px solid #dee2e6; border-radius:4px; padding:1rem; font-size:0.8rem; overflow-x:auto; }
.badge-vol { font-size:0.9em; }
</style>
</head>
<body class="p-4">
<div class="container-fluid">
<h4>KeywordBids.get — KeywordId: <code><?= $e($keywordId) ?></code></h4>

<!-- Статус -->
<div class="d-flex gap-3 mb-3">
    <span class="badge bg-secondary">A: HTTP <?= $e($resultA['__http']) ?> / <?= $e($resultA['__ms']) ?> мс</span>
    <span class="badge bg-secondary">B: HTTP <?= $e($resultB['__http']) ?> / <?= $e($resultB['__ms']) ?> мс</span>
    <?php if ($bidA !== null): ?>
    <span class="badge bg-info">Текущая ставка: <?= $e(fmt($bidA)) ?></span>
    <?php endif; ?>
    <span class="badge bg-warning text-dark">Порядок из API (до sort): [<?= $e(implode(', ', $rawVols)) ?>]</span>
</div>

<?php
// Ошибки
foreach (['A' => $resultA, 'B' => $resultB] as $label => $r) {
    if (!empty($r['__error'])) {
        echo '<div class="alert alert-danger">CURL-ошибка ' . $label . ': ' . $e($r['__error']) . '</div>';
    }
    if (isset($r['error'])) {
        echo '<div class="alert alert-danger">API-ошибка ' . $label . ': ' . $e(json_encode($r['error'], JSON_UNESCAPED_UNICODE)) . '</div>';
    }
}
?>

<div class="row g-3 mb-4">
<?php
foreach ([
    'A' => ['label' => 'Вариант A — текущий (SearchFieldNames)', 'items' => $auctionA, 'req' => $requestA],
    'B' => ['label' => 'Вариант B — инструкция (AuctionBids: [search])', 'items' => $auctionB, 'req' => $requestB],
] as $variant => $info):
?>
<div class="col-md-6">
<div class="card h-100">
<div class="card-header fw-bold"><?= $e($info['label']) ?></div>
<div class="card-body">
    <?php if (empty($info['items'])): ?>
        <div class="alert alert-warning mb-2">AuctionBids не найдены / пустые</div>
    <?php else: ?>
    <table class="table table-sm table-bordered mb-3">
        <thead class="table-light"><tr><th>Трафик%</th><th>Ставка</th><th>Цена</th></tr></thead>
        <tbody>
        <?php foreach ($info['items'] as $item): ?>
        <tr class="<?= ($item['traffic'] ?? null) === 75 ? 'table-success fw-bold' : '' ?>">
            <td><?= $e($item['traffic'] ?? '—') ?>%</td>
            <td><?= $e(fmt($item['bid'])) ?></td>
            <td><?= $e(fmt($item['price'])) ?></td>
        </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <?php endif; ?>

    <p class="text-muted small mb-1">Запрос:</p>
    <pre><?= $e(json_encode($info['req'], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)) ?></pre>
</div>
</div>
</div>
<?php endforeach; ?>
</div>

<!-- Сырые ответы -->
<div class="row g-3">
<div class="col-md-6">
    <h6>Сырой ответ A (KeywordBids[0])</h6>
    <pre><?= $e(json_encode($resultA['result']['KeywordBids'][0] ?? $resultA, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)) ?></pre>
</div>
<div class="col-md-6">
    <h6>Сырой ответ B (KeywordBids[0])</h6>
    <pre><?= $e(json_encode($resultB['result']['KeywordBids'][0] ?? $resultB, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)) ?></pre>
</div>
</div>

</div>
</body>
</html>
<?php
} // end html
