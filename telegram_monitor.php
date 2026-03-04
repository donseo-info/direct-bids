<?php
/**
 * Telegram мониторинг состояния прокси
 * Отправляет ежедневные отчеты и алерты в Telegram
 */
 
require_once __DIR__ . '/database.php';

// ============ КОНФИГУРАЦИЯ ============
// Локальный конфиг в папке stat
$config = require __DIR__ . '/config.php';
define('TELEGRAM_BOT_TOKEN', $config['telegram']['bot_token'] ?? 'YOUR_BOT_TOKEN_HERE'); // Получить у @BotFather
define('TELEGRAM_CHAT_ID', $config['telegram']['chat_id'] ?? 'YOUR_CHAT_ID_HERE');     // Ваш chat_id (или канала)
define('TIMEZONE', 'Europe/Moscow');                  // Часовой пояс

// Пороги для алертов
define('ALERT_UPTIME_THRESHOLD', 80);    // Алерт если аптайм < 80%
define('ALERT_RESPONSE_TIME', 5000);     // Алерт если время ответа > 5 сек
define('MIN_CHECKS_FOR_ALERT', 10);      // Минимум проверок для алерта

// ============ TELEGRAM API ============

class TelegramBot {
    private $token;
    private $chatId;
    
    public function __construct($token, $chatId) {
        $this->token = $token;
        $this->chatId = $chatId;
    }
    
    /**
     * Отправка сообщения
     */
    public function sendMessage($text, $parseMode = 'HTML') {
        $url = "https://api.telegram.org/bot{$this->token}/sendMessage";
        
        $data = [
            'chat_id' => $this->chatId,
            'text' => $text,
            'parse_mode' => $parseMode,
            'disable_web_page_preview' => true
        ];
        
        return $this->makeRequest($url, $data);
    }
    
    /**
     * Отправка документа
     */
    public function sendDocument($filePath, $caption = '') {
        $url = "https://api.telegram.org/bot{$this->token}/sendDocument";
        
        $data = [
            'chat_id' => $this->chatId,
            'document' => new CURLFile($filePath),
            'caption' => $caption
        ];
        
        return $this->makeRequest($url, $data, true);
    }
    
    /**
     * HTTP запрос
     */
    private function makeRequest($url, $data, $multipart = false) {
        $ch = curl_init();
        
        curl_setopt_array($ch, [
            CURLOPT_URL => $url,
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 30
        ]);
        
        if ($multipart) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $data);
        } else {
            curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($data));
        }
        
        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        
        if ($httpCode !== 200) {
            error_log("Telegram API error: HTTP {$httpCode}, Response: {$response}");
            return false;
        }
        
        return json_decode($response, true);
    }
}

// ============ СБОР СТАТИСТИКИ ============

class ProxyMonitor {
    private $bot;
    
    public function __construct(TelegramBot $bot) {
        $this->bot = $bot;
        date_default_timezone_set(TIMEZONE);
    }
    
