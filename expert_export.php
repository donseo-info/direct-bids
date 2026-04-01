<?php

require_once 'YandexDirectAPI.php';

// ====== НАСТРОЙКИ ======
// Токен берём из общего config.php (YANDEX_DIRECT_TOKEN в окружении)
$config = require __DIR__ . '/config.php';
$token = $config['yandex_direct']['token'] ?? null;

// ID кампании, по которой нужно собрать данные
$campaignId = 707520302; // TODO: задайте ID кампании

// Нужно ли сохранять результат в JSON-файл
$saveToFile = true;

// Имя файла для сохранения (в той же папке)
$jsonFile = __DIR__ . "/campaign_{$campaignId}_bids.json";

// =======================

function price_fmt($v) {
    return ($v !== null) ? number_format($v, 2, '.', '') . '₽' : '—';
}

// Класс для получения текста ключей (скопирован из expert.php и немного расширен)
class KeywordsAPIExport {
    private $token;
    private $clientLogin;

    public function __construct($token, $clientLogin = null) {
        $this->token = $token;
        $this->clientLogin = $clientLogin;
    }

    /**
     * Получить тексты ключей по массиву ID
     * @param int[] $keywordIds
     * @return array [keywordId => keywordText]
     */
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

$api = new YandexDirectBids($token, null, false);

// 1. Получаем ставки по всем ключам кампании (Bids.get)
$allFields = ['KeywordId','CampaignId','AdGroupId','Bid','CurrentSearchPrice','AuctionBids'];
$bidsResponse = $api->getBidsByCampaign($campaignId, $allFields);

if ($bidsResponse === false || empty($bidsResponse['result']['Bids'])) {
    die("Не удалось получить ставки по кампании {$campaignId}: " . $api->getLastError());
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
    die("В кампании {$campaignId} не найдено ключевых слов.");
}

// 2. Получаем тексты ключевых слов через отдельный API (как в expert.php)
$kwApi = new KeywordsAPIExport($token);
$keywordTexts = $kwApi->getKeywords($keywordIds);

// 3. Получаем аукцион по трафику (KeywordBids.get)
$keywordBidsResponse = $api->getKeywordBids($keywordIds);
$trafficMap = []; // keyword_id => массив auction_bids (traffic_volume, bid_rubles, price_rubles)
if ($keywordBidsResponse !== false) {
    $formattedKeywordBids = $api->formatKeywordBids($keywordBidsResponse);
    foreach ($formattedKeywordBids as $kb) {
        $kid = $kb['keyword_id'] ?? null;
        if ($kid && !empty($kb['search']['auction_bids'])) {
            $trafficMap[$kid] = $kb['search']['auction_bids'];
        }
    }
}

// 4. Собираем итоговый массив
$resultRows = [];

foreach ($formattedBids as $item) {
    $kid = $item['keyword_id'];
    if (!$kid) {
        continue;
    }

    $keywordText = $keywordTexts[$kid] ?? '';
    $yourBid     = $item['bid_rubles'] ?? null;

    // Базовая цена (текущая списываемая)
    $basePrice = $item['current_search_price_rubles'] ?? null;

    $percent = null;
    $price   = $basePrice;

    // Если есть аукцион по трафику — ищем точку, соответствующую нашей ставке
    if ($yourBid !== null && isset($trafficMap[$kid])) {
        foreach ($trafficMap[$kid] as $ta) {
            if (!isset($ta['bid_rubles'], $ta['traffic_volume'], $ta['price_rubles'])) {
                continue;
            }
            if ($yourBid >= $ta['bid_rubles']) {
                $percent = $ta['traffic_volume'];
                $price   = $ta['price_rubles'];
                break;
            }
        }
    }

    $resultRows[] = [
        'id'      => $kid,
        'keyword' => $keywordText,
        'percent' => $percent,
        'bid'     => $yourBid,
        'price'   => $price,
    ];
}

// 5. Сохранение в JSON
if ($saveToFile) {
    file_put_contents(
        $jsonFile,
        json_encode($resultRows, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)
    );
}

// 6. Простой вывод таблицы
header('Content-Type: text/html; charset=utf-8');
?>
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <title>Ставки кампании <?php echo htmlspecialchars($campaignId, ENT_QUOTES, 'UTF-8'); ?></title>
    <style>
        body { font-family: Arial, sans-serif; font-size: 13px; }
        table { border-collapse: collapse; width: 100%; }
        th, td { border: 1px solid #ccc; padding: 4px 6px; text-align: left; }
        th { background: #f0f0f0; }
    </style>
</head>
<body>

<h3>Кампания ID: <?php echo htmlspecialchars($campaignId, ENT_QUOTES, 'UTF-8'); ?></h3>
<?php if ($saveToFile): ?>
    <p>JSON файл: <code><?php echo htmlspecialchars($jsonFile, ENT_QUOTES, 'UTF-8'); ?></code></p>
<?php endif; ?>

<table>
    <thead>
        <tr>
            <th>ID ключа</th>
            <th>Ключ</th>
            <th>% трафика</th>
            <th>Ставка</th>
            <th>Цена</th>
        </tr>
    </thead>
    <tbody>
    <?php foreach ($resultRows as $row): ?>
        <tr>
            <td><?php echo (int)$row['id']; ?></td>
            <td><?php echo htmlspecialchars($row['keyword'], ENT_QUOTES, 'UTF-8'); ?></td>
            <td><?php echo $row['percent'] !== null ? (int)$row['percent'] . '%' : '—'; ?></td>
            <td><?php echo price_fmt($row['bid']); ?></td>
            <td><?php echo price_fmt($row['price']); ?></td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>

</body>
</html>

