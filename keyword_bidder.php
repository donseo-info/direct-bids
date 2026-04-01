<?php

/**
 * HTTP AJAX endpoint для обновления ставок Яндекс Директ.
 * Вызывается из expert_export_ui.php через fetch().
 *
 * POST-параметры:
 *   keywordId  int    — ID ключевого слова
 *   mode       string — 'traffic' | 'bid'
 *   value      float  — % трафика или ставка в рублях
 *
 * Ответ: JSON {ok: true} или {ok: false, error: "..."}
 */

require_once __DIR__ . '/YandexDirectAPI.php';
require_once __DIR__ . '/api_helpers.php';
require_once __DIR__ . '/direct_account.php';

$config       = require __DIR__ . '/config.php';
$token        = $config['yandex_direct']['token'] ?? null;
$clientLogin  = direct_resolve_client_login($config);
$logFile = __DIR__ . '/bids_log_' . date('Y-m') . '.txt';

// Только POST
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    exit;
}

header('Content-Type: application/json; charset=utf-8');

$keywordId = isset($_POST['keywordId']) ? (int)$_POST['keywordId'] : 0;
$mode      = $_POST['mode']  ?? '';
$valueRaw  = $_POST['value'] ?? null;

if (!$keywordId || !$mode || $valueRaw === null) {
    echo json_encode(['ok' => false, 'error' => 'Некорректные параметры запроса']);
    exit;
}

$value = (float)str_replace(',', '.', (string)$valueRaw);
if ($value <= 0) {
    echo json_encode(['ok' => false, 'error' => 'Значение должно быть > 0']);
    exit;
}

$directBids = new YandexDirectBids($token, $clientLogin ?: null, false);

// Получаем текущую ставку и метаданные для лога
$oldBid      = null;
$keywordText = null;
$campaignId  = null;
$adGroupId   = null;

try {
    $bidsResponse = $directBids->getBidsByKeywords($keywordId, ['KeywordId', 'CampaignId', 'AdGroupId', 'Bid']);
    if ($bidsResponse !== false && !empty($bidsResponse['result']['Bids'][0])) {
        $bidData = $directBids->formatBids($bidsResponse);
        if (!empty($bidData[0])) {
            $oldBid     = $bidData[0]['bid_rubles']   ?? null;
            $campaignId = $bidData[0]['campaign_id']  ?? null;
            $adGroupId  = $bidData[0]['adgroup_id']   ?? null;
        }
    }

    $kwApi       = new KeywordsAPI($token, $clientLogin ?: null);
    $kwTexts     = $kwApi->getTexts([$keywordId]);
    $keywordText = $kwTexts[$keywordId] ?? null;
} catch (\Throwable $e) {
    // Не критично — лог без текста ключа
}

// Устанавливаем ставку
if ($mode === 'traffic') {
    $resp = $directBids->setKeywordBidByTraffic($keywordId, (int)$value);
} elseif ($mode === 'bid') {
    $resp = $directBids->setKeywordBidFixed($keywordId, $value);
} else {
    echo json_encode(['ok' => false, 'error' => 'Неизвестный режим']);
    exit;
}

if ($resp === false) {
    echo json_encode(['ok' => false, 'error' => $directBids->getLastError()]);
    exit;
}

logBidChange($logFile, $keywordId, $mode, $value, $oldBid, $keywordText, $campaignId, $adGroupId);

echo json_encode(['ok' => true]);