    /**
     * Получение полной статистики по всем прокси
     */
    public function getFullStats() {
        try {
            Database::connect();
            
            $today = date('Y-m-d');
            $yesterday = date('Y-m-d', strtotime('-1 day'));
            
            // Общая статистика
            $totalProxies = R::count('proxy');
            $activeProxies = R::count('proxy', 'status = ?', ['active']);
            $workingProxies = R::getCell('SELECT COUNT(*) FROM proxystatus WHERE is_active = 1');
            
            // Статистика за сегодня
            $todayChecks = R::getCell('SELECT COUNT(*) FROM proxyhistory WHERE DATE(check_timestamp) = ?', [$today]);
            $todayUniqueIps = R::getCell('SELECT COUNT(DISTINCT returned_ip) FROM proxyhistory WHERE DATE(check_timestamp) = ? AND returned_ip IS NOT NULL', [$today]);
            
            // Детальная информация по каждой прокси
            $proxiesDetails = R::getAll("
                SELECT 
                    p.id,
                    p.ip,
                    p.port,
                    p.type,
                    p.status,
                    p.name,
                    p.usage_count,
                    p.usage_limit,
                    p.usage_type,
                    p.host_type,
                    ps.is_active as checker_active,
                    ps.last_check,
                    ps.response_time,
                    ps.failed_attempts,
                    
                    -- Статистика за сегодня
                    (SELECT COUNT(*) FROM proxyhistory 
                     WHERE proxy_id = p.id AND DATE(check_timestamp) = ?) as today_checks,
                    
                    (SELECT COUNT(DISTINCT returned_ip) FROM proxyhistory 
                     WHERE proxy_id = p.id AND DATE(check_timestamp) = ? AND returned_ip IS NOT NULL) as today_unique_ips,
                    
                    (SELECT uptime_percentage FROM proxydailystats 
                     WHERE proxy_id = p.id AND date_day = ? LIMIT 1) as today_uptime,
                    
                    (SELECT avg_response_time FROM proxydailystats 
                     WHERE proxy_id = p.id AND date_day = ? LIMIT 1) as today_avg_response,
                    
                    -- Статистика за вчера для сравнения
                    (SELECT uptime_percentage FROM proxydailystats 
                     WHERE proxy_id = p.id AND date_day = ? LIMIT 1) as yesterday_uptime,
                    
                    -- Текущий IP
                    (SELECT ip_address FROM proxyips 
                     WHERE proxy_id = p.id AND is_current = 1 LIMIT 1) as current_ip
                    
                FROM proxy p
                LEFT JOIN proxystatus ps ON p.id = ps.proxy_id
                ORDER BY p.id ASC
            ", [$today, $today, $today, $today, $yesterday]);
            
            return [
                'summary' => [
                    'total' => $totalProxies,
                    'active' => $activeProxies,
                    'working' => $workingProxies,
                    'today_checks' => $todayChecks,
                    'today_unique_ips' => $todayUniqueIps
                ],
                'proxies' => $proxiesDetails
            ];
            
        } catch (Exception $e) {
            error_log("Error getting stats: " . $e->getMessage());
            return null;
        }
    }
    
    /**
     * Отправка ежедневного отчета
     */
    public function sendDailyReport() {
        $stats = $this->getFullStats();
        
        if (!$stats) {
            $this->bot->sendMessage("❌ Ошибка получения статистики");
            return false;
        }
        
        $message = $this->formatDailyReport($stats);
        return $this->bot->sendMessage($message);
    }
    
    /**
     * Отправка алертов о проблемах
     */
    public function sendAlerts() {
        $stats = $this->getFullStats();
        
        if (!$stats) {
            return false;
        }
        
        $alerts = [];
        
        foreach ($stats['proxies'] as $proxy) {
            // Пропускаем если мало данных
            if ($proxy['today_checks'] < MIN_CHECKS_FOR_ALERT) {
                continue;
            }
            
            $namePart = !empty($proxy['name']) ? " ({$proxy['name']})" : '';
            $proxyName = "#{$proxy['id']} {$proxy['ip']}:{$proxy['port']}{$namePart}";
            
            // Алерт: низкий аптайм
            if ($proxy['today_uptime'] !== null && $proxy['today_uptime'] < ALERT_UPTIME_THRESHOLD) {
                $alerts[] = [
                    'type' => 'uptime',
                    'severity' => 'high',
                    'proxy' => $proxyName,
                    'message' => "Низкий аптайм: {$proxy['today_uptime']}%"
                ];
            }
            
            // Алерт: высокое время ответа
            if ($proxy['today_avg_response'] !== null && $proxy['today_avg_response'] > ALERT_RESPONSE_TIME) {
                $alerts[] = [
                    'type' => 'response_time',
                    'severity' => 'medium',
                    'proxy' => $proxyName,
                    'message' => "Высокое время ответа: " . round($proxy['today_avg_response']) . "ms"
                ];
            }
            
            // Алерт: прокси не работает
            if ($proxy['status'] === 'active' && $proxy['checker_active'] === '0') {
                $alerts[] = [
                    'type' => 'down',
                    'severity' => 'critical',
                    'proxy' => $proxyName,
                    'message' => "Прокси не работает (failed: {$proxy['failed_attempts']})"
                ];
            }
            
            // Алерт: превышен лимит использования
            if ($proxy['usage_count'] >= $proxy['usage_limit']) {
                $alerts[] = [
                    'type' => 'limit',
                    'severity' => 'low',
                    'proxy' => $proxyName,
                    'message' => "Достигнут лимит: {$proxy['usage_count']}/{$proxy['usage_limit']}"
                ];
            }
        }
        
        if (!empty($alerts)) {
            $message = $this->formatAlerts($alerts);
            return $this->bot->sendMessage($message);
        }
        
        return true; // Нет алертов - всё хорошо
    }
    
    /**
     * Отправка краткой статистики
     */
    public function sendQuickStats() {
        $stats = $this->getFullStats();
        
        if (!$stats) {
            $this->bot->sendMessage("❌ Ошибка получения статистики");
            return false;
        }
        
        $s = $stats['summary'];
        
        $message = "📊 <b>Быстрая статистика</b>\n\n";
        $message .= "🔹 Всего прокси: <b>{$s['total']}</b>\n";
        $message .= "🟢 Активных: <b>{$s['active']}</b>\n";
        $message .= "✅ Работает: <b>{$s['working']}</b>\n";
        $message .= "🔄 Проверок сегодня: <b>{$s['today_checks']}</b>\n";
        $message .= "🌐 Уникальных IP: <b>{$s['today_unique_ips']}</b>\n";
        $message .= "\n<i>Время: " . date('d.m.Y H:i') . "</i>";
        
        return $this->bot->sendMessage($message);
    }
    
    /**
     * Отправка списка неработающих прокси
     */
   public function sendBrokenProxies() {
    try {
        Database::connect();
        
        // Получаем неработающие прокси с учётом всех статусов
        $brokenProxies = R::getAll("
            SELECT 
                p.id,
                p.ip,
                p.port,
                p.type,
                p.host_type,
                p.name,
                p.status as api_status,
                ps.is_active as checker_active,
                ps.last_check,
                ps.failed_attempts,
                ps.last_error,
                ps.response_time,
                
                -- Когда последний раз работала
                (SELECT MAX(check_timestamp) FROM proxyhistory 
                 WHERE proxy_id = p.id AND is_successful = 1) as last_working,
                
                -- Сколько времени не работает
                (SELECT MIN(check_timestamp) FROM proxyhistory 
                 WHERE proxy_id = p.id AND is_successful = 0 
                 AND check_timestamp > COALESCE(
                     (SELECT MAX(check_timestamp) FROM proxyhistory 
                      WHERE proxy_id = p.id AND is_successful = 1),
                     '1970-01-01'
                 )) as broken_since
                
            FROM proxy p
            LEFT JOIN proxystatus ps ON p.id = ps.proxy_id
            WHERE (
                -- Активные но не работающие по чекеру
                (p.status = 'active' AND ps.is_active = 0)
                OR
                -- Неактивные (отключены администратором/системой)
                (p.status = 'inactive')
            )
            ORDER BY p.id ASC
        ");
        
        if (empty($brokenProxies)) {
            // ВСЕ прокси активны И работают
            $message = "✅ <b>Все прокси работают отлично!</b>\n\n";
            $totalActive = R::count('proxy', 'status = ?', ['active']);
            $totalWorking = R::getCell('SELECT COUNT(*) FROM proxystatus WHERE is_active = 1');
            $message .= "Активных прокси: <b>{$totalActive}</b>\n";
            $message .= "Работающих: <b>{$totalWorking}</b>\n";
            $message .= "<i>Проверка: " . date('d.m.Y H:i') . "</i>";
            
            return $this->bot->sendMessage($message);
        }
        
        // Разделяем на категории
        $notWorkingButActive = [];  // Активны в системе, но не работают
        $deactivatedBySystem = [];  // Деактивированы системой
        
        foreach ($brokenProxies as $proxy) {
            if ($proxy['api_status'] === 'active' && $proxy['checker_active'] === '0') {
                $notWorkingButActive[] = $proxy;
            } elseif ($proxy['api_status'] === 'inactive') {
                $deactivatedBySystem[] = $proxy;
            }
        }
        
        // Формируем сообщение
        $message = "🔴 <b>ПРОБЛЕМНЫЕ ПРОКСИ</b>\n\n";
        $message .= "Всего проблем: <b>" . count($brokenProxies) . "</b>\n\n";
        
        // Активные но не работающие (критично!)
        if (!empty($notWorkingButActive)) {
            $message .= "⚠️ <b>КРИТИЧНО: Активны но не работают</b> (" . count($notWorkingButActive) . ")\n";
            $message .= "<i>Эти прокси могут выдаваться API, но не работают!</i>\n\n";
            
            foreach ($notWorkingButActive as $proxy) {
                $proxyName = !empty($proxy['name']) ? " ({$proxy['name']})" : '';
                $message .= "━━━━━━━━━━━━━━\n";
                $message .= "🔴 <b>Прокси #{$proxy['id']}{$proxyName}</b>\n";
                $message .= "├ Адрес: <code>{$proxy['ip']}:{$proxy['port']}</code>\n";
                $message .= "├ Тип: {$proxy['type']} ({$proxy['host_type']})\n";
                $message .= "├ Попыток: {$proxy['failed_attempts']}/3\n";
                
                if ($proxy['last_check']) {
                    $lastCheck = strtotime($proxy['last_check']);
                    $timeSince = $this->formatTimeSince($lastCheck);
                    $message .= "├ Проверена: {$timeSince} назад\n";
                }
                
                if ($proxy['last_working']) {
                    $lastWorking = strtotime($proxy['last_working']);
                    $workingAgo = $this->formatTimeSince($lastWorking);
                    $message .= "├ Работала: {$workingAgo} назад\n";
                }
                
                if ($proxy['broken_since']) {
                    $brokenSince = strtotime($proxy['broken_since']);
                    $downtime = $this->formatTimeSince($brokenSince);
                    $message .= "├ Не работает: {$downtime}\n";
                }
                
                if ($proxy['last_error']) {
                    $error = mb_substr($proxy['last_error'], 0, 50);
                    if (strlen($proxy['last_error']) > 50) {
                        $error .= '...';
                    }
                    $message .= "└ Ошибка: <i>{$error}</i>\n";
                }
                
                $message .= "\n";
            }
        }
        
        // Деактивированные системой
        if (!empty($deactivatedBySystem)) {
            $message .= "⚪️ <b>Деактивированы системой</b> (" . count($deactivatedBySystem) . ")\n";
            $message .= "<i>Эти прокси отключены и не выдаются API</i>\n\n";
            
            foreach ($deactivatedBySystem as $proxy) {
                $message .= "• Прокси #{$proxy['id']} ";
                $message .= "(<code>{$proxy['ip']}:{$proxy['port']}</code>)\n";
            }
            $message .= "\n";
        }
        
        $message .= "━━━━━━━━━━━━━━\n";
        $message .= "<i>Проверка: " . date('d.m.Y H:i:s') . "</i>";
        
        return $this->bot->sendMessage($message);
        
    } catch (Exception $e) {
        error_log("Error getting broken proxies: " . $e->getMessage());
        $this->bot->sendMessage("❌ Ошибка получения данных о неработающих прокси");
        return false;
    }
}
    
    /**
     * Форматирование времени "назад"
     */
    private function formatTimeSince($timestamp) {
        $now = time();
        $diff = $now - $timestamp;
        
        if ($diff < 60) {
            return $diff . ' сек';
        } elseif ($diff < 3600) {
            return floor($diff / 60) . ' мин';
        } elseif ($diff < 86400) {
            return floor($diff / 3600) . ' ч';
        } elseif ($diff < 604800) {
            return floor($diff / 86400) . ' дн';
        } else {
            return floor($diff / 604800) . ' нед';
        }
    }
    
    /**
     * Форматирование ежедневного отчета
     */
    private function formatDailyReport($stats) {
        $s = $stats['summary'];
        $date = date('d.m.Y');
        
        $message = "📋 <b>Ежедневный отчет за {$date}</b>\n\n";
        
        // Общая сводка
        $message .= "📊 <b>Общая статистика:</b>\n";
        $message .= "├ Всего прокси: {$s['total']}\n";
        $message .= "├ Активных: {$s['active']}\n";
        $message .= "├ Работающих: {$s['working']}\n";
        $message .= "├ Проверок за день: {$s['today_checks']}\n";
        $message .= "└ Уникальных IP: {$s['today_unique_ips']}\n\n";
        
        // Детали по прокси
        $message .= "📝 <b>Детальная информация:</b>\n\n";
        
        foreach ($stats['proxies'] as $proxy) {
            $statusIcon = $this->getStatusIcon($proxy);
            $uptimeIcon = $this->getUptimeIcon($proxy['today_uptime']);
            
            $proxyName = !empty($proxy['name']) ? " ({$proxy['name']})" : '';
            $message .= "{$statusIcon} <b>Прокси #{$proxy['id']}{$proxyName}</b>\n";
            $message .= "├ Адрес: <code>{$proxy['ip']}:{$proxy['port']}</code>\n";
            $message .= "├ Тип: {$proxy['type']} ({$proxy['host_type']})\n";
            
            // Статус
            if ($proxy['status'] === 'active') {
                if ($proxy['checker_active'] === '1') {
                    $message .= "├ Статус: ✅ Работает\n";
                } else {
                    $message .= "├ Статус: ❌ Не работает\n";
                }
            } else {
                $message .= "├ Статус: 🔴 Отключена\n";
            }
            
            // Использование
            $usagePercent = $proxy['usage_limit'] > 0 
                ? round(($proxy['usage_count'] / $proxy['usage_limit']) * 100) 
                : 0;
            $message .= "├ Использование: {$proxy['usage_count']}/{$proxy['usage_limit']} ({$usagePercent}%)\n";
            
            // IP адресов за день
            $message .= "├ IP за день: {$proxy['today_unique_ips']}\n";
            
            // Текущий IP
            if ($proxy['current_ip']) {
                $message .= "├ Текущий IP: <code>{$proxy['current_ip']}</code>\n";
            }
            
            // Аптайм
            if ($proxy['today_uptime'] !== null) {
                $uptimeFormatted = round($proxy['today_uptime'], 1);
                $message .= "├ Аптайм: {$uptimeIcon} {$uptimeFormatted}%";
                
                // Сравнение с вчера
                if ($proxy['yesterday_uptime'] !== null) {
                    $diff = $proxy['today_uptime'] - $proxy['yesterday_uptime'];
                    if ($diff > 0) {
                        $message .= " (↑" . round($diff, 1) . "%)";
                    } elseif ($diff < 0) {
                        $message .= " (↓" . abs(round($diff, 1)) . "%)";
                    }
                }
                $message .= "\n";
            }
            
            // Время ответа
            if ($proxy['today_avg_response'] !== null) {
                $responseTime = round($proxy['today_avg_response']);
                $message .= "├ Время ответа: {$responseTime}ms\n";
            }
            
            // Проверки
            $message .= "└ Проверок: {$proxy['today_checks']}\n\n";
        }
        
        $message .= "<i>Сгенерировано: " . date('d.m.Y H:i:s') . "</i>";
        
        return $message;
    }
    
    /**
     * Форматирование алертов
     */
    private function formatAlerts($alerts) {
        $message = "🚨 <b>АЛЕРТЫ МОНИТОРИНГА</b>\n\n";
        
        // Группируем по severity
        $critical = array_filter($alerts, fn($a) => $a['severity'] === 'critical');
        $high = array_filter($alerts, fn($a) => $a['severity'] === 'high');
        $medium = array_filter($alerts, fn($a) => $a['severity'] === 'medium');
        $low = array_filter($alerts, fn($a) => $a['severity'] === 'low');
        
        if (!empty($critical)) {
            $message .= "🔴 <b>КРИТИЧНО:</b>\n";
            foreach ($critical as $alert) {
                $message .= "├ {$alert['proxy']}\n";
                $message .= "└ {$alert['message']}\n\n";
            }
        }
        
        if (!empty($high)) {
            $message .= "🟠 <b>ВЫСОКИЙ:</b>\n";
            foreach ($high as $alert) {
                $message .= "├ {$alert['proxy']}\n";
                $message .= "└ {$alert['message']}\n\n";
            }
        }
        
        if (!empty($medium)) {
            $message .= "🟡 <b>СРЕДНИЙ:</b>\n";
            foreach ($medium as $alert) {
                $message .= "├ {$alert['proxy']}\n";
                $message .= "└ {$alert['message']}\n\n";
            }
        }
        
        if (!empty($low)) {
            $message .= "🔵 <b>НИЗКИЙ:</b>\n";
            foreach ($low as $alert) {
                $message .= "├ {$alert['proxy']}\n";
                $message .= "└ {$alert['message']}\n\n";
            }
        }
        
        $message .= "<i>Время: " . date('d.m.Y H:i:s') . "</i>";
        
        return $message;
    }
    
    /**
     * Иконка статуса прокси
     */
    private function getStatusIcon($proxy) {
        if ($proxy['status'] !== 'active') {
            return '🔴';
        }
        
        if ($proxy['checker_active'] === '1') {
            return '🟢';
        }
        
        return '🔴';
    }
    
    /**
     * Иконка аптайма
     */
    private function getUptimeIcon($uptime) {
        if ($uptime === null) return '❓';
        if ($uptime >= 95) return '🟢';
        if ($uptime >= 80) return '🟡';
        return '🔴';
    }
}

// ============ CLI ИНТЕРФЕЙС ============

function showHelp() {
    echo "Использование: php telegram_monitor.php [команда]\n\n";
    echo "Команды:\n";
    echo "  daily    - Ежедневный отчет\n";
    echo "  alerts   - Проверка и отправка алертов\n";
    echo "  quick    - Быстрая статистика\n";
    echo "  broken   - Список неработающих прокси\n";
    echo "  test     - Тестовое сообщение\n";
    echo "  help     - Эта справка\n\n";
    echo "Примеры:\n";
    echo "  php telegram_monitor.php daily\n";
    echo "  php telegram_monitor.php alerts\n";
    echo "  php telegram_monitor.php broken\n\n";
    echo "Настройте cron для автоматической отправки:\n";
    echo "  # Ежедневный отчет в 9:00\n";
    echo "  0 9 * * * php " . __DIR__ . "/telegram_monitor.php daily\n";
    echo "  # Алерты каждый час\n";
    echo "  0 * * * * php " . __DIR__ . "/telegram_monitor.php alerts\n";
    echo "  # Неработающие прокси каждые 10 минут\n";
    echo "  */10 * * * * php " . __DIR__ . "/telegram_monitor.php broken\n";
}

// Функция отправки JSON ответа
function sendJsonResponse($success, $message, $data = null) {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'success' => $success,
        'message' => $message,
        'data' => $data,
        'timestamp' => date('Y-m-d H:i:s')
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

// Главная функция
try {
    // Проверка конфигурации
    if (TELEGRAM_BOT_TOKEN === 'YOUR_BOT_TOKEN_HERE' || TELEGRAM_CHAT_ID === 'YOUR_CHAT_ID_HERE') {
        if (php_sapi_name() === 'cli') {
            echo "❌ ОШИБКА: Не настроен Telegram!\n\n";
            echo "Отредактируйте файл и укажите:\n";
            echo "- TELEGRAM_BOT_TOKEN (получить у @BotFather)\n";
            echo "- TELEGRAM_CHAT_ID (ваш chat_id или канала)\n\n";
            echo "Получить chat_id можно через @userinfobot\n";
            exit(1);
        } else {
            sendJsonResponse(false, 'Telegram не настроен. Проверьте конфигурацию.');
        }
    }
    
    $bot = new TelegramBot(TELEGRAM_BOT_TOKEN, TELEGRAM_CHAT_ID);
    $monitor = new ProxyMonitor($bot);
    
    // Определяем команду из CLI или GET параметра
    if (php_sapi_name() === 'cli') {
        $command = $argv[1] ?? 'help';
        $isCli = true;
    } else {
        $command = $_GET['action'] ?? $_GET['cmd'] ?? 'help';
        $isCli = false;
    }
    
    // Обработка команд
    switch ($command) {
        case 'daily':
            if ($isCli) echo "Отправка ежедневного отчета...\n";
            $result = $monitor->sendDailyReport();
            if ($isCli) {
                echo $result ? "✅ Отправлено\n" : "❌ Ошибка\n";
            } else {
                sendJsonResponse($result, $result ? 'Ежедневный отчет отправлен' : 'Ошибка отправки отчета');
            }
            break;
            
        case 'alerts':
            if ($isCli) echo "Проверка и отправка алертов...\n";
            $result = $monitor->sendAlerts();
            if ($isCli) {
                echo $result ? "✅ Отправлено\n" : "❌ Ошибка\n";
            } else {
                sendJsonResponse($result, $result ? 'Алерты отправлены' : 'Ошибка отправки алертов');
            }
            break;
            
        case 'quick':
            if ($isCli) echo "Отправка быстрой статистики...\n";
            $result = $monitor->sendQuickStats();
            if ($isCli) {
                echo $result ? "✅ Отправлено\n" : "❌ Ошибка\n";
            } else {
                sendJsonResponse($result, $result ? 'Статистика отправлена' : 'Ошибка отправки статистики');
            }
            break;
            
        case 'broken':
            if ($isCli) echo "Отправка списка неработающих прокси...\n";
            $result = $monitor->sendBrokenProxies();
            if ($isCli) {
                echo $result ? "✅ Отправлено\n" : "❌ Ошибка\n";
            } else {
                sendJsonResponse($result, $result ? 'Список неработающих прокси отправлен' : 'Ошибка отправки списка');
            }
            break;
            
        case 'test':
            if ($isCli) echo "Отправка тестового сообщения...\n";
            $result = $bot->sendMessage("✅ Telegram мониторинг работает!\n\n<i>" . date('d.m.Y H:i:s') . "</i>");
            if ($isCli) {
                echo $result ? "✅ Отправлено\n" : "❌ Ошибка\n";
            } else {
                sendJsonResponse($result, $result ? 'Тестовое сообщение отправлено' : 'Ошибка отправки');
            }
            break;
            
        case 'help':
        default:
            if ($isCli) {
                showHelp();
            } else {
                // HTML справка для браузера
                showWebHelp();
            }
            break;
    }
    
} catch (Exception $e) {
    if (php_sapi_name() === 'cli') {
        echo "❌ ОШИБКА: " . $e->getMessage() . "\n";
        exit(1);
    } else {
        sendJsonResponse(false, 'Ошибка: ' . $e->getMessage());
    }
}

// HTML справка для веб-интерфейса
function showWebHelp() {
    ?>
    <!DOCTYPE html>
    <html lang="ru">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title>Telegram Monitor - API</title>
        <style>
            body {
                font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif;
                max-width: 800px;
                margin: 50px auto;
                padding: 20px;
                background: #f5f7fa;
            }
            .container {
                background: white;
                padding: 30px;
                border-radius: 10px;
                box-shadow: 0 2px 10px rgba(0,0,0,0.1);
            }
            h1 {
                color: #667eea;
                border-bottom: 3px solid #667eea;
                padding-bottom: 10px;
            }
            h2 {
                color: #4a5568;
                margin-top: 30px;
            }
            .endpoint {
                background: #f7fafc;
                padding: 15px;
                border-radius: 5px;
                margin: 10px 0;
                border-left: 4px solid #667eea;
            }
            .endpoint code {
                color: #e53e3e;
                background: #fff;
                padding: 2px 6px;
                border-radius: 3px;
            }
            .btn {
                display: inline-block;
                padding: 10px 20px;
                background: #667eea;
                color: white;
                text-decoration: none;
                border-radius: 5px;
                margin: 5px;
                transition: background 0.2s;
            }
            .btn:hover {
                background: #5568d3;
            }
            .cron-example {
                background: #2d3748;
                color: #e2e8f0;
                padding: 15px;
                border-radius: 5px;
                font-family: 'Courier New', monospace;
                margin: 10px 0;
            }
        </style>
    </head>
    <body>
        <div class="container">
            <h1>📊 Telegram Monitor API</h1>
            
            <h2>Доступные команды</h2>
            
            <div class="endpoint">
                <strong>Ежедневный отчет</strong><br>
                <code>?action=daily</code>
                <br><a href="?action=daily" class="btn">Отправить отчет</a>
            </div>
            
            <div class="endpoint">
                <strong>Алерты о проблемах</strong><br>
                <code>?action=alerts</code>
                <br><a href="?action=alerts" class="btn">Проверить алерты</a>
            </div>
            
            <div class="endpoint">
                <strong>Быстрая статистика</strong><br>
                <code>?action=quick</code>
                <br><a href="?action=quick" class="btn">Быстрая статистика</a>
            </div>
            
            <div class="endpoint">
                <strong>Неработающие прокси</strong><br>
                <code>?action=broken</code>
                <br><a href="?action=broken" class="btn">Список проблем</a>
            </div>
            
            <div class="endpoint">
                <strong>Тестовое сообщение</strong><br>
                <code>?action=test</code>
                <br><a href="?action=test" class="btn">Тест</a>
            </div>
            
            <h2>Использование через Cron</h2>
            <p>Добавьте в crontab для автоматической отправки:</p>
            
            <div class="cron-example">
# Ежедневный отчет в 9:00
0 9 * * * curl -s "<?php echo $_SERVER['REQUEST_SCHEME'] . '://' . $_SERVER['HTTP_HOST'] . $_SERVER['PHP_SELF']; ?>?action=daily"

# Алерты каждый час
0 * * * * curl -s "<?php echo $_SERVER['REQUEST_SCHEME'] . '://' . $_SERVER['HTTP_HOST'] . $_SERVER['PHP_SELF']; ?>?action=alerts"

# Неработающие прокси каждые 10 минут
*/10 * * * * curl -s "<?php echo $_SERVER['REQUEST_SCHEME'] . '://' . $_SERVER['HTTP_HOST'] . $_SERVER['PHP_SELF']; ?>?action=broken"
            </div>
            
            <h2>Использование через CLI</h2>
            <div class="cron-example">
# Ежедневный отчет
php telegram_monitor.php daily

# Алерты
php telegram_monitor.php alerts

# Неработающие прокси
php telegram_monitor.php broken
            </div>
            
            <h2>Webhook интеграция</h2>
            <p>Используйте эти URL для интеграции с внешними системами мониторинга:</p>
            <div class="endpoint">
                <code><?php echo $_SERVER['REQUEST_SCHEME'] . '://' . $_SERVER['HTTP_HOST'] . $_SERVER['PHP_SELF']; ?>?action=broken</code>
            </div>
            
            <p style="margin-top: 30px; color: #718096; font-size: 0.9em;">
                Время сервера: <?php echo date('d.m.Y H:i:s'); ?><br>
                Версия: 1.0
            </p>
        </div>
    </body>
    </html>
    <?php
    exit;
}
?>