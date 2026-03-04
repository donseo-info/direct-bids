<?php

require_once __DIR__ . '/YandexDirectAPI.php';

// ====== НАСТРОЙКИ ======
// Токен берём из локального config.php в stat
$config = require __DIR__ . '/config.php';
$token = $config['yandex_direct']['token'] ?? null;

// ID кампании, по которой нужно собрать данные
$campaignId = 707520302; // TODO: задайте ID кампании

// Нужно ли сохранять результат в JSON-файл
$saveToFile = true;

// Имя файла для сохранения (в папке stat)
$jsonFile = __DIR__ . "/campaign_{$campaignId}_bids_ui.json";

// =======================

function price_fmt($v) {
    return ($v !== null) ? number_format($v, 2, '.', '') . '₽' : '—';
}

// Управление кешем и синхронизацией
$doSync = isset($_GET['sync']) && $_GET['sync'] === '1';
$lastSyncTime = null;
if (file_exists($jsonFile)) {
    $lastSyncTime = date('d.m.Y H:i', filemtime($jsonFile));
}

// Получаем название кампании (один раз, отдельно от кеша ставок)
$campaignName = null;
try {
    $url = 'https://api.direct.yandex.com/json/v5/campaigns';
    $requestBody = [
        'method' => 'get',
        'params' => [
            'SelectionCriteria' => ['Ids' => [(int)$campaignId]],
            'FieldNames' => ['Id', 'Name']
        ]
    ];

    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        'Authorization: Bearer ' . $token,
        'Content-Type: application/json; charset=utf-8',
        'Accept-Language: ru'
    ]);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($requestBody, JSON_UNESCAPED_UNICODE));
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);

    $response = curl_exec($ch);
    curl_close($ch);

    $result = json_decode($response, true);
    if (isset($result['result']['Campaigns'][0]['Name'])) {
        $campaignName = $result['result']['Campaigns'][0]['Name'];
    }
} catch (\Throwable $e) {
    // игнорируем ошибки имени кампании
}

// Класс для получения текста ключей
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

// Класс для получения названий групп объявлений
class AdGroupsAPIExportUI {
    private $token;
    private $clientLogin;

    public function __construct($token, $clientLogin = null) {
        $this->token = $token;
        $this->clientLogin = $clientLogin;
    }

    public function getAdGroupNames(array $adGroupIds) {
        if (empty($adGroupIds)) {
            return [];
        }

        $url = 'https://api.direct.yandex.com/json/v5/adgroups';

        $requestBody = [
            'method' => 'get',
            'params' => [
                'SelectionCriteria' => ['Ids' => array_values($adGroupIds)],
                'FieldNames' => ['Id', 'Name']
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
        if (isset($result['result']['AdGroups']) && is_array($result['result']['AdGroups'])) {
            foreach ($result['result']['AdGroups'] as $g) {
                if (isset($g['Id']) && isset($g['Name'])) {
                    $out[(int)$g['Id']] = $g['Name'];
                }
            }
        }

        return $out;
    }
}

$api = new YandexDirectBids($token, null, false);

$resultRows = [];

if ($doSync || !file_exists($jsonFile)) {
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

    // 2. Получаем тексты ключевых слов
    $kwApi = new KeywordsAPIExportUI($token);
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
            'id'         => $kid,
            'keyword'    => $keywordText,
            'percent'    => $percent,
            'bid'        => $yourBid,
            'price'      => $price,
            'adgroup_id' => $item['adgroup_id'] ?? null,
            'traffic_auction' => $trafficMap[$kid] ?? null, // Сохраняем массив auction_bids для каждого ключа
        ];
    }

    // Сортировка по цене (от меньшей к большей)
    usort($resultRows, function ($a, $b) {
        $pa = $a['price'] ?? PHP_FLOAT_MAX;
        $pb = $b['price'] ?? PHP_FLOAT_MAX;
        if ($pa == $pb) {
            return 0;
        }
        return ($pa < $pb) ? -1 : 1;
    });

    // Сохраняем кеш
    file_put_contents(
        $jsonFile,
        json_encode($resultRows, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)
    );
    $lastSyncTime = date('d.m.Y H:i');
} else {
    // Читаем из кеша
    $json = file_get_contents($jsonFile);
    $resultRows = json_decode($json, true) ?: [];
}

// Группировка по ID группы объявлений
$groups = [];
foreach ($resultRows as $row) {
    $gid = $row['adgroup_id'] ?? 0;
    if (!isset($groups[$gid])) {
        $groups[$gid] = [];
    }
    $groups[$gid][] = $row;
}
ksort($groups);

// Получаем названия групп объявлений
$adGroupApi = new AdGroupsAPIExportUI($token);
$adGroupNames = $adGroupApi->getAdGroupNames(array_keys($groups));

