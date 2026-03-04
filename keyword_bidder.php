<?php

require_once __DIR__ . '/YandexDirectAPI.php';

// ====== НАСТРОЙКИ ======
// Токен берём из локального config.php в stat
$config = require __DIR__ . '/config.php';
$token = $config['yandex_direct']['token'] ?? null;

// Путь к файлу лога
$logDir = __DIR__;
$logFile = $logDir . '/bids_log_' . date('Y-m') . '.txt';

// Класс для получения текста ключевых слов
class KeywordsAPIExportUI {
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
 * Логирование изменения ставки
 * 
 * @param int $keywordId ID ключевого слова
 * @param string $mode Режим ('traffic' или 'bid')
 * @param float $newValue Новое значение (ставка в рублях или % трафика)
 * @param float|null $oldBid Старая ставка в рублях (если доступна)
 * @param string|null $keywordText Текст ключевого слова (если доступен)
 * @param int|null $campaignId ID кампании (если доступен)
 * @param int|null $adGroupId ID группы объявлений (если доступен)
 */
function logBidChange($keywordId, $mode, $newValue, $oldBid = null, $keywordText = null, $campaignId = null, $adGroupId = null) {
    global $logFile;
    
    $timestamp = date('Y-m-d H:i:s');
    $modeText = $mode === 'traffic' ? 'traffic' : 'bid';
    $valueText = $mode === 'traffic' ? $newValue . '%' : number_format($newValue, 2, '.', '') . '₽';
    $oldBidText = $oldBid !== null ? number_format($oldBid, 2, '.', '') . '₽' : '—';
    
    $logLine = sprintf(
        "[%s] KeywordId=%d | Mode=%s | OldBid=%s | NewValue=%s",
        $timestamp,
        $keywordId,
        $modeText,
        $oldBidText,
        $valueText
    );
    
    // Добавляем дополнительную информацию, если доступна
    $extra = [];
    if ($keywordText !== null) {
        $extra[] = 'Keyword=' . $keywordText;
    }
    if ($campaignId !== null) {
        $extra[] = 'CampaignId=' . $campaignId;
    }
    if ($adGroupId !== null) {
        $extra[] = 'AdGroupId=' . $adGroupId;
    }
    
    if (!empty($extra)) {
        $logLine .= ' | ' . implode(' | ', $extra);
    }
    
    $logLine .= PHP_EOL;
    
    // Если файл не существует, добавляем заголовок
    if (!file_exists($logFile)) {
        $header = "# Лог изменений ставок\n";
        $header .= "# Формат: [Дата Время] KeywordId=... | Mode=... | OldBid=... | NewValue=... | Keyword=... | CampaignId=... | AdGroupId=...\n";
        $header .= "# Mode: traffic - изменение по проценту трафика, bid - фиксированная ставка\n";
        $header .= str_repeat('#', 80) . "\n";
        @file_put_contents($logFile, $header, LOCK_EX);
    }
    
    // Записываем в лог файл
    @file_put_contents($logFile, $logLine, FILE_APPEND | LOCK_EX);
}

// HTTP API для AJAX из панели stat
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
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

    $directBidsAjax = new YandexDirectBids($token, null, false);
    
    // Получаем текущую ставку и дополнительную информацию перед обновлением
    $oldBid = null;
    $keywordText = null;
    $campaignId = null;
    $adGroupId = null;
    
    try {
        $bidsResponse = $directBidsAjax->getBidsByKeywords($keywordId, ['KeywordId', 'CampaignId', 'AdGroupId', 'Bid']);
        if ($bidsResponse !== false && !empty($bidsResponse['result']['Bids'][0])) {
            $bidData = $directBidsAjax->formatBids($bidsResponse);
            if (!empty($bidData[0])) {
                $oldBid = $bidData[0]['bid_rubles'] ?? null;
                $campaignId = $bidData[0]['campaign_id'] ?? null;
                $adGroupId = $bidData[0]['adgroup_id'] ?? null;
            }
        }
        
        // Получаем текст ключа
        $kwApi = new KeywordsAPIExportUI($token);
        $keywordTexts = $kwApi->getKeywords([$keywordId]);
        $keywordText = $keywordTexts[$keywordId] ?? null;
    } catch (\Throwable $e) {
        // Игнорируем ошибки при получении данных для лога
    }

    if ($mode === 'traffic') {
        $resp = $directBidsAjax->setKeywordBidByTraffic($keywordId, (int)$value);
    } elseif ($mode === 'bid') {
        $resp = $directBidsAjax->setKeywordBidFixed($keywordId, $value);
    } else {
        echo json_encode(['ok' => false, 'error' => 'Неизвестный режим']);
        exit;
    }

    if ($resp === false) {
        echo json_encode(['ok' => false, 'error' => $directBidsAjax->getLastError()]);
        exit;
    }

    // Логируем успешное изменение ставки
    logBidChange($keywordId, $mode, $value, $oldBid, $keywordText, $campaignId, $adGroupId);

    echo json_encode(['ok' => true]);
    exit;
}

// 1) ID ключевой фразы
$keywordId = 56636774338;

// 2) Режим работы:
//    'traffic' — задать целевой % трафика (через KeywordBids.setAuto)
//    'bid'     — задать конкретную ставку в рублях (через KeywordBids.set)
$mode = 'traffic'; // 'traffic' или 'bid'

// 3) Значение:
//    - для mode = 'traffic'  — целевой % трафика (например, 50)
//    - для mode = 'bid'      — ставка в рублях (например, 20.5)
$value = 84;

// =======================

$directBids = new YandexDirectBids($token, null, false); // debug=true для наглядности

// Получаем текущую ставку и дополнительную информацию перед обновлением
$oldBid = null;
$keywordText = null;
$campaignId = null;
$adGroupId = null;

try {
    $bidsResponse = $directBids->getBidsByKeywords($keywordId, ['KeywordId', 'CampaignId', 'AdGroupId', 'Bid']);
    if ($bidsResponse !== false && !empty($bidsResponse['result']['Bids'][0])) {
        $bidData = $directBids->formatBids($bidsResponse);
        if (!empty($bidData[0])) {
            $oldBid = $bidData[0]['bid_rubles'] ?? null;
            $campaignId = $bidData[0]['campaign_id'] ?? null;
            $adGroupId = $bidData[0]['adgroup_id'] ?? null;
        }
    }
    
    // Получаем текст ключа
    $kwApi = new KeywordsAPIExportUI($token);
    $keywordTexts = $kwApi->getKeywords([$keywordId]);
    $keywordText = $keywordTexts[$keywordId] ?? null;
} catch (\Throwable $e) {
    // Игнорируем ошибки при получении данных для лога
}

if ($mode === 'traffic') {
    echo "Устанавливаем автоставку по трафику {$value}% для KeywordId={$keywordId}\n";
    $response = $directBids->setKeywordBidByTraffic($keywordId, $value);
} elseif ($mode === 'bid') {
    echo "Устанавливаем фиксированную ставку {$value}₽ для KeywordId={$keywordId}\n";
    $response = $directBids->setKeywordBidFixed($keywordId, $value);
} else {
    die("Неизвестный режим mode='{$mode}'. Допустимо: 'traffic' или 'bid'.");
}

if ($response === false) {
    echo "Ошибка при обновлении ставки: " . $directBids->getLastError() . "\n";
    exit(1);
}

// Логируем успешное изменение ставки
logBidChange($keywordId, $mode, $value, $oldBid, $keywordText, $campaignId, $adGroupId);

echo "Ставка успешно обновлена. Ответ API:\n";
print_r($response);

