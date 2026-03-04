<?php

require_once __DIR__ . '/YandexDirectAPI.php';

// ====== НАСТРОЙКИ ======
// OAuth-токен Яндекс.Директ из локального конфига stat
$config = require __DIR__ . '/config.php';
$token = $config['yandex_direct']['token'] ?? null;

// ID кампании для мониторинга
$campaignId = 707520302;

// Параметры проверки
$minTrafficPercent = 75;  // Минимальный процент трафика
$maxBidRubles = 100;       // Максимальная ставка в рублях

// Telegram Bot настройки (из config.php)
$telegramBotToken = $config['telegram']['bot_token'] ?? '';
$telegramChatId = $config['telegram']['chat_id'] ?? '';


// =======================

// Класс для получения текста ключей
class KeywordsAPIExport {
    private $token;
    private $clientLogin;

    public function __construct($token, $clientLogin = null) {
        $this->token = $token;
        $this->clientLogin = $clientLogin;
    }

    public function getKeywords(array $keywordIds) {
        if (empty($keywordIds)) {
            return [];
        }

        $url = 'https://api.direct.yandex.com/json/v5/keywords';

        $requestBody = [
            'method' => 'get',
            'params' => [
                'SelectionCriteria' => ['Ids' => array_values($keywordIds)],
                'FieldNames' => ['Id', 'Keyword']
            ]
        ];

        $headers = [
            'Authorization: Bearer ' . $this->token,
            'Content-Type: application/json; charset=utf-8',
            'Accept-Language: ru'
        ];

        if ($this->clientLogin) {
            $headers[] = 'Client-Login: ' . $this->clientLogin;
        }

        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($requestBody, JSON_UNESCAPED_UNICODE));
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);

        $response = curl_exec($ch);
        curl_close($ch);

        $result = json_decode($response, true);

        $out = [];
        if (isset($result['result']['Keywords']) && is_array($result['result']['Keywords'])) {
            foreach ($result['result']['Keywords'] as $kw) {
                if (isset($kw['Id']) && isset($kw['Keyword'])) {
                    $out[(int)$kw['Id']] = $kw['Keyword'];
                }
            }
        }

        return $out;
    }
}

/**
 * Отправка сообщения в Telegram
 */
function sendTelegramMessage($botToken, $chatId, $message, $debug = false) {
    if (empty($botToken) || empty($chatId)) {
        if ($debug) {
            echo "Ошибка: токен или chat_id не указаны\n";
        }
        return false;
    }

    $url = "https://api.telegram.org/bot{$botToken}/sendMessage";
    
    $data = [
        'chat_id' => $chatId,
        'text' => $message,
        'parse_mode' => 'HTML',
        'disable_web_page_preview' => true
    ];

    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($data));
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
    curl_setopt($ch, CURLOPT_TIMEOUT, 10);

    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlError = curl_error($ch);
    curl_close($ch);

    if ($debug) {
        echo "HTTP код: {$httpCode}\n";
        if ($curlError) {
            echo "CURL ошибка: {$curlError}\n";
        }
        if ($response) {
            $responseData = json_decode($response, true);
            if (isset($responseData['ok']) && $responseData['ok']) {
                echo "Сообщение успешно отправлено в Telegram\n";
            } else {
                echo "Ошибка Telegram API: " . ($responseData['description'] ?? 'Неизвестная ошибка') . "\n";
                echo "Ответ API: " . substr($response, 0, 500) . "\n";
            }
        }
    }

    if ($httpCode !== 200) {
        return false;
    }

    $responseData = json_decode($response, true);
    return isset($responseData['ok']) && $responseData['ok'] === true;
}

// Основная логика
$api = new YandexDirectBids($token, null, false);

// 1. Получаем ставки по всем ключам кампании (Bids.get)
$allFields = ['KeywordId','CampaignId','AdGroupId','Bid','CurrentSearchPrice','AuctionBids'];
$bidsResponse = $api->getBidsByCampaign($campaignId, $allFields);

if ($bidsResponse === false || empty($bidsResponse['result']['Bids'])) {
    $errorMsg = "❌ Ошибка: Не удалось получить ставки по кампании {$campaignId}: " . $api->getLastError();
    if (!empty($telegramBotToken) && !empty($telegramChatId)) {
        sendTelegramMessage($telegramBotToken, $telegramChatId, $errorMsg);
    }
    die($errorMsg . "\n");
}

$formattedBids = $api->formatBids($bidsResponse);

// Собираем список ID ключей
$keywordIds = [];
foreach ($formattedBids as $item) {
    if (!empty($item['keyword_id'])) {
        $keywordIds[] = (int)$item['keyword_id'];
    }
}
$keywordIds = array_values(array_unique($keywordIds));

if (empty($keywordIds)) {
    $errorMsg = "❌ Ошибка: В кампании {$campaignId} не найдено ключевых слов.";
    if (!empty($telegramBotToken) && !empty($telegramChatId)) {
        sendTelegramMessage($telegramBotToken, $telegramChatId, $errorMsg);
    }
    die($errorMsg . "\n");
}

// 2. Получаем тексты ключевых слов
$kwApi = new KeywordsAPIExport($token);
$keywordTexts = $kwApi->getKeywords($keywordIds);

