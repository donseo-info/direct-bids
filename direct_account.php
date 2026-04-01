<?php

/**
 * Сессия выбранного Client-Login (подопечный аккаунт MCC) + запрос Clients.get.
 */

declare(strict_types=1);

const DIRECT_SESSION_CLIENT_KEY = 'direct_client_login';

function direct_session_start(): void
{
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }
}

/**
 * Активный логин: сессия > config (fallback).
 */
function direct_resolve_client_login(array $config): ?string
{
    direct_session_start();
    if (!empty($_SESSION[DIRECT_SESSION_CLIENT_KEY])) {
        return (string)$_SESSION[DIRECT_SESSION_CLIENT_KEY];
    }
    $v = $config['yandex_direct']['client_login'] ?? null;
    if ($v !== null && $v !== '') {
        return (string)$v;
    }
    return null;
}

/**
 * Сохранить выбранный логин (после проверки через direct_validate_client_login).
 */
function direct_set_session_client_login(?string $login): void
{
    direct_session_start();
    if ($login === null || $login === '') {
        unset($_SESSION[DIRECT_SESSION_CLIENT_KEY]);
        return;
    }
    $_SESSION[DIRECT_SESSION_CLIENT_KEY] = $login;
}

/**
 * Clients.get без Client-Login — контекст токена + ManagedLogins.
 *
 * @return array{ok:bool, login?:string, managed_logins?:list<string>, type?:string, raw?:array, error?:mixed}
 */
function direct_clients_get(string $token): array
{
    $endpoint = 'https://api.direct.yandex.com/json/v5/clients';
    $body     = [
        'method' => 'get',
        'params' => [
            'FieldNames' => [
                'ClientId', 'Login', 'Type', 'Subtype', 'ManagedLogins', 'Grants', 'Restrictions',
            ],
        ],
    ];

    $ch = curl_init();
    curl_setopt_array($ch, [
        CURLOPT_URL            => $endpoint,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_HTTPHEADER     => [
            'Authorization: Bearer ' . $token,
            'Content-Type: application/json; charset=utf-8',
            'Accept-Language: ru',
        ],
        CURLOPT_POSTFIELDS     => json_encode($body, JSON_UNESCAPED_UNICODE),
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_TIMEOUT        => 45,
    ]);
    $response = curl_exec($ch);
    curl_close($ch);

    $decoded = json_decode((string)$response, true);
    if (!is_array($decoded)) {
        return ['ok' => false, 'error' => 'Некорректный ответ API'];
    }
    if (isset($decoded['error'])) {
        return ['ok' => false, 'error' => $decoded['error'], 'raw' => $decoded];
    }

    $client = $decoded['result']['Clients'][0] ?? null;
    if (!is_array($client)) {
        return ['ok' => false, 'error' => 'Пустой Clients в ответе', 'raw' => $decoded];
    }

    $managed = $client['ManagedLogins'] ?? [];
    if (!is_array($managed)) {
        $managed = [];
    }

    return [
        'ok'             => true,
        'login'          => isset($client['Login']) ? (string)$client['Login'] : null,
        'managed_logins' => array_values(array_map('strval', $managed)),
        'type'           => isset($client['Type']) ? (string)$client['Type'] : null,
        'raw'            => $decoded,
    ];
}

/**
 * Разрешён ли логин для данного токена (входит в ManagedLogins или совпадает с логином владельца токена).
 */
function direct_validate_client_login(string $token, string $candidate): bool
{
    $candidate = trim($candidate);
    if ($candidate === '') {
        return false;
    }
    $info = direct_clients_get($token);
    if (!$info['ok']) {
        return false;
    }
    $owner = $info['login'] ?? '';
    if ($candidate === $owner) {
        return true;
    }
    $managed = $info['managed_logins'] ?? [];
    return in_array($candidate, $managed, true);
}
