<?php

/**
 * Общие вспомогательные классы и функции для работы с Яндекс Директ API.
 * Используются в expert_export_ui.php, keyword_bidder.php, keyword_bidder_cli.php.
 */

// -----------------------------------------------------------------------
// KeywordsAPI — получение текстов ключевых слов по массиву ID
// -----------------------------------------------------------------------
class KeywordsAPI
{
    private string  $token;
    private ?string $clientLogin;

    public function __construct(string $token, ?string $clientLogin = null)
    {
        $this->token       = $token;
        $this->clientLogin = $clientLogin;
    }

    /**
     * @param  int[]         $keywordIds
     * @return array<int, string>  [id => keyword_text]
     */
    public function getTexts(array $keywordIds): array
    {
        if (empty($keywordIds)) {
            return [];
        }

        $headers = [
            'Authorization: Bearer ' . $this->token,
            'Content-Type: application/json; charset=utf-8',
            'Accept-Language: ru',
        ];
        if ($this->clientLogin) {
            $headers[] = 'Client-Login: ' . $this->clientLogin;
        }

        $ch = curl_init('https://api.direct.yandex.com/json/v5/keywords');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_POSTFIELDS     => json_encode([
                'method' => 'get',
                'params' => [
                    'SelectionCriteria' => ['Ids' => array_values($keywordIds)],
                    'FieldNames'        => ['Id', 'Keyword'],
                ],
            ], JSON_UNESCAPED_UNICODE),
        ]);
        $response = curl_exec($ch);
        curl_close($ch);

        $result = json_decode($response, true);
        $out    = [];
        foreach ($result['result']['Keywords'] ?? [] as $kw) {
            if (isset($kw['Id'], $kw['Keyword'])) {
                $out[(int)$kw['Id']] = $kw['Keyword'];
            }
        }

        return $out;
    }
}

// -----------------------------------------------------------------------
// AdGroupsAPI — получение названий групп объявлений по массиву ID
// -----------------------------------------------------------------------
class AdGroupsAPI
{
    private string  $token;
    private ?string $clientLogin;

    public function __construct(string $token, ?string $clientLogin = null)
    {
        $this->token       = $token;
        $this->clientLogin = $clientLogin;
    }

    /**
     * @param  int[]         $adGroupIds
     * @return array<int, string>  [id => name]
     */
    public function getNames(array $adGroupIds): array
    {
        if (empty($adGroupIds)) {
            return [];
        }

        $headers = [
            'Authorization: Bearer ' . $this->token,
            'Content-Type: application/json; charset=utf-8',
            'Accept-Language: ru',
        ];
        if ($this->clientLogin) {
            $headers[] = 'Client-Login: ' . $this->clientLogin;
        }

        $ch = curl_init('https://api.direct.yandex.com/json/v5/adgroups');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_POSTFIELDS     => json_encode([
                'method' => 'get',
                'params' => [
                    'SelectionCriteria' => ['Ids' => array_values($adGroupIds)],
                    'FieldNames'        => ['Id', 'Name'],
                ],
            ], JSON_UNESCAPED_UNICODE),
        ]);
        $response = curl_exec($ch);
        curl_close($ch);

        $result = json_decode($response, true);
        $out    = [];
        foreach ($result['result']['AdGroups'] ?? [] as $g) {
            if (isset($g['Id'], $g['Name'])) {
                $out[(int)$g['Id']] = $g['Name'];
            }
        }

        return $out;
    }
}

// -----------------------------------------------------------------------
// logBidChange — запись изменения ставки в текстовый лог
// -----------------------------------------------------------------------

/**
 * @param string      $logFile      Полный путь к файлу лога
 * @param int         $keywordId
 * @param string      $mode         'traffic' | 'bid'
 * @param float       $newValue     % трафика или ставка в рублях
 * @param float|null  $oldBid       Старая ставка (если известна)
 * @param string|null $keywordText
 * @param int|null    $campaignId
 * @param int|null    $adGroupId
 */
function logBidChange(
    string  $logFile,
    int     $keywordId,
    string  $mode,
    float   $newValue,
    ?float  $oldBid      = null,
    ?string $keywordText = null,
    ?int    $campaignId  = null,
    ?int    $adGroupId   = null
): void {
    $valueText  = $mode === 'traffic'
        ? $newValue . '%'
        : number_format($newValue, 2, '.', '') . '₽';
    $oldBidText = $oldBid !== null
        ? number_format($oldBid, 2, '.', '') . '₽'
        : '—';

    $logLine = sprintf(
        "[%s] KeywordId=%d | Mode=%s | OldBid=%s | NewValue=%s",
        date('Y-m-d H:i:s'),
        $keywordId,
        $mode === 'traffic' ? 'traffic' : 'bid',
        $oldBidText,
        $valueText
    );

    $extra = [];
    if ($keywordText !== null) { $extra[] = 'Keyword='    . $keywordText; }
    if ($campaignId  !== null) { $extra[] = 'CampaignId=' . $campaignId;  }
    if ($adGroupId   !== null) { $extra[] = 'AdGroupId='  . $adGroupId;   }
    if ($extra) {
        $logLine .= ' | ' . implode(' | ', $extra);
    }
    $logLine .= PHP_EOL;

    if (!file_exists($logFile)) {
        $header  = "# Лог изменений ставок\n";
        $header .= "# Формат: [Дата Время] KeywordId=... | Mode=... | OldBid=... | NewValue=... | Keyword=... | CampaignId=... | AdGroupId=...\n";
        $header .= "# Mode: traffic — изменение по проценту трафика, bid — фиксированная ставка\n";
        $header .= str_repeat('#', 80) . "\n";
        @file_put_contents($logFile, $header, LOCK_EX);
    }

    @file_put_contents($logFile, $logLine, FILE_APPEND | LOCK_EX);
}