// 3. Получаем аукцион по трафику (KeywordBids.get)
$keywordBidsResponse = $api->getKeywordBids($keywordIds);
$trafficMap = [];
if ($keywordBidsResponse !== false) {
    $formattedKeywordBids = $api->formatKeywordBids($keywordBidsResponse);
    foreach ($formattedKeywordBids as $kb) {
        $kid = $kb['keyword_id'] ?? null;
        if ($kid && !empty($kb['search']['auction_bids'])) {
            $trafficMap[$kid] = $kb['search']['auction_bids'];
        }
    }
}

// 4. Собираем данные и проверяем условия
$problematicKeywords = [
    'low_traffic' => [],  // Ключи с низким процентом трафика
    'high_bid' => []      // Ключи с высокой ставкой
];

foreach ($formattedBids as $item) {
    $kid = $item['keyword_id'];
    if (!$kid) {
        continue;
    }

    $keywordText = $keywordTexts[$kid] ?? '';
    $yourBid = $item['bid_rubles'] ?? null;
    $basePrice = $item['current_search_price_rubles'] ?? null;

    $percent = null;
    $price = $basePrice;

    // Определяем процент трафика по текущей ставке
    if ($yourBid !== null && isset($trafficMap[$kid])) {
        foreach ($trafficMap[$kid] as $ta) {
            if (!isset($ta['bid_rubles'], $ta['traffic_volume'], $ta['price_rubles'])) {
                continue;
            }
            if ($yourBid >= $ta['bid_rubles']) {
                $percent = $ta['traffic_volume'];
                $price = $ta['price_rubles'];
                break;
            }
        }
    }

    // Считаем статистику по условиям
    if ($percent !== null && $percent < $minTrafficPercent) {
        $problematicKeywords['low_traffic'][] = [
            'id' => $kid,
            'keyword' => $keywordText,
            'percent' => $percent,
            'bid' => $yourBid
        ];
    }

    if ($yourBid !== null && $yourBid > $maxBidRubles) {
        $problematicKeywords['high_bid'][] = [
            'id' => $kid,
            'keyword' => $keywordText,
            'percent' => $percent,
            'bid' => $yourBid
        ];
    }
}

// 5. Формируем и отправляем отчет
$totalLowTraffic = count($problematicKeywords['low_traffic']);
$totalHighBid = count($problematicKeywords['high_bid']);
$totalProblems = $totalLowTraffic + $totalHighBid;

if ($totalProblems === 0) {
    $message = "✅ <b>Проверка ставок кампании {$campaignId}</b>\n\n";
    $message .= "Все ключевые слова соответствуют критериям:\n";
    $message .= "• Минимальный % трафика: {$minTrafficPercent}%\n";
    $message .= "• Максимальная ставка: {$maxBidRubles}₽\n\n";
    $message .= "Проверено ключей: <b>" . count($keywordIds) . "</b>\n";
    $message .= "Проблемных ключей не найдено.";
} else {
    $message = "⚠️ <b>Проверка ставок кампании {$campaignId}</b>\n\n";
    $message .= "Проверено ключей: <b>" . count($keywordIds) . "</b>\n\n";
    $message .= "<b>Статистика проблем:</b>\n";
    $message .= "• Ключей с низким трафиком (меньше {$minTrafficPercent}%): <b>{$totalLowTraffic}</b>\n";
    $message .= "• Ключей с высокой ставкой (больше {$maxBidRubles}₽): <b>{$totalHighBid}</b>\n";
    $message .= "• Всего проблемных ключей: <b>{$totalProblems}</b>\n\n";
    $message .= "Критерии проверки:\n";
    $message .= "• Минимальный % трафика: {$minTrafficPercent}%\n";
    $message .= "• Максимальная ставка: {$maxBidRubles}₽";
}

// Определяем режим отладки (если запускается в браузере)
$isDebug = isset($_SERVER['HTTP_HOST']) || (isset($_GET['debug']) && $_GET['debug'] === '1');

// Отправляем в Telegram
if (!empty($telegramBotToken) && !empty($telegramChatId)) {
    if ($isDebug) {
        echo "<pre>";
        echo "Отправка сообщения в Telegram...\n";
        echo "Длина сообщения: " . mb_strlen($message) . " символов\n";
    }
    
    $sent = sendTelegramMessage($telegramBotToken, $telegramChatId, $message, $isDebug);
    
    if ($sent) {
        if ($isDebug) {
            echo "✅ Отчет успешно отправлен в Telegram\n";
        } else {
            echo "Отчет успешно отправлен в Telegram\n";
        }
    } else {
        if ($isDebug) {
            echo "❌ Ошибка отправки в Telegram. Проверьте токен и chat_id.\n";
        } else {
            echo "Ошибка отправки в Telegram\n";
        }
    }
    
    if ($isDebug) {
        echo "</pre>";
    }
} else {
    if ($isDebug) {
        echo "<pre>";
    }
    echo "Telegram не настроен. Вывод в консоль:\n\n";
    echo strip_tags($message) . "\n";
    if ($isDebug) {
        echo "</pre>";
    }
}

// Выводим статистику в консоль для логов
if ($isDebug) {
    echo "<pre>";
}
echo "Проверено ключей: " . count($keywordIds) . "\n";
echo "Ключей с низким трафиком: " . $totalLowTraffic . "\n";
echo "Ключей с высокой ставкой: " . $totalHighBid . "\n";
echo "Всего проблемных ключей: " . $totalProblems . "\n";
if ($isDebug) {
    echo "</pre>";
}