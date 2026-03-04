<?php

/**
 * CLI-скрипт для ручного обновления ставки одного ключевого слова.
 * Запуск только из командной строки:
 *
 *   php keyword_bidder_cli.php
 *
 * Параметры задаются в секции НАСТРОЙКИ ниже.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Запуск только из командной строки.\n");
}

require_once __DIR__ . '/YandexDirectAPI.php';
require_once __DIR__ . '/api_helpers.php';

$config  = require __DIR__ . '/config.php';
$token   = $config['yandex_direct']['token'] ?? null;
$logFile = __DIR__ . '/bids_log_' . date('Y-m') . '.txt';

// ====== НАСТРОЙКИ ======

// ID ключевой фразы
$keywordId = 56636774338;

// Режим работы:
//   'traffic' — задать целевой % трафика (через KeywordBids.setAuto)
//   'bid'     — задать конкретную ставку в рублях (через KeywordBids.set)
$mode = 'traffic';

// Значение:
//   для mode = 'traffic' — целевой % трафика (например, 50)
//   для mode = 'bid'     — ставка в рублях (например, 20.5)
$value = 84;

// =======================

$directBids = new YandexDirectBids($token, null, false);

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
            $oldBid     = $bidData[0]['bid_rubles']  ?? null;
            $campaignId = $bidData[0]['campaign_id'] ?? null;
            $adGroupId  = $bidData[0]['adgroup_id']  ?? null;
        }
    }

    $kwApi       = new KeywordsAPI($token);
    $kwTexts     = $kwApi->getTexts([$keywordId]);
    $keywordText = $kwTexts[$keywordId] ?? null;
} catch (\Throwable $e) {
    // Не критично — продолжаем без данных для лога
}

if ($mode === 'traffic') {
    echo "Устанавливаем автоставку по трафику {$value}% для KeywordId={$keywordId}\n";
    $response = $directBids->setKeywordBidByTraffic($keywordId, (int)$value);
} elseif ($mode === 'bid') {
    echo "Устанавливаем фиксированную ставку {$value}₽ для KeywordId={$keywordId}\n";
    $response = $directBids->setKeywordBidFixed($keywordId, $value);
} else {
    exit("Неизвестный режим mode='{$mode}'. Допустимо: 'traffic' или 'bid'.\n");
}

if ($response === false) {
    echo "Ошибка при обновлении ставки: " . $directBids->getLastError() . "\n";
    exit(1);
}

logBidChange($logFile, $keywordId, $mode, $value, $oldBid, $keywordText, $campaignId, $adGroupId);

echo "Ставка успешно обновлена. Ответ API:\n";
print_r($response);
