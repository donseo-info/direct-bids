<?php

/**
 * Batch HTTP endpoint для массового обновления ставок Яндекс Директ.
 *
 * Вместо N последовательных запросов по одному ключу — один вызов:
 *   - 1 batch-запрос getBidsByKeywords для получения старых ставок (лог)
 *   - 1 batch-запрос KeywordBids.set для установки всех ставок сразу
 *
 * POST JSON-тело: [{keywordId, value, keywordText?}, ...]
 *   keywordId   int    — ID ключевого слова
 *   value       float  — новая ставка в рублях (уже вычисленная клиентом)
 *   keywordText string — текст ключа для лога (опционально, из DOM)
 *
 * Ответ: {ok: true, updated: N, errors: [{keywordId, error}]}
 *    или {ok: false, error: "..."}
 */

require_once __DIR__ . '/YandexDirectAPI.php';
require_once __DIR__ . '/api_helpers.php';
require_once __DIR__ . '/direct_account.php';

$config       = require __DIR__ . '/config.php';
$token        = $config['yandex_direct']['token'] ?? null;
$clientLogin  = direct_resolve_client_login($config);
$logFile = __DIR__ . '/bids_log_' . date('Y-m') . '.txt';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    exit;
}

header('Content-Type: application/json; charset=utf-8');

// Читаем JSON-тело
$body = json_decode(file_get_contents('php://input'), true);

if (!is_array($body) || empty($body)) {
    echo json_encode(['ok' => false, 'error' => 'Пустой или некорректный JSON']);
    exit;
}

// Валидация и нормализация
$items = [];
foreach ($body as $item) {
    $keywordId = isset($item['keywordId']) ? (int)$item['keywordId'] : 0;
    $value     = isset($item['value'])
        ? (float)str_replace(',', '.', (string)$item['value'])
        : 0.0;

    if (!$keywordId || $value <= 0) {
        continue;
    }

    $items[] = [
        'keywordId'   => $keywordId,
        'value'       => $value,
        'keywordText' => isset($item['keywordText']) ? (string)$item['keywordText'] : null,
    ];
}

if (empty($items)) {
    echo json_encode(['ok' => false, 'error' => 'Нет корректных ставок для обновления']);
    exit;
}

$directBids = new YandexDirectBids($token, $clientLogin ?: null, false);
$keywordIds = array_column($items, 'keywordId');

// ── 1. Batch-fetch старых ставок для лога (1 API-вызов вместо N) ──────────
$oldBidsMap = []; // keywordId => ['bid_rubles' => float, 'campaign_id' => int, 'adgroup_id' => int]
try {
    $bidsResponse = $directBids->getBidsByKeywords(
        $keywordIds,
        ['KeywordId', 'CampaignId', 'AdGroupId', 'Bid']
    );
    if ($bidsResponse !== false) {
        foreach ($directBids->formatBids($bidsResponse) as $b) {
            if (!empty($b['keyword_id'])) {
                $oldBidsMap[(int)$b['keyword_id']] = $b;
            }
        }
    }
} catch (\Throwable $e) {
    // Не критично — продолжим без старых ставок в логе
}

// ── 2. Batch-set всех ставок (1 API-вызов вместо N) ──────────────────────
$batchPayload = array_map(
    fn($item) => ['keywordId' => $item['keywordId'], 'searchBidRubles' => $item['value']],
    $items
);

$apiResponse = $directBids->setKeywordBidsBatch($batchPayload);

if ($apiResponse === false) {
    echo json_encode(['ok' => false, 'error' => $directBids->getLastError()]);
    exit;
}

// ── 3. Разбираем ответ API: SetResults содержит статус по каждому элементу ─
// KeywordBids.set возвращает SetResults[].Errors (если есть) по индексу
$setResults = $apiResponse['result']['SetResults'] ?? [];
$errors     = [];
$updated    = 0;

foreach ($items as $idx => $item) {
    $kidErr = null;

    // API возвращает массив результатов в том же порядке что и запрос
    if (isset($setResults[$idx]['Errors']) && !empty($setResults[$idx]['Errors'])) {
        $firstErr = $setResults[$idx]['Errors'][0];
        $kidErr   = ($firstErr['Message'] ?? '') ?: ('Код ' . ($firstErr['Code'] ?? '?'));
    }

    if ($kidErr !== null) {
        $errors[] = ['keywordId' => $item['keywordId'], 'error' => $kidErr];
        continue;
    }

    $updated++;

    // Лог
    $old = $oldBidsMap[$item['keywordId']] ?? [];
    logBidChange(
        $logFile,
        $item['keywordId'],
        'bid',
        $item['value'],
        $old['bid_rubles']   ?? null,
        $item['keywordText'],
        $old['campaign_id']  ?? null,
        $old['adgroup_id']   ?? null
    );
}

echo json_encode([
    'ok'      => true,
    'updated' => $updated,
    'errors'  => $errors,
]);
