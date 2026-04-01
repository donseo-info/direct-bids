<?php

/**
 * Выбор аккаунта (Client-Login) для MCC: список из Clients.get → сессия → переход в expert_export_ui.php.
 */

declare(strict_types=1);

require_once __DIR__ . '/direct_account.php';

$config = require __DIR__ . '/config.php';
$token  = $config['yandex_direct']['token'] ?? null;

direct_session_start();

$setError           = null;
$preserveCampaignId = isset($_GET['campaign_id']) ? (int)$_GET['campaign_id'] : 0;

// Установка выбранного логина и редирект
if (isset($_GET['set_login']) && is_string($_GET['set_login'])) {
    $want = trim($_GET['set_login']);
    if ($want !== '' && $token && direct_validate_client_login($token, $want)) {
        direct_set_session_client_login($want);
        $next = $_GET['next'] ?? 'expert_export_ui.php';
        if (!is_string($next) || preg_match('#^[a-zA-Z0-9_.-]+\.php$#', $next) !== 1) {
            $next = 'expert_export_ui.php';
        }
        $q = isset($_GET['campaign_id']) ? (int)$_GET['campaign_id'] : $preserveCampaignId;
        $loc = $next;
        if ($q > 0) {
            $loc .= '?campaign_id=' . $q;
        }
        header('Location: ' . $loc, true, 302);
        exit;
    }
    $setError = 'Недопустимый логин или ошибка проверки.';
}

// Сброс выбора
if (isset($_GET['logout_account']) && $_GET['logout_account'] === '1') {
    direct_set_session_client_login(null);
    header('Location: account_select.php', true, 302);
    exit;
}

$errorMsg = $setError;
$info     = null;
if ($token) {
    $info = direct_clients_get($token);
    if (!$info['ok']) {
        $errorMsg = $errorMsg ?? (isset($info['error']) ? json_encode($info['error'], JSON_UNESCAPED_UNICODE) : 'Ошибка Clients.get');
    }
} else {
    $errorMsg = $errorMsg ?? 'Задайте токен в config.php (yandex_direct.token).';
}

$current = direct_resolve_client_login($config);

header('Content-Type: text/html; charset=utf-8');
?>
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Выбор аккаунта — Директ</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <style>
        body { background: #f1f5f9; min-height: 100vh; }
        .mono { font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace; }
    </style>
</head>
<body class="p-3 p-md-4">
<div class="container" style="max-width: 520px;">
    <h4 class="mb-1">Выбор аккаунта</h4>
    <p class="text-muted small mb-4">Управляющий аккаунт: выберите логин клиента — он будет подставляться в запросы к API (заголовок Client-Login).</p>

    <?php if ($current): ?>
        <div class="alert alert-success py-2 small">
            Сейчас выбрано: <strong class="mono"><?= htmlspecialchars($current, ENT_QUOTES, 'UTF-8') ?></strong>
            <a href="expert_export_ui.php" class="alert-link ms-2">Открыть панель ставок →</a>
        </div>
    <?php endif; ?>

    <?php if ($errorMsg && (!$info || !$info['ok'])): ?>
        <div class="alert alert-danger"><?= htmlspecialchars($errorMsg, ENT_QUOTES, 'UTF-8') ?></div>
    <?php endif; ?>

    <?php if ($info && $info['ok']): ?>
        <?php
        $owner   = $info['login'] ?? '';
        $managed = $info['managed_logins'] ?? [];
        ?>
        <div class="card shadow-sm mb-3">
            <div class="card-body">
                <div class="text-muted small mb-2">Тип: <span class="mono"><?= htmlspecialchars((string)($info['type'] ?? '—'), ENT_QUOTES, 'UTF-8') ?></span>
                    <?php if ($owner !== ''): ?> · логин токена: <span class="mono"><?= htmlspecialchars($owner, ENT_QUOTES, 'UTF-8') ?></span><?php endif; ?>
                </div>

                <?php if (!empty($managed)): ?>
                    <p class="small text-muted mb-2">Подопечные аккаунты (ManagedLogins):</p>
                    <div class="d-grid gap-2">
                        <?php foreach ($managed as $login):
                            $login = (string)$login;
                            $q = ['set_login' => $login, 'next' => 'expert_export_ui.php'];
                            if ($preserveCampaignId > 0) {
                                $q['campaign_id'] = $preserveCampaignId;
                            }
                            ?>
                            <a class="btn btn-outline-primary text-start"
                               href="account_select.php?<?= http_build_query($q) ?>">
                                <span class="mono"><?= htmlspecialchars($login, ENT_QUOTES, 'UTF-8') ?></span>
                                <span class="float-end text-muted small">Выбрать →</span>
                            </a>
                        <?php endforeach; ?>
                    </div>
                <?php else: ?>
                    <p class="small mb-2">Подопечных нет — работа идёт от имени текущего логина токена.</p>
                    <?php if ($owner !== ''): ?>
                        <?php
                        $qOwner = ['set_login' => $owner, 'next' => 'expert_export_ui.php'];
                        if ($preserveCampaignId > 0) {
                            $qOwner['campaign_id'] = $preserveCampaignId;
                        }
                        ?>
                        <a class="btn btn-primary w-100" href="account_select.php?<?= http_build_query($qOwner) ?>">
                            Использовать <span class="mono"><?= htmlspecialchars($owner, ENT_QUOTES, 'UTF-8') ?></span>
                        </a>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
        </div>

        <?php if ($errorMsg && isset($setError)): ?>
            <div class="alert alert-warning small"><?= htmlspecialchars($errorMsg, ENT_QUOTES, 'UTF-8') ?></div>
        <?php endif; ?>
    <?php elseif ($info && !$info['ok']): ?>
        <div class="alert alert-danger small"><pre class="mb-0" style="white-space:pre-wrap;"><?= htmlspecialchars(json_encode($info['error'] ?? $info, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), ENT_QUOTES, 'UTF-8') ?></pre></div>
    <?php endif; ?>

    <p class="small text-muted mb-0">
        <a href="account_select.php?logout_account=1">Сбросить выбор аккаунта</a>
        · <a href="expert_export_ui.php">Панель ставок</a>
    </p>
</div>
</body>
</html>
