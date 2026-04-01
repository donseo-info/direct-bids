<?php
require_once 'YandexDirectAPI.php';

// Токен берём из общего config.php
$config = require __DIR__ . '/config.php';
$token = $config['yandex_direct']['token'] ?? null;
$keywordId = 56632034409;

$directBids = new YandexDirectBids($token, null, false);

$allFields = ['KeywordId','CampaignId','AdGroupId','Bid','ContextBid','StrategyPriority','CompetitorsBids','SearchPrices','MinSearchPrice','CurrentSearchPrice','AuctionBids'];
$bidsResponse = $directBids->getBidsByKeywords($keywordId, $allFields);

if ($bidsResponse === false) {
    die("Ошибка Bids API: " . $directBids->getLastError());
}

$formattedBids = $directBids->formatBids($bidsResponse);
if (empty($formattedBids)) die("Нет данных");

$data = $formattedBids[0];

$keywordText = 'ID: ' . $keywordId;

class KeywordsAPI {
    private $token;
    private $clientLogin;
    
    public function __construct($token, $clientLogin = null) {
        $this->token = $token;
        $this->clientLogin = $clientLogin;
    }
    
    public function getKeyword($keywordId) {
        $url = 'https://api.direct.yandex.com/json/v5/keywords';
        
        $requestBody = [
            'method' => 'get',
            'params' => [
                'SelectionCriteria' => ['Ids' => [$keywordId]],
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
        
        if (isset($result['result']['Keywords'][0]['Keyword'])) {
            return $result['result']['Keywords'][0]['Keyword'];
        }
        
        return null;
    }
}

$kwAPI = new KeywordsAPI($token);
$kwText = $kwAPI->getKeyword($keywordId);
if ($kwText) $keywordText = $kwText;

$fieldNames = ['KeywordId','AdGroupId','CampaignId','StrategyPriority'];
$searchFieldNames = ['Bid','AuctionBids'];
$networkFieldNames = ['Bid','Coverage'];

$keywordBidsResponse = $directBids->getKeywordBids($keywordId, $fieldNames, $searchFieldNames, $networkFieldNames);
$formattedKeywordBids = [];

if ($keywordBidsResponse !== false) {
    $formattedKeywordBids = $directBids->formatKeywordBids($keywordBidsResponse);
    if (!empty($formattedKeywordBids)) {
        $keywordBidsData = $formattedKeywordBids[0];
        if (isset($keywordBidsData['search']['auction_bids'])) {
            $data['traffic_auction'] = $keywordBidsData['search']['auction_bids'];
        }
    }
}

function price($v) {
    return $v ? number_format($v, 1, '.', '').'₽' : '—';
}

$yourBid = $data['bid_rubles'] ?? 0;
$currentPrice = $data['current_search_price_rubles'] ?? 0;

$currentPos = null;
if ($yourBid && !empty($data['auction_bids'])) {
    foreach ($data['auction_bids'] as $a) {
        if ($yourBid >= $a['bid_rubles']) {
            $currentPos = $a['position'];
            break;
        }
    }
}

$realPrice = null;
$realTraffic = null;
if (!empty($data['traffic_auction'])) {
    foreach ($data['traffic_auction'] as $ta) {
        if ($yourBid >= $ta['bid_rubles']) {
            $realPrice = $ta['price_rubles'];
            $realTraffic = $ta['traffic_volume'];
            break;
        }
    }
}

$recommendations = [];
$currentPosIndex = null;
$realPriceValue = $realPrice ?? $currentPrice;

if ($currentPos && !empty($data['auction_bids'])) {
    foreach ($data['auction_bids'] as $idx => $ab) {
        if ($ab['position'] === $currentPos) {
            $currentPosIndex = $idx;
            break;
        }
    }
}

if ($currentPosIndex !== null && $currentPosIndex > 0 && !empty($data['auction_bids'])) {
    $nextPos = $data['auction_bids'][$currentPosIndex - 1];
    $needIncrease = $nextPos['bid_rubles'] - $yourBid;
    
    $nextRealPrice = null;
    if (!empty($data['traffic_auction'])) {
        foreach ($data['traffic_auction'] as $ta) {
            if ($nextPos['bid_rubles'] <= $ta['bid_rubles']) {
                $nextRealPrice = $ta['price_rubles'];
                break;
            }
        }
    }
    
    $priceIncrease = $nextRealPrice ? ($nextRealPrice - $realPriceValue) : null;
    
    $recommendations[] = [
        'type' => 'increase',
        'title' => 'Поднять на ' . $nextPos['position'],
        'action' => '+' . price($needIncrease),
        'result' => ($priceIncrease ? 'Цена клика +' . price($priceIncrease) : 'Выше позиция'),
        'color' => 'blue'
    ];
}

if ($currentPosIndex !== null && !empty($data['auction_bids'])) {
    $currentPosData = $data['auction_bids'][$currentPosIndex];
    $minBidForPos = $currentPosData['bid_rubles'];
    $canReduce = $yourBid - $minBidForPos;
    
    if ($canReduce > 5) {
        $recommendations[] = [
            'type' => 'optimize',
            'title' => 'Оптимизация',
            'action' => '-' . price($canReduce),
            'result' => 'Без потери позиции',
            'color' => 'purple'
        ];
    }
}

if ($currentPosIndex !== null && ($currentPosIndex + 1) < count($data['auction_bids'])) {
    $lowerPos = $data['auction_bids'][$currentPosIndex + 1];
    $canDecrease = $yourBid - $lowerPos['bid_rubles'];
    
    $lowerRealPrice = null;
    $lowerTraffic = null;
    if (!empty($data['traffic_auction'])) {
        foreach ($data['traffic_auction'] as $ta) {
            if ($ta['bid_rubles'] <= $lowerPos['bid_rubles'] && $ta['bid_rubles'] >= ($lowerPos['bid_rubles'] - 5)) {
                $lowerRealPrice = $ta['price_rubles'];
                $lowerTraffic = $ta['traffic_volume'];
                break;
            }
        }
    }
    
    $priceSavings = ($lowerRealPrice && $realPriceValue) ? ($realPriceValue - $lowerRealPrice) : null;
    
    if ($canDecrease > 3 && $priceSavings > 1) {
        $recommendations[] = [
            'type' => 'decrease',
            'title' => 'Экономия ' . $lowerPos['position'],
            'action' => '-' . price($canDecrease),
            'result' => 'Экономия ' . price($priceSavings) . ' за клик',
            'color' => 'green'
        ];
    }
}
?>
<!DOCTYPE html>
<html lang="ru">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?php echo htmlspecialchars($keywordText); ?></title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
<style>
:root{
--bg:#0f172a;
--card:#1e293b;
--border:#334155;
--text:#f1f5f9;
--muted:#94a3b8;
--blue:#3b82f6;
--green:#10b981;
--purple:#8b5cf6;
--orange:#f97316;
--red:#ef4444;
}
body{background:var(--bg);color:var(--text);font-family:'Inter',-apple-system,sans-serif;font-size:13px}
.top-bar{background:var(--card);border-bottom:1px solid var(--border);padding:0.75rem 0}
.card{background:var(--card);border:1px solid var(--border);border-radius:6px}
.card-header{background:transparent;border-bottom:1px solid var(--border);padding:0.75rem 1rem;font-weight:600;font-size:12px;color:var(--text)}
.card-body{background:var(--bg)}
.all-in-one{display:flex;gap:0.75rem;padding:0.6rem 1rem;background:var(--card);border:1px solid var(--border);border-radius:6px;align-items:center;flex-wrap:wrap;margin-bottom:1rem}
.metric-mini{display:flex;align-items:center;gap:0.5rem;padding:0.4rem 0.75rem;background:rgba(255,255,255,0.02);border-radius:4px}
.metric-mini-label{color:var(--muted);font-size:10px;white-space:nowrap}
.metric-mini-value{font-weight:700;font-size:13px;color:var(--text)}
.rec-mini{display:flex;align-items:center;gap:0.4rem;padding:0.4rem 0.75rem;background:rgba(255,255,255,0.02);border-radius:4px;font-size:11px;border-left:2px solid}
.rec-mini.blue{border-left-color:var(--blue)}
.rec-mini.green{border-left-color:var(--green)}
.rec-mini.purple{border-left-color:var(--purple)}
.rec-mini strong{font-weight:600;color:var(--text)}
.rec-mini small{color:var(--muted);font-size:10px}
.mini-block{padding:0.4rem 0.75rem;background:rgba(255,255,255,0.02);border-radius:4px;text-align:center}
.mini-block-label{color:var(--muted);font-size:9px;margin-bottom:0.125rem}
.mini-block-value{font-weight:700;font-size:12px;color:var(--text)}
.comp-mini{padding:0.4rem 0.75rem;background:rgba(255,255,255,0.02);border-radius:4px;display:flex;align-items:center;gap:0.5rem;font-size:11px}
.comp-mini-pos{color:var(--muted);font-size:10px}
.comp-mini-value{font-weight:600;color:var(--text)}
.comp-mini-diff{font-size:9px}
.table{color:var(--text);font-size:12px;margin-bottom:0}
.table thead th{background:var(--bg);color:var(--muted);font-weight:600;font-size:10px;text-transform:uppercase;padding:0.6rem 0.75rem;border-bottom:1px solid var(--border)}
.table tbody td{padding:0.6rem 0.75rem;border-bottom:1px solid var(--border);background:var(--card);color:var(--text)}
.table tbody tr:last-child td{border-bottom:none}
.table tbody tr:hover td{background:rgba(255,255,255,0.02)}
.pos-badge{font-family:monospace;font-size:10px;font-weight:700;padding:0.25rem 0.5rem;border-radius:3px;display:inline-block}
.pos-premium{background:rgba(249,115,22,0.15);color:var(--orange);border:1px solid rgba(249,115,22,0.3)}
.pos-guarantee{background:rgba(59,130,246,0.15);color:var(--blue);border:1px solid rgba(59,130,246,0.3)}
.current-row td{background:rgba(16,185,129,0.08)!important}
.text-success{color:var(--green)}
.text-up{color:var(--green)}
.text-down{color:var(--red)}
.text-muted{color:var(--muted)}
.slider-container{max-width:800px;margin:0 auto}
.slider-output{display:flex;justify-content:space-between;margin-bottom:2rem;gap:2rem}
.slider-value{text-align:center}
.slider-label{color:var(--muted);font-size:11px;margin-bottom:0.5rem}
.slider-number{font-size:28px;font-weight:700;color:var(--text)}
.slider-input{position:relative;padding:1rem 0}
input[type="range"]{width:100%;height:6px;background:var(--border);border-radius:3px;outline:none;-webkit-appearance:none}
input[type="range"]::-webkit-slider-thumb{-webkit-appearance:none;appearance:none;width:18px;height:18px;background:var(--blue);border-radius:50%;cursor:pointer;border:2px solid var(--card)}
input[type="range"]::-moz-range-thumb{width:18px;height:18px;background:var(--blue);border-radius:50%;cursor:pointer;border:2px solid var(--card)}
input[type="range"]::-webkit-slider-thumb:hover{background:var(--green)}
input[type="range"]::-moz-range-thumb:hover{background:var(--green)}
.slider-marks{display:flex;justify-content:space-between;margin-top:0.5rem;color:var(--muted);font-size:10px}
</style>
</head>
<body>

<div class="top-bar">
<div class="container-fluid">
<div class="d-flex justify-content-between align-items-center">
<h5 class="mb-0"><?php echo htmlspecialchars($keywordText); ?></h5>
<span style="color:var(--muted);font-size:13px">ID: <?php echo $keywordId; ?> · Кампания: <?php echo $data['campaign_id']; ?> · Группа: <?php echo $data['adgroup_id']; ?></span>
</div>
</div>
</div>

<div class="container-fluid py-4">

<!-- ВСЁ В ОДНУ СТРОКУ -->
<div class="all-in-one">
<!-- Метрики -->
<div class="metric-mini">
<span class="metric-mini-label">Ставка</span>
<span class="metric-mini-value"><?php echo price($yourBid); ?></span>
</div>
<div class="metric-mini">
<span class="metric-mini-label">Цена</span>
<span class="metric-mini-value text-success"><?php echo $realPrice ? price($realPrice) : price($currentPrice); ?></span>
</div>
<div class="metric-mini">
<span class="metric-mini-label">Позиция</span>
<span class="metric-mini-value"><?php echo $currentPos ?? '—'; ?></span>
</div>
<div class="metric-mini">
<span class="metric-mini-label">Трафик</span>
<span class="metric-mini-value"><?php echo $realTraffic ? $realTraffic.'%' : '—'; ?></span>
</div>

<div style="width:1px;height:20px;background:var(--border);margin:0 0.25rem"></div>

<!-- Рекомендации -->
<?php foreach ($recommendations as $rec): ?>
<div class="rec-mini <?php echo $rec['color']; ?>">
<span><?php echo $rec['title']; ?></span>
<strong><?php echo $rec['action']; ?></strong>
<small><?php echo $rec['result']; ?></small>
</div>
<?php endforeach; ?>

<div style="width:1px;height:20px;background:var(--border);margin:0 0.25rem"></div>

<!-- Блоки входа -->
<?php 
$labels = ['PREMIUMFIRST'=>'1 место премиум','PREMIUMBLOCK'=>'Топ-4 премиум','FOOTERFIRST'=>'1 место гарант','FOOTERBLOCK'=>'Гарантия'];
foreach ($data['search_prices'] as $sp): 
$label = $labels[$sp['position']] ?? $sp['position'];
?>
<div class="mini-block">
<div class="mini-block-label"><?php echo $label; ?></div>
<div class="mini-block-value"><?php echo price($sp['price_rubles']); ?></div>
</div>
<?php endforeach; ?>

<div style="width:1px;height:20px;background:var(--border);margin:0 0.25rem"></div>

<!-- Конкуренты -->
<?php foreach (array_slice($data['competitors_bids'], 0, 4) as $i => $cb): 
$diff = $yourBid - $cb;
?>
<div class="comp-mini">
<span class="comp-mini-pos"><?php echo ($i+1); ?>м</span>
<strong class="comp-mini-value"><?php echo price($cb); ?></strong>
<?php if ($diff > 0): ?>
<small class="comp-mini-diff text-up">+<?php echo price($diff); ?></small>
<?php elseif ($diff < 0): ?>
<small class="comp-mini-diff text-down"><?php echo price($diff); ?></small>
<?php endif; ?>
</div>
<?php endforeach; ?>
</div>

<!-- СЛАЙДЕР ТРАФИКА -->
<?php if (!empty($data['traffic_auction'])): ?>
<div class="card mb-3">
<div class="card-header">
Прогноз ставки и цены
<button type="button" class="btn btn-sm btn-outline-secondary float-end" onclick="document.getElementById('debugData').style.display = document.getElementById('debugData').style.display === 'none' ? 'block' : 'none'">Показать данные API</button>
</div>
<div class="card-body" style="padding:1.5rem">
<div class="slider-container">
<div class="slider-output">
<div class="slider-value">
<div class="slider-label">Трафик</div>
<div class="slider-number" id="trafficValue"><?php echo $realTraffic ?? 75; ?>%</div>
</div>
<div class="slider-value">
<div class="slider-label">Нужна ставка</div>
<div class="slider-number" id="bidValue"><?php echo price($realPrice ? ($data['traffic_auction'][0]['bid_rubles'] ?? 0) : 0); ?></div>
</div>
<div class="slider-value">
<div class="slider-label">Цена клика</div>
<div class="slider-number text-success" id="priceValue"><?php echo price($realPrice ?? 0); ?></div>
</div>
</div>
<div class="slider-input">
<input type="range" id="trafficSlider" min="5" max="139" value="<?php echo $realTraffic ?? 75; ?>" step="1">
<div class="slider-marks">
<span>5%</span>
<span>50%</span>
<span>100%</span>
<span>139%</span>
</div>
</div>

<!-- Отладочные данные -->
<div id="debugData" style="display:none;margin-top:1rem;padding:1rem;background:rgba(0,0,0,0.2);border-radius:6px;font-size:11px;max-height:300px;overflow-y:auto">
<strong>Данные от API (<?php echo count($data['traffic_auction']); ?> точек):</strong>
<table style="width:100%;margin-top:0.5rem;color:var(--text)">
<tr style="color:var(--muted)"><th>Трафик</th><th>Ставка</th><th>Цена</th></tr>
<?php foreach ($data['traffic_auction'] as $ta): ?>
<tr>
<td><?php echo $ta['traffic_volume']; ?>%</td>
<td><?php echo price($ta['bid_rubles']); ?></td>
<td><?php echo price($ta['price_rubles']); ?></td>
</tr>
<?php endforeach; ?>
</table>
</div>
</div>
</div>
</div>
<?php endif; ?>

<div class="row g-3">

<!-- Позиции -->
<div class="col-lg-6">
<div class="card">
<div class="card-header">Позиции в аукционе</div>
<div class="card-body p-0">
<table class="table">
<thead>
<tr>
<th style="width:20%">Поз.</th>
<th style="width:30%">Ставка</th>
<th style="width:30%">Мин. цена</th>
<th style="width:20%"></th>
</tr>
</thead>
<tbody>
<?php if (!empty($data['auction_bids'])):
foreach ($data['auction_bids'] as $a): 
$isCurrent = ($a['position'] === $currentPos);
$isPremium = (strpos($a['position'], 'P1') === 0);
?>
<tr class="<?php echo $isCurrent ? 'current-row' : ''; ?>">
<td><span class="pos-badge <?php echo $isPremium ? 'pos-premium' : 'pos-guarantee'; ?>"><?php echo $a['position']; ?></span></td>
<td><strong><?php echo price($a['bid_rubles']); ?></strong></td>
<td style="color:var(--muted)"><?php echo price($a['price_rubles']); ?></td>
<td class="text-end">
<?php if ($isCurrent): ?>
<span style="color:var(--green);font-size:11px;font-weight:600">ВЫ</span>
<?php elseif ($yourBid >= $a['bid_rubles']): ?>
<span style="color:var(--green)">✓</span>
<?php else: ?>
<span style="color:var(--muted);font-size:11px">+<?php echo price($a['bid_rubles'] - $yourBid); ?></span>
<?php endif; ?>
</td>
</tr>
<?php endforeach; endif; ?>
</tbody>
</table>
</div>
</div>
</div>

<!-- Прогноз трафика -->
<div class="col-lg-6">
<div class="card">
<div class="card-header">Прогноз трафика и цен</div>
<div class="card-body p-0">
<table class="table">
<thead>
<tr>
<th style="width:20%">Трафик</th>
<th style="width:30%">Ставка</th>
<th style="width:30%">Цена</th>
<th style="width:20%"></th>
</tr>
</thead>
<tbody>
<?php if (!empty($data['traffic_auction'])):
$highlighted = false;
foreach ($data['traffic_auction'] as $ta): 
$isYourLevel = !$highlighted && $yourBid >= $ta['bid_rubles'];
if ($isYourLevel) $highlighted = true;
?>
<tr class="<?php echo $isYourLevel ? 'current-row' : ''; ?>">
<td><strong><?php echo $ta['traffic_volume']; ?>%</strong></td>
<td><?php echo price($ta['bid_rubles']); ?></td>
<td><strong style="color:var(--green)"><?php echo price($ta['price_rubles']); ?></strong></td>
<td class="text-end">
<?php if ($isYourLevel): ?>
<span style="color:var(--green);font-size:11px;font-weight:600">ВЫ</span>
<?php elseif ($yourBid >= $ta['bid_rubles']): ?>
<span style="color:var(--green)">✓</span>
<?php else: ?>
<span style="color:var(--muted);font-size:11px">+<?php echo price($ta['bid_rubles'] - $yourBid); ?></span>
<?php endif; ?>
</td>
</tr>
<?php endforeach; endif; ?>
</tbody>
</table>
</div>
</div>
</div>

</div>

</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script>
const trafficData = <?php echo json_encode($data['traffic_auction'] ?? []); ?>;

const slider = document.getElementById('trafficSlider');
const trafficValue = document.getElementById('trafficValue');
const bidValue = document.getElementById('bidValue');
const priceValue = document.getElementById('priceValue');

function formatPrice(val) {
    return val ? val.toFixed(1) + '₽' : '—';
}

// Кубическая сплайн-интерполяция (Catmull-Rom)
function catmullRomInterpolate(t, p0, p1, p2, p3) {
    const v0 = (p2 - p0) * 0.5;
    const v1 = (p3 - p1) * 0.5;
    const t2 = t * t;
    const t3 = t * t2;
    return (2 * p1 - 2 * p2 + v0 + v1) * t3 + (-3 * p1 + 3 * p2 - 2 * v0 - v1) * t2 + v0 * t + p1;
}

function updateValues(traffic) {
    trafficValue.textContent = traffic + '%';
    
    if (!trafficData || trafficData.length === 0) {
        bidValue.textContent = '—';
        priceValue.textContent = '—';
        return;
    }
    
    // Сортируем данные по трафику
    const sorted = trafficData.slice().sort((a, b) => a.traffic_volume - b.traffic_volume);
    
    // Ищем точное совпадение
    const exact = sorted.find(item => item.traffic_volume === traffic);
    if (exact) {
        bidValue.textContent = formatPrice(exact.bid_rubles);
        priceValue.textContent = formatPrice(exact.price_rubles);
        return;
    }
    
    // Находим индекс где значение больше искомого
    let idx = sorted.findIndex(item => item.traffic_volume > traffic);
    
    // Если не нашли или это первый элемент, используем линейную интерполяцию
    if (idx <= 0) {
        idx = sorted.length - 1;
    }
    
    // Берем точки для интерполяции
    const p1 = sorted[idx - 1];
    const p2 = sorted[idx];
    
    if (!p1 || !p2) {
        bidValue.textContent = '—';
        priceValue.textContent = '—';
        return;
    }
    
    // Если большой разрыв (>50%), используем сплайн
    if (p2.traffic_volume - p1.traffic_volume > 50) {
        // Берем дополнительные точки для сплайна
        const p0 = sorted[Math.max(0, idx - 2)];
        const p3 = sorted[Math.min(sorted.length - 1, idx + 1)];
        
        // Нормализуем t от 0 до 1
        const t = (traffic - p1.traffic_volume) / (p2.traffic_volume - p1.traffic_volume);
        
        const bid = catmullRomInterpolate(t, p0.bid_rubles, p1.bid_rubles, p2.bid_rubles, p3.bid_rubles);
        const price = catmullRomInterpolate(t, p0.price_rubles, p1.price_rubles, p2.price_rubles, p3.price_rubles);
        
        bidValue.textContent = formatPrice(Math.max(0, bid));
        priceValue.textContent = formatPrice(Math.max(0, price));
    } else {
        // Линейная интерполяция для маленьких разрывов
        const t = (traffic - p1.traffic_volume) / (p2.traffic_volume - p1.traffic_volume);
        const bid = p1.bid_rubles + t * (p2.bid_rubles - p1.bid_rubles);
        const price = p1.price_rubles + t * (p2.price_rubles - p1.price_rubles);
        
        bidValue.textContent = formatPrice(bid);
        priceValue.textContent = formatPrice(price);
    }
}

slider.addEventListener('input', function() {
    updateValues(parseInt(this.value));
});

// Инициализация
updateValues(parseInt(slider.value));
</script>
</body>
</html>