// 5. Сохранение в JSON (кеш уже сохранён выше при синхронизации)
// 6. Вывод минималистичной панели на Bootstrap
header('Content-Type: text/html; charset=utf-8');
?>
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <title>Панель ставок кампании <?php echo htmlspecialchars($campaignId, ENT_QUOTES, 'UTF-8'); ?></title>
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <style>
        html, body { height: 100%; }
        body { background-color: #f3f7fb; color: #0f172a; font-size: 13px; margin: 0; }
        .page-wrapper { /*min-height: 100vh;*/ display: flex; flex-direction: column; }
        .page-content { flex: 1 1 auto; }
        .card { background-color: #ffffff; border-color: #dbeafe; box-shadow: 0 4px 12px rgba(15, 23, 42, 0.06); }
        .card-header { background-color: #e0f2fe; border-bottom-color: #bfdbfe; }
        .table { color: #0f172a; font-size: 12px; }
        .table thead th { border-bottom-color: #dbeafe; color: #64748b; background-color: #eff6ff; }
        .table tbody td { border-top-color: #e5e7eb; background-color: #ffffff; }
        .table tbody tr:hover > td { background-color: #f1f5f9; }
        .row-selected > td { background-color: #dbeafe !important; }
        .group-title { font-size: 13px; font-weight: 600; color: #1d4ed8; }
        .search-input { background-color: #ffffff; border-color: #bfdbfe; color: #0f172a; }
        .search-input:focus { background-color: #ffffff; color: #0f172a; box-shadow: 0 0 0 1px #38bdf8; }
        .badge-adgroup { background-color: #38bdf8; color: #0f172a; font-size: 11px; }
        .text-muted-small { color: #94a3b8; font-size: 11px; }
        .kw-highlight { background-color: #fde68a; color: #0f172a; padding: 0 1px; border-radius: 2px; }
        .input-inline { background: transparent; border: none; padding: 0; height: auto; box-shadow: none; }
        .input-inline:focus { background: #e0f2fe; border: 1px solid #38bdf8; box-shadow: 0 0 0 1px #38bdf8; }
        /* убираем стрелки у number-инпутов */
        input[type=number]::-webkit-outer-spin-button,
        input[type=number]::-webkit-inner-spin-button {
            -webkit-appearance: none;
            margin: 0;
        }
        input[type=number] {
            -moz-appearance: textfield;
        }
        .collapsed-group .card-body { display: none; }
        #clearSearchBtn {
            margin-top: 22px;
        }
    </style>
</head>
<body>
<div class="page-wrapper">
    <div class="page-content container-fluid py-3" data-campaign-id="<?php echo (int)$campaignId; ?>">
    <div class="row">
        <div class="col-12">
            <div class="card">
                <div class="card-body">
                    <div class="d-flex flex-wrap justify-content-between align-items-center gap-3">
                        <div class="flex-grow-1">
                            <div class="fw-semibold">
                                <?php echo $campaignName ? htmlspecialchars($campaignName, ENT_QUOTES, 'UTF-8') : 'Кампания'; ?>
                            </div>
                            <div class="text-muted-small">ID: <?php echo htmlspecialchars($campaignId, ENT_QUOTES, 'UTF-8'); ?></div>
                            <?php if ($lastSyncTime): ?>
                                <div class="text-muted-small">Последняя синхронизация: <?php echo htmlspecialchars($lastSyncTime, ENT_QUOTES, 'UTF-8'); ?></div>
                            <?php endif; ?>
                            <?php if ($saveToFile): ?>
                                <div class="text-muted-small mb-1">JSON: <?php echo htmlspecialchars(basename($jsonFile), ENT_QUOTES, 'UTF-8'); ?></div>
                            <?php endif; ?>
                        </div>
                        <div class="d-flex flex-wrap gap-2 align-items-center">
                            <a href="?sync=1" class="btn btn-sm btn-primary">Синхронизация</a>
                            <a href="#" id="massEditLink" class="btn btn-sm btn-outline-secondary">Массовое изменение</a>
                            <button type="button" id="massSaveBtn" class="btn btn-sm btn-success" disabled>
                                💾 Сохранить все
                            </button>
                            <a href="#" id="exportTxtLink" class="btn btn-sm btn-outline-primary">Экспорт ключей (TXT)</a>
                            <button type="button" id="toggleAllGroupsBtn" class="btn btn-sm btn-outline-info">Свернуть все</button>
                            <button type="button" id="toggleSearchBtn" class="btn btn-sm btn-outline-success">
                                🔍 Поиск
                            </button>
                        </div>
                    </div>
                    <div id="searchBlock" class="mt-2" style="display: none;">
                        <div class="d-flex flex-column gap-2">
                            <div class="d-flex gap-2 align-items-center">
                                <div class="flex-grow-1">
                                    <label for="keywordFilter" class="form-label mb-1 text-muted-small">Фильтр по ключу:</label>
                                    <input type="text" id="keywordFilter" class="form-control form-control-sm search-input"
                                           placeholder="Введите часть ключа...">
                                </div>
                            </div>
                            <div class="d-flex gap-2 align-items-end">
                                <div>
                                    <label for="priceFilterValue" class="form-label mb-1 text-muted-small">Фильтр по цене (списываемая):</label>
                                    <div class="d-flex gap-2">
                                        <select id="priceFilterOp" class="form-select form-select-sm search-input" style="max-width: 80px;">
                                            <option value=">">&gt;</option>
                                            <option value=">=">&ge;</option>
                                            <option value="<">&lt;</option>
                                            <option value="<=">&le;</option>
                                            <option value="=">=</option>
                                        </select>
                                        <input type="number" id="priceFilterValue" class="form-control form-control-sm search-input"
                                               placeholder="Например, 100" min="0" step="0.01" style="max-width: 140px;">
                                    </div>
                                </div>
                                <div class="ms-auto">
                                    <button type="button" id="clearSearchBtn" class="btn btn-sm btn-outline-secondary">Очистить</button>
                                </div>
                            </div>
                        </div>
                    </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="row mx-1">
        <div class="col-12">
            <?php foreach ($groups as $gid => $rows): ?>
                <?php $groupName = $adGroupNames[$gid] ?? null; ?>
                <div class="card mb-3 group-block" data-group-id="<?php echo (int)$gid; ?>">
                    <div class="card-header d-flex justify-content-between align-items-center py-2">
                        <div class="group-title">
                            <?php if ($groupName): ?>
                                <?php echo htmlspecialchars($groupName, ENT_QUOTES, 'UTF-8'); ?>
                                <span class="text-muted-small ms-2">ID: <?php echo (int)$gid; ?></span>
                            <?php else: ?>
                                Группа ID: <?php echo (int)$gid; ?>
                            <?php endif; ?>
                        </div>
                        <div class="d-flex align-items-center gap-2">
                            <span class="badge rounded-pill badge-adgroup">
                                ключей: <?php echo count($rows); ?>
                            </span>
                            <button type="button"
                                    class="btn btn-sm btn-outline-secondary btn-toggle-group">
                                Свернуть
                            </button>
                        </div>
                    </div>
                    <div class="card-body p-0">
                        <div class="table-responsive">
                            <table class="table table-sm mb-0 align-middle">
                                <thead>
                                <tr>
                                    <th style="width: 7%; cursor:pointer;" data-sort-col="id">ID</th>
                                    <th style="width: 35%; cursor:pointer;" data-sort-col="keyword">Ключ</th>
                                    <th style="width: 9%; cursor:pointer;" data-sort-col="percent">Трафик, %</th>
                                    <th style="width: 13%; cursor:pointer;" data-sort-col="bid">Ставка</th>
                                    <th style="width: 13%; cursor:pointer;" data-sort-col="price">Цена</th>
                                    <th style="width: 10%;">Аукцион</th>
                                    <th style="width: 13%;">Обновить</th>
                                </tr>
                                </thead>
                                <tbody>
                                <?php foreach ($rows as $row): ?>
                                    <tr class="keyword-row"
                                        data-keyword="<?php echo htmlspecialchars(mb_strtolower($row['keyword']), ENT_QUOTES, 'UTF-8'); ?>"
                                        data-traffic-auction="<?php echo htmlspecialchars(json_encode($row['traffic_auction'] ?? [], JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8'); ?>">
                                        <td><?php echo (int)$row['id']; ?></td>
                                        <td class="kw-text"
                                            data-text="<?php echo htmlspecialchars($row['keyword'], ENT_QUOTES, 'UTF-8'); ?>">
                                            <?php echo htmlspecialchars($row['keyword'], ENT_QUOTES, 'UTF-8'); ?>
                                        </td>
                                        <td>
                                            <input type="number"
                                                   class="form-control form-control-sm input-inline input-percent"
                                                   value="<?php echo $row['percent'] !== null ? (int)$row['percent'] : ''; ?>"
                                                   data-original="<?php echo $row['percent'] !== null ? (int)$row['percent'] : ''; ?>"
                                                   min="0" max="200" step="1"
                                                   placeholder="—">
                                        </td>
                                        <td>
                                            <input type="number"
                                                   class="form-control form-control-sm input-inline input-bid"
                                                   value="<?php echo $row['bid'] !== null ? number_format($row['bid'], 2, '.', '') : ''; ?>"
                                                   data-original="<?php echo $row['bid'] !== null ? number_format($row['bid'], 2, '.', '') : ''; ?>"
                                                   min="0" step="0.01"
                                                   placeholder="—">
                                        </td>
                                        <td class="td-price" data-price="<?php echo $row['price'] !== null ? number_format($row['price'], 2, '.', '') : ''; ?>">
                                            <?php echo price_fmt($row['price']); ?>
                                        </td>
                                        <td>
                                            <button type="button"
                                                    class="btn btn-sm btn-outline-info btn-auction"
                                                    data-keyword-id="<?php echo (int)$row['id']; ?>"
                                                    data-keyword-text="<?php echo htmlspecialchars($row['keyword'], ENT_QUOTES, 'UTF-8'); ?>"
                                                    data-bs-toggle="modal"
                                                    data-bs-target="#auctionModal">
                                                📊
                                            </button>
                                        </td>
                                        <td>
                                            <button type="button"
                                                    class="btn btn-sm btn-outline-secondary btn-update"
                                                    data-keyword-id="<?php echo (int)$row['id']; ?>"
                                                    disabled>
                                                Обновить
                                            </button>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </div>

    <!-- Модальное окно массового редактирования -->
    <div class="modal fade" id="massEditModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header">
                    <h6 class="modal-title">Массовое изменение ставок</h6>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <p class="text-muted-small mb-2">
                        Изменения будут применены ко всем <strong>видимым</strong> ключам (с учётом фильтра по ключу).
                    </p>
                    <div class="mb-3">
                        <label class="form-label mb-1 text-muted-small">Режим</label><br>
                        <div class="form-check form-check-inline">
                            <input class="form-check-input" type="radio" name="massMode" id="massModeTraffic" value="traffic" checked>
                            <label class="form-check-label" for="massModeTraffic">% трафика</label>
                        </div>
                        <div class="form-check form-check-inline">
                            <input class="form-check-input" type="radio" name="massMode" id="massModeBid" value="bid">
                            <label class="form-check-label" for="massModeBid">Ставка (₽)</label>
                        </div>
                    </div>
                    <div class="mb-2">
                        <label for="massValue" class="form-label mb-1 text-muted-small">Новое значение</label>
                        <input type="number" class="form-control form-control-sm" id="massValue" placeholder="Например, 50">
                    </div>
                    <div class="mb-2" id="massMaxBidContainer" style="display: none;">
                        <label for="massMaxBid" class="form-label mb-1 text-muted-small">Макс. ставка (₽)</label>
                        <input type="number" class="form-control form-control-sm" id="massMaxBid" step="0.01" min="0" placeholder="Например, 100.00">
                        <small class="text-muted">Если ставка по объёму трафика больше этой суммы, будет установлена максимальная ставка</small>
                    </div>
                    <div class="mb-2" id="massAdjustmentContainer" style="display: none;">
                        <label for="massAdjustment" class="form-label mb-1 text-muted-small">Корректировка (₽)</label>
                        <input type="number" class="form-control form-control-sm" id="massAdjustment" step="0.01" placeholder="Например, 5.00">
                        <small class="text-muted">Добавляется к ставке по объёму трафика (может быть отрицательной)</small>
                    </div>
                    <div class="mb-2">
                        <label for="massAutotargetingBid" class="form-label mb-1 text-muted-small">Ставка для автотаргетинга (₽)</label>
                        <input type="number" class="form-control form-control-sm" id="massAutotargetingBid" step="0.01" min="0" placeholder="Например, 50.00">
                        <small class="text-muted">Ставка для ключевых слов с "---autotargeting"</small>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-sm btn-secondary" data-bs-dismiss="modal">Отмена</button>
                    <button type="button" class="btn btn-sm btn-primary" id="massApplyBtn">Применить к видимым</button>
                </div>
            </div>
        </div>
    </div>

    <!-- Модальное окно аукциона -->
    <div class="modal fade" id="auctionModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-lg modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header">
                    <h6 class="modal-title" id="auctionModalTitle">Аукцион по ключевому слову</h6>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div class="table-responsive">
                        <table class="table table-sm table-striped">
                            <thead>
                                <tr>
                                    <th>Трафик, %</th>
                                    <th>Ставка (₽)</th>
                                    <th>Цена клика (₽)</th>
                                </tr>
                            </thead>
                            <tbody id="auctionModalBody">
                                <tr>
                                    <td colspan="3" class="text-center text-muted">Загрузка...</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-sm btn-secondary" data-bs-dismiss="modal">Закрыть</button>
                </div>
            </div>
        </div>
    </div>

</div> <!-- /page-content -->
</div> <!-- /page-wrapper -->

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>

<script>
    (function () {
        const input = document.getElementById('keywordFilter');
        const priceInput = document.getElementById('priceFilterValue');
        const priceOpSelect = document.getElementById('priceFilterOp');
        const searchBlock = document.getElementById('searchBlock');
        const toggleSearchBtn = document.getElementById('toggleSearchBtn');
        const clearSearchBtn = document.getElementById('clearSearchBtn');
        
        // Функция фильтрации
        function applyFilter() {
            const q = input ? input.value.toLowerCase().trim() : '';
            const priceRaw = priceInput ? String(priceInput.value).trim() : '';
            const priceVal = priceRaw ? parseFloat(priceRaw.replace(',', '.')) : null;
            const priceOp = priceOpSelect ? priceOpSelect.value : '';
            const rows = document.querySelectorAll('.keyword-row');
            const groups = document.querySelectorAll('.group-block');

            rows.forEach(row => {
                const kwAttr = row.getAttribute('data-keyword') || '';
                const kwCell = row.querySelector('.kw-text');
                const origText = kwCell ? (kwCell.getAttribute('data-text') || '') : '';

                let match = !q || kwAttr.indexOf(q) !== -1;

                // Числовой фильтр по цене (списываемая цена из td-price data-price)
                if (match && priceVal !== null && !Number.isNaN(priceVal)) {
                    const priceCell = row.querySelector('.td-price');
                    const priceAttr = priceCell ? priceCell.getAttribute('data-price') : null;
                    const rowPrice = priceAttr ? parseFloat(priceAttr.replace(',', '.')) : NaN;

                    if (Number.isNaN(rowPrice)) {
                        match = false;
                    } else {
                        switch (priceOp) {
                            case '>':
                                match = rowPrice > priceVal;
                                break;
                            case '>=':
                                match = rowPrice >= priceVal;
                                break;
                            case '<':
                                match = rowPrice < priceVal;
                                break;
                            case '<=':
                                match = rowPrice <= priceVal;
                                break;
                            case '=':
                                match = rowPrice === priceVal;
                                break;
                            default:
                                match = rowPrice > priceVal;
                        }
                    }
                }
                row.style.display = match ? '' : 'none';

                if (!kwCell) return;

                // Подсветка вхождения в тексте ключа
                if (q && match) {
                    const textLower = origText.toLowerCase();
                    const idx = textLower.indexOf(q);
                    if (idx !== -1) {
                        const before = origText.substring(0, idx);
                        const middle = origText.substring(idx, idx + q.length);
                        const after = origText.substring(idx + q.length);
                        kwCell.innerHTML =
                            before.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;') +
                            '<span class="kw-highlight">' +
                            middle.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;') +
                            '</span>' +
                            after.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
                    } else {
                        kwCell.innerHTML = origText;
                    }
                } else {
                    kwCell.innerHTML = origText;
                }
            });

            // Прячем группы, в которых нет видимых строк
            groups.forEach(group => {
                const visibleRows = group.querySelectorAll('.keyword-row:not([style*="display: none"])');
                group.style.display = visibleRows.length ? '' : 'none';
            });
        }
        
        if (input) {
            input.addEventListener('input', applyFilter);
        }
        if (priceInput) {
            priceInput.addEventListener('input', applyFilter);
        }
        if (priceOpSelect) {
            priceOpSelect.addEventListener('change', applyFilter);
        }
        
        // Кнопка раскрытия/сворачивания блока поиска
        if (toggleSearchBtn && searchBlock) {
            toggleSearchBtn.addEventListener('click', function () {
                const isVisible = searchBlock.style.display !== 'none';
                searchBlock.style.display = isVisible ? 'none' : 'block';
                if (!isVisible && input) {
                    setTimeout(() => input.focus(), 100);
                }
            });
        }
        
        // Кнопка "Очистить"
        if (clearSearchBtn) {
            clearSearchBtn.addEventListener('click', function () {
                if (input) {
                    input.value = '';
                }
                if (priceInput) {
                    priceInput.value = '';
                }
                if (priceOpSelect) {
                    priceOpSelect.value = '>';
                }
                applyFilter();
                if (input) {
                    input.focus();
                }
            });
        }

        // Клик по строке — выделение/снятие выделения (кроме кликов по инпутам/кнопкам)
        document.querySelectorAll('.keyword-row').forEach(row => {
            row.addEventListener('click', function (e) {
                if (e.target.closest('input,button')) return;
                this.classList.toggle('row-selected');
            });
        });

        // Отслеживание изменений и активация кнопки "Обновить"
        function updateRowState(row) {
            const percentInput = row.querySelector('.input-percent');
            const bidInput     = row.querySelector('.input-bid');
            const btn          = row.querySelector('.btn-update');

            if (!btn) return;

            const percentOrig = percentInput ? (percentInput.getAttribute('data-original') || '') : '';
            const bidOrig     = bidInput ? (bidInput.getAttribute('data-original') || '') : '';

            const percentVal = percentInput ? (percentInput.value || '') : '';
            const bidVal     = bidInput ? (bidInput.value || '') : '';

            const dirtyPercent = percentInput && percentVal !== percentOrig;
            const dirtyBid     = bidInput && bidVal !== bidOrig;

            row.dataset.dirtyPercent = dirtyPercent ? '1' : '0';
            row.dataset.dirtyBid     = dirtyBid ? '1' : '0';

            btn.disabled = !(dirtyPercent || dirtyBid);
            
            // Обновляем состояние кнопки "Сохранить все"
            updateMassSaveButton();
        }
        
        // Проверка наличия измененных строк и активация кнопки "Сохранить все"
        function updateMassSaveButton() {
            const massSaveBtn = document.getElementById('massSaveBtn');
            if (!massSaveBtn) return;
            
            // Ищем все строки с активными кнопками "Обновить"
            const changedRows = [];
            document.querySelectorAll('.keyword-row').forEach(row => {
                const btn = row.querySelector('.btn-update');
                if (btn && !btn.disabled) {
                    changedRows.push(row);
                }
            });
            
            massSaveBtn.disabled = changedRows.length === 0;
            if (changedRows.length > 0) {
                massSaveBtn.textContent = `💾 Сохранить все (${changedRows.length})`;
            } else {
                massSaveBtn.textContent = '💾 Сохранить все';
            }
        }

        document.querySelectorAll('.keyword-row').forEach(row => {
            const percentInput = row.querySelector('.input-percent');
            const bidInput     = row.querySelector('.input-bid');

            if (percentInput) {
                percentInput.addEventListener('input', () => updateRowState(row));
            }
            if (bidInput) {
                bidInput.addEventListener('input', () => updateRowState(row));
            }

            updateRowState(row);
        });
        
        // Инициализация состояния кнопки "Сохранить все"
        updateMassSaveButton();
        
        // Функция для обновления одной ставки (вынесена для переиспользования)
        function updateSingleBid(row, onSuccess, onError, maxBidLimit = null) {
            const keywordId = parseInt(row.querySelector('td').textContent) || 0;
            const percentInput = row.querySelector('.input-percent');
            const bidInput = row.querySelector('.input-bid');
            
            const dirtyPercent = row.dataset.dirtyPercent === '1';
            const dirtyBid = row.dataset.dirtyBid === '1';
            
            let mode = null;
            let value = null;
            
            // Если изменен процент трафика, но в поле "Ставка" уже есть значение (установленное с учетом макс. ставки),
            // используем это значение вместо пересчета из массива
            if (dirtyPercent && percentInput && percentInput.value !== '') {
                const bidValue = bidInput ? parseFloat(bidInput.value) : null;
                const bidOriginal = bidInput ? parseFloat(bidInput.getAttribute('data-original') || '0') : 0;
                
                // Если ставка была изменена (отличается от оригинальной), используем её
                // Это означает, что она была установлена с учетом максимальной ставки при массовом применении
                if (bidValue !== null && !isNaN(bidValue) && bidValue > 0 && bidValue !== bidOriginal) {
                    mode = 'bid';
                    value = bidValue;
                } else {
                    // Иначе находим ставку из массива auction_bids
                    const trafficAuctionJson = row.getAttribute('data-traffic-auction');
                    if (trafficAuctionJson) {
                        try {
                            const trafficAuction = JSON.parse(trafficAuctionJson);
                            const targetPercent = parseFloat(percentInput.value);
                            
                            let foundBid = null;
                            let exactMatch = null;
                            let closestGreater = null;
                            
                            if (Array.isArray(trafficAuction) && trafficAuction.length > 0) {
                                for (let i = 0; i < trafficAuction.length; i++) {
                                    const item = trafficAuction[i];
                                    if (!item || typeof item.traffic_volume !== 'number' || typeof item.bid_rubles !== 'number') {
                                        continue;
                                    }
                                    
                                    const tv = item.traffic_volume;
                                    const bid = item.bid_rubles;
                                    
                                    if (tv === targetPercent) {
                                        exactMatch = bid;
                                        break;
                                    }
                                    
                                    if (tv > targetPercent && (closestGreater === null || tv < closestGreater.volume)) {
                                        closestGreater = { volume: tv, bid: bid };
                                    }
                                }
                                
                                if (exactMatch !== null) {
                                    foundBid = exactMatch;
                                } else if (closestGreater !== null) {
                                    foundBid = closestGreater.bid;
                                } else {
                                    let maxBid = null;
                                    for (let i = 0; i < trafficAuction.length; i++) {
                                        const item = trafficAuction[i];
                                        if (item && typeof item.bid_rubles === 'number') {
                                            if (maxBid === null || item.bid_rubles > maxBid) {
                                                maxBid = item.bid_rubles;
                                            }
                                        }
                                    }
                                    foundBid = maxBid;
                                }
                            }
                            
                            if (foundBid !== null && foundBid > 0) {
                                // Применяем ограничение максимальной ставки, если указано
                                if (maxBidLimit !== null && maxBidLimit > 0 && foundBid > maxBidLimit) {
                                    value = maxBidLimit;
                                } else {
                                    value = foundBid;
                                }
                                mode = 'bid';
                                if (bidInput) {
                                    bidInput.value = String(value.toFixed(2));
                                }
                            } else {
                                if (onError) onError('Не удалось найти ставку для ' + targetPercent + '% трафика');
                                return;
                            }
                        } catch (e) {
                            if (onError) onError('Ошибка парсинга данных аукциона');
                            return;
                        }
                    } else {
                        if (onError) onError('Нет данных аукциона для этого ключа');
                        return;
                    }
                }
            } else if (dirtyBid && bidInput && bidInput.value !== '') {
                mode = 'bid';
                value = parseFloat(bidInput.value);
            }
            
            if (!keywordId || mode === null || !value || value <= 0) {
                if (onError) onError('Некорректные данные');
                return;
            }
            
            fetch('keyword_bidder.php', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8'
                },
                body: new URLSearchParams({
                    keywordId: String(keywordId),
                    mode: mode,
                    value: String(value)
                })
            })
                .then(r => r.json())
                .then(data => {
                    if (data && data.ok) {
                        // Обновляем "оригинальные" значения
                        if (dirtyPercent && percentInput) {
                            percentInput.setAttribute('data-original', percentInput.value);
                            if (bidInput) {
                                bidInput.setAttribute('data-original', String(value.toFixed(2)));
                            }
                        }
                        if (dirtyBid && bidInput) {
                            bidInput.setAttribute('data-original', bidInput.value);
                        }
                        updateRowState(row);
                        if (onSuccess) onSuccess();
                    } else {
                        if (onError) onError(data && data.error ? data.error : 'Ошибка обновления');
                    }
                })
                .catch(err => {
                    console.error(err);
                    if (onError) onError('Ошибка сети');
                });
        }
        
        // Кнопка массового сохранения
        const massSaveBtn = document.getElementById('massSaveBtn');
        if (massSaveBtn) {
            massSaveBtn.addEventListener('click', function () {
                if (this.disabled) return;
                
                // Собираем все строки с активными кнопками "Обновить"
                const changedRows = [];
                document.querySelectorAll('.keyword-row').forEach(row => {
                    const btn = row.querySelector('.btn-update');
                    if (btn && !btn.disabled) {
                        changedRows.push(row);
                    }
                });
                
                if (changedRows.length === 0) {
                    alert('Нет измененных ставок для сохранения');
                    return;
                }
                
                // Подтверждение
                if (!confirm(`Сохранить ${changedRows.length} измененных ставок?`)) {
                    return;
                }
                
                // Блокируем кнопку
                this.disabled = true;
                const originalText = this.textContent;
                this.textContent = '⏳ Сохранение...';
                
                let completed = 0;
                let errors = 0;
                const total = changedRows.length;
                
                // Обновляем каждую ставку последовательно
                function processNext(index) {
                    if (index >= changedRows.length) {
                        // Все завершено
                        massSaveBtn.disabled = false;
                        if (errors === 0) {
                            massSaveBtn.textContent = '✅ Сохранено (' + total + ')';
                            setTimeout(() => {
                                massSaveBtn.textContent = originalText;
                                updateMassSaveButton();
                            }, 2000);
                        } else {
                            massSaveBtn.textContent = `⚠️ Сохранено: ${completed}, Ошибок: ${errors}`;
                            setTimeout(() => {
                                massSaveBtn.textContent = originalText;
                                updateMassSaveButton();
                            }, 3000);
                        }
                        return;
                    }
                    
                    const row = changedRows[index];
                    massSaveBtn.textContent = `⏳ Сохранение... (${completed + 1}/${total})`;
                    
                    updateSingleBid(
                        row,
                        () => {
                            // Успех
                            completed++;
                            processNext(index + 1);
                        },
                        (error) => {
                            // Ошибка
                            errors++;
                            console.error('Ошибка обновления ставки:', error);
                            processNext(index + 1);
                        }
                    );
                }
                
                // Начинаем обработку
                processNext(0);
            });
        }

        // Сортировка по колонкам в пределах каждой группы
        document.querySelectorAll('.group-block').forEach(group => {
            const table = group.querySelector('table');
            if (!table) return;
            const tbody = table.querySelector('tbody');
            const headers = table.querySelectorAll('th[data-sort-col]');

            headers.forEach(th => {
                th.addEventListener('click', function () {
                    const col = this.getAttribute('data-sort-col');
                    const rows = Array.from(tbody.querySelectorAll('tr.keyword-row'));
                    const currentDir = this.getAttribute('data-sort-dir') || 'asc';
                    const dir = currentDir === 'asc' ? 'desc' : 'asc';
                    this.setAttribute('data-sort-dir', dir);

                    rows.sort((a, b) => {
                        let aVal = 0, bVal = 0;
                        switch (col) {
                            case 'id':
                                aVal = parseInt(a.children[0].textContent) || 0;
                                bVal = parseInt(b.children[0].textContent) || 0;
                                break;
                            case 'keyword':
                                aVal = (a.children[1].textContent || '').toLowerCase();
                                bVal = (b.children[1].textContent || '').toLowerCase();
                                return dir === 'asc' ? aVal.localeCompare(bVal, 'ru') : bVal.localeCompare(aVal, 'ru');
                            case 'percent':
                                aVal = parseFloat(a.querySelector('.input-percent')?.value || '0') || 0;
                                bVal = parseFloat(b.querySelector('.input-percent')?.value || '0') || 0;
                                break;
                            case 'bid':
                                aVal = parseFloat(a.querySelector('.input-bid')?.value || '0') || 0;
                                bVal = parseFloat(b.querySelector('.input-bid')?.value || '0') || 0;
                                break;
                            case 'price':
                                aVal = parseFloat(a.querySelector('.td-price')?.getAttribute('data-price') || '0') || 0;
                                bVal = parseFloat(b.querySelector('.td-price')?.getAttribute('data-price') || '0') || 0;
                                break;
                        }
                        return dir === 'asc' ? aVal - bVal : bVal - aVal;
                    });

                    rows.forEach(r => tbody.appendChild(r));
                });
            });
        });

        // Экспорт видимых ключей в TXT с учётом текущего фильтра/сортировки
        const exportLink = document.getElementById('exportTxtLink');
        if (exportLink) {
            exportLink.addEventListener('click', function (e) {
                e.preventDefault();
                const container = document.querySelector('.container-fluid[data-campaign-id]');
                const campaignId = container ? container.getAttribute('data-campaign-id') : 'campaign';

                const lines = [];
                document.querySelectorAll('.group-block').forEach(group => {
                    if (group.style.display === 'none' || group.classList.contains('collapsed-group')) return;
                    const rows = group.querySelectorAll('.keyword-row');
                    rows.forEach(row => {
                        if (row.style.display === 'none') return;
                        const kwCell = row.querySelector('.kw-text');
                        if (!kwCell) return;
                        const text = (kwCell.getAttribute('data-text') || kwCell.textContent || '').trim();
                        if (text) {
                            lines.push(text);
                        }
                    });
                });

                if (!lines.length) {
                    return;
                }

                const blob = new Blob([lines.join('\n')], {type: 'text/plain;charset=utf-8'});
                const url = URL.createObjectURL(blob);
                const a = document.createElement('a');
                a.href = url;
                a.download = `keywords_${campaignId}.txt`;
                document.body.appendChild(a);
                a.click();
                document.body.removeChild(a);
                URL.revokeObjectURL(url);
            });
        }

        // Массовое изменение ставок/трафика
        const massLink = document.getElementById('massEditLink');
        const massModalEl = document.getElementById('massEditModal');
        const massValueInput = document.getElementById('massValue');
        const massMaxBidInput = document.getElementById('massMaxBid');
        const massMaxBidContainer = document.getElementById('massMaxBidContainer');
        const massAdjustmentInput = document.getElementById('massAdjustment');
        const massAdjustmentContainer = document.getElementById('massAdjustmentContainer');
        const massAutotargetingBidInput = document.getElementById('massAutotargetingBid');
        const massApplyBtn = document.getElementById('massApplyBtn');

        let massModal;
        if (massModalEl) {
            massModal = new bootstrap.Modal(massModalEl);
        }

        // Показываем/скрываем поля в зависимости от режима
        document.querySelectorAll('input[name="massMode"]').forEach(radio => {
            radio.addEventListener('change', function () {
                if (massMaxBidContainer) {
                    massMaxBidContainer.style.display = this.value === 'traffic' ? 'block' : 'none';
                }
                if (massAdjustmentContainer) {
                    massAdjustmentContainer.style.display = this.value === 'traffic' ? 'block' : 'none';
                }
            });
        });

        if (massLink && massModal) {
            massLink.addEventListener('click', function (e) {
                e.preventDefault();
                massValueInput.value = '';
                if (massMaxBidInput) {
                    massMaxBidInput.value = '';
                }
                if (massAutotargetingBidInput) {
                    massAutotargetingBidInput.value = '';
                }
                if (massAdjustmentInput) {
                    massAdjustmentInput.value = '';
                }
                // Показываем/скрываем поля в зависимости от текущего режима
                const currentMode = document.querySelector('input[name="massMode"]:checked')?.value || 'traffic';
                if (massMaxBidContainer) {
                    massMaxBidContainer.style.display = currentMode === 'traffic' ? 'block' : 'none';
                }
                if (massAdjustmentContainer) {
                    massAdjustmentContainer.style.display = currentMode === 'traffic' ? 'block' : 'none';
                }
                massModal.show();
            });
        }

        if (massApplyBtn && massModal) {
            massApplyBtn.addEventListener('click', function () {
                const rawVal = massValueInput.value.trim();
                const val = parseFloat(rawVal.replace(',', '.'));
                if (!rawVal || isNaN(val) || val <= 0) {
                    return;
                }
                const mode = (document.querySelector('input[name="massMode"]:checked')?.value || 'traffic');
                
                // Получаем максимальную ставку для режима трафика
                let maxBidLimit = null;
                if (mode === 'traffic' && massMaxBidInput) {
                    const maxBidRaw = massMaxBidInput.value.trim();
                    if (maxBidRaw) {
                        const maxBidVal = parseFloat(maxBidRaw.replace(',', '.'));
                        if (!isNaN(maxBidVal) && maxBidVal > 0) {
                            maxBidLimit = maxBidVal;
                        }
                    }
                }
                
                // Получаем корректировку для режима трафика
                let adjustment = 0;
                if (mode === 'traffic' && massAdjustmentInput) {
                    const adjustmentRaw = massAdjustmentInput.value.trim();
                    if (adjustmentRaw) {
                        const adjustmentVal = parseFloat(adjustmentRaw.replace(',', '.'));
                        if (!isNaN(adjustmentVal)) {
                            adjustment = adjustmentVal;
                        }
                    }
                }
                
                // Получаем ставку для автотаргетинга
                let autotargetingBid = null;
                if (massAutotargetingBidInput) {
                    const autotargetingBidRaw = massAutotargetingBidInput.value.trim();
                    if (autotargetingBidRaw) {
                        const autotargetingBidVal = parseFloat(autotargetingBidRaw.replace(',', '.'));
                        if (!isNaN(autotargetingBidVal) && autotargetingBidVal > 0) {
                            autotargetingBid = autotargetingBidVal;
                        }
                    }
                }

                document.querySelectorAll('.group-block').forEach(group => {
                    if (group.style.display === 'none' || group.classList.contains('collapsed-group')) return;
                    const rows = group.querySelectorAll('.keyword-row');
                    rows.forEach(row => {
                        if (row.style.display === 'none') return;
                        
                        // Проверяем, является ли ключ автотаргетингом
                        const kwCell = row.querySelector('.kw-text');
                        const keywordText = kwCell ? (kwCell.getAttribute('data-text') || kwCell.textContent || '').trim() : '';
                        const isAutotargeting = keywordText.toLowerCase().indexOf('---autotargeting') !== -1;
                        
                        // Если это автотаргетинг и указана ставка для него - применяем её
                        if (isAutotargeting && autotargetingBid !== null && autotargetingBid > 0) {
                            const bidInput = row.querySelector('.input-bid');
                            if (bidInput) {
                                bidInput.value = String(autotargetingBid.toFixed(2));
                            }
                            // Для автотаргетинга не устанавливаем процент трафика
                            updateRowState(row);
                            return;
                        }
                        
                        if (mode === 'traffic') {
                            const percentInput = row.querySelector('.input-percent');
                            if (percentInput) {
                                percentInput.value = String(val);
                                
                                // Находим ставку по объему трафика и применяем корректировку/лимит
                                const trafficAuctionJson = row.getAttribute('data-traffic-auction');
                                let foundBid = null;
                                
                                if (trafficAuctionJson) {
                                    try {
                                        const trafficAuction = JSON.parse(trafficAuctionJson);
                                        const targetPercent = val;
                                        
                                        let exactMatch = null;
                                        let closestGreater = null;
                                        
                                        if (Array.isArray(trafficAuction) && trafficAuction.length > 0) {
                                            for (let i = 0; i < trafficAuction.length; i++) {
                                                const item = trafficAuction[i];
                                                if (!item || typeof item.traffic_volume !== 'number' || typeof item.bid_rubles !== 'number') {
                                                    continue;
                                                }
                                                
                                                const tv = item.traffic_volume;
                                                const bid = item.bid_rubles;
                                                
                                                if (tv === targetPercent) {
                                                    exactMatch = bid;
                                                    break;
                                                }
                                                
                                                if (tv > targetPercent && (closestGreater === null || tv < closestGreater.volume)) {
                                                    closestGreater = { volume: tv, bid: bid };
                                                }
                                            }
                                            
                                            if (exactMatch !== null) {
                                                foundBid = exactMatch;
                                            } else if (closestGreater !== null) {
                                                foundBid = closestGreater.bid;
                                            } else {
                                                let maxBid = null;
                                                for (let i = 0; i < trafficAuction.length; i++) {
                                                    const item = trafficAuction[i];
                                                    if (item && typeof item.bid_rubles === 'number') {
                                                        if (maxBid === null || item.bid_rubles > maxBid) {
                                                            maxBid = item.bid_rubles;
                                                        }
                                                    }
                                                }
                                                foundBid = maxBid;
                                            }
                                        }
                                    } catch (e) {
                                        // При ошибке парсинга просто не используем foundBid и перейдём к фолбэку
                                        foundBid = null;
                                    }
                                }

                                // Базовая ставка: сначала из аукциона, если есть, иначе из текущей/оригинальной ставки
                                let baseBid = null;
                                if (foundBid !== null && foundBid > 0) {
                                    baseBid = foundBid;
                                } else {
                                    const bidInput = row.querySelector('.input-bid');
                                    if (bidInput) {
                                        let current = parseFloat(String(bidInput.value).replace(',', '.')) || 0;
                                        if (!current) {
                                            const origRaw = bidInput.getAttribute('data-original') || '0';
                                            const orig = parseFloat(String(origRaw).replace(',', '.')) || 0;
                                            current = orig;
                                        }
                                        if (current > 0) {
                                            baseBid = current;
                                        }
                                    }
                                }

                                // Если так и не нашли базовую ставку — используем дефолт 13₽,
                                // чтобы такие ключи было легко найти и поправить.
                                if (baseBid === null || baseBid <= 0) {
                                    baseBid = 13;
                                }

                                // Применяем корректировку к базовой ставке
                                let finalBid = baseBid + adjustment;
                                
                                // Применяем ограничение максимальной ставки (если указано)
                                if (maxBidLimit !== null && maxBidLimit > 0 && finalBid > maxBidLimit) {
                                    finalBid = maxBidLimit;
                                }
                                
                                // Не позволяем ставке быть отрицательной или нулевой
                                if (finalBid <= 0) {
                                    finalBid = 0.01; // Минимальная ставка
                                }
                                
                                const bidInput = row.querySelector('.input-bid');
                                if (bidInput) {
                                    bidInput.value = String(finalBid.toFixed(2));
                                }
                            }
                        } else if (mode === 'bid') {
                            // Для автотаргетинга используем специальную ставку, если указана
                            if (isAutotargeting && autotargetingBid !== null && autotargetingBid > 0) {
                                const bidInput = row.querySelector('.input-bid');
                                if (bidInput) {
                                    bidInput.value = String(autotargetingBid.toFixed(2));
                                }
                            } else {
                                const bidInput = row.querySelector('.input-bid');
                                if (bidInput) {
                                    bidInput.value = String(val.toFixed(2));
                                }
                            }
                        }
                        updateRowState(row);
                    });
                });

                massModal.hide();
            });
        }

        // Обновление ставки по кнопке "Обновить"
        document.querySelectorAll('.btn-update').forEach(btn => {
            btn.addEventListener('click', function () {
                const row = this.closest('.keyword-row');
                if (!row) return;
                
                this.disabled = true;
                const originalText = this.textContent;
                this.textContent = '...';
                
                updateSingleBid(
                    row,
                    () => {
                        // Успех
                        this.textContent = 'OK';
                        setTimeout(() => {
                            this.textContent = originalText;
                            updateMassSaveButton();
                        }, 1000);
                    },
                    (error) => {
                        // Ошибка
                        this.disabled = false;
                        this.textContent = 'Ошибка';
                        alert('Ошибка обновления ставки: ' + error);
                        setTimeout(() => {
                            this.textContent = originalText;
                        }, 2000);
                    }
                );
            });
        });

        // Кнопки аукциона - открытие попапа с таблицей ставок
        const auctionModal = document.getElementById('auctionModal');
        const auctionModalTitle = document.getElementById('auctionModalTitle');
        const auctionModalBody = document.getElementById('auctionModalBody');
        
        document.querySelectorAll('.btn-auction').forEach(btn => {
            btn.addEventListener('click', function () {
                const row = this.closest('.keyword-row');
                if (!row) return;
                
                const keywordId = this.getAttribute('data-keyword-id');
                const keywordText = this.getAttribute('data-keyword-text') || '';
                const trafficAuctionJson = row.getAttribute('data-traffic-auction');
                
                // Обновляем заголовок
                if (auctionModalTitle) {
                    auctionModalTitle.textContent = 'Аукцион: ' + keywordText + ' (ID: ' + keywordId + ')';
                }
                
                // Очищаем таблицу
                if (auctionModalBody) {
                    auctionModalBody.innerHTML = '<tr><td colspan="3" class="text-center text-muted">Загрузка...</td></tr>';
                }
                
                // Парсим данные аукциона
                try {
                    const trafficAuction = JSON.parse(trafficAuctionJson || '[]');
                    
                    if (!Array.isArray(trafficAuction) || trafficAuction.length === 0) {
                        if (auctionModalBody) {
                            auctionModalBody.innerHTML = '<tr><td colspan="3" class="text-center text-muted">Данные аукциона отсутствуют</td></tr>';
                        }
                        return;
                    }
                    
                    // Сортируем по убыванию трафика для удобства просмотра
                    const sorted = [...trafficAuction].sort((a, b) => {
                        const volA = a.traffic_volume || 0;
                        const volB = b.traffic_volume || 0;
                        return volB - volA;
                    });
                    
                    // Заполняем таблицу
                    if (auctionModalBody) {
                        auctionModalBody.innerHTML = sorted.map(item => {
                            const traffic = item.traffic_volume !== null && item.traffic_volume !== undefined ? item.traffic_volume : '—';
                            const bid = item.bid_rubles !== null && item.bid_rubles !== undefined ? 
                                parseFloat(item.bid_rubles).toFixed(2) : '—';
                            const price = item.price_rubles !== null && item.price_rubles !== undefined ? 
                                parseFloat(item.price_rubles).toFixed(2) : '—';
                            
                            return `<tr>
                                <td>${traffic}</td>
                                <td>${bid !== '—' ? bid + '₽' : bid}</td>
                                <td>${price !== '—' ? price + '₽' : price}</td>
                            </tr>`;
                        }).join('');
                    }
                } catch (e) {
                    console.error('Ошибка парсинга данных аукциона:', e);
                    if (auctionModalBody) {
                        auctionModalBody.innerHTML = '<tr><td colspan="3" class="text-center text-danger">Ошибка загрузки данных</td></tr>';
                    }
                }
            });
        });

        // Свернуть / развернуть группы
        document.querySelectorAll('.btn-toggle-group').forEach(btn => {
            btn.addEventListener('click', function () {
                const group = this.closest('.group-block');
                if (!group) return;
                const collapsed = group.classList.toggle('collapsed-group');
                this.textContent = collapsed ? 'Развернуть' : 'Свернуть';
            });
        });

        // Кнопка "Свернуть все" / "Развернуть все"
        const toggleAllBtn = document.getElementById('toggleAllGroupsBtn');
        if (toggleAllBtn) {
            toggleAllBtn.addEventListener('click', function () {
                const allGroups = document.querySelectorAll('.group-block');
                if (allGroups.length === 0) return;

                // Определяем текущее состояние: если хотя бы одна группа развернута, считаем что нужно свернуть все
                let hasExpanded = false;
                allGroups.forEach(group => {
                    if (!group.classList.contains('collapsed-group')) {
                        hasExpanded = true;
                    }
                });

                // Сворачиваем или разворачиваем все группы
                allGroups.forEach(group => {
                    if (hasExpanded) {
                        // Сворачиваем все
                        group.classList.add('collapsed-group');
                        const btn = group.querySelector('.btn-toggle-group');
                        if (btn) {
                            btn.textContent = 'Развернуть';
                        }
                    } else {
                        // Разворачиваем все
                        group.classList.remove('collapsed-group');
                        const btn = group.querySelector('.btn-toggle-group');
                        if (btn) {
                            btn.textContent = 'Свернуть';
                        }
                    }
                });

                // Меняем текст кнопки
                this.textContent = hasExpanded ? 'Развернуть все' : 'Свернуть все';
            });
        }
    })();
</script>

</body>
</html>
