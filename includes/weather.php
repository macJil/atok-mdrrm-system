<?php
// Display only the current official PAGASA Northern Luzon regional bulletin.

function fetchPagasa(string $key, string $url): ?string
{
    if (!function_exists('curl_init') || !class_exists('DOMDocument')) {
        return null;
    }

    $cached = $_SESSION['pagasa_weather'][$key] ?? null;
    if (
        is_array($cached) &&
        is_string($cached['html'] ?? null) &&
        is_int($cached['fetched'] ?? null) &&
        time() - $cached['fetched'] < 300
    ) {
        return $cached['html'];
    }

    $previous = is_string($cached['html'] ?? null) ? $cached['html'] : null;
    if (time() - ($_SESSION['pagasa_attempt'][$key] ?? 0) < 60) {
        return $previous;
    }
    $_SESSION['pagasa_attempt'][$key] = time();

    $curl = curl_init($url);
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => 3,
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_TIMEOUT => 6,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_MAXFILESIZE => 1000000,
        CURLOPT_USERAGENT => 'Atok MDRRM System weather display'
    ]);
    $html = curl_exec($curl);
    $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    $curlError = curl_error($curl);
    if (!is_string($html) || $status !== 200 || $html === '') {
        error_log('PAGASA weather request failed: ' . ($curlError ?: 'HTTP ' . $status));
        return $previous;
    }

    $_SESSION['pagasa_weather'][$key] = ['html' => $html, 'fetched' => time()];
    return $html;
}

function pagasaText(DOMNode $node): string
{
    $text = preg_replace('/\s+/u', ' ', $node->textContent) ?? '';
    return trim(preg_replace('/#(?=[\p{L}\p{N}])/u', '', $text) ?? $text);
}

function pagasaTemperature(DOMNode $node): ?string
{
    return preg_match('/-?\d+(?:\.\d+)?/', pagasaText($node), $matches)
        ? $matches[0]
        : null;
}

$pagasaUrl = 'https://www.pagasa.dost.gov.ph/regional-forecast/nlprsd';
$regionalHtml = fetchPagasa('northern_luzon', $pagasaUrl);
$forecast = null;
$regionalIssued = '';
$regionalAdvisories = [];
$zone = new DateTimeZone('Asia/Manila');
$now = new DateTimeImmutable('now', $zone);
$regionalIsCurrent = false;

if ($regionalHtml !== null) {
    $document = new DOMDocument();
    $document->loadHTML(
        '<?xml encoding="UTF-8">' . $regionalHtml,
        LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING
    );
    $xpath = new DOMXPath($document);

    $issueNode = $xpath->query('//span[contains(normalize-space(.), "Issued At:")]')->item(0);
    if ($issueNode) {
        $regionalIssued = preg_replace('/^.*?Issued At:\s*/i', '', pagasaText($issueNode)) ?? '';
    }

    $issued = DateTimeImmutable::createFromFormat(
        '!g:i A, j F, Y',
        $regionalIssued,
        new DateTimeZone('Asia/Manila')
    );
    $isCurrent = $issued instanceof DateTimeImmutable
        && $issued <= $now
        && $now->getTimestamp() - $issued->getTimestamp() <= 86400;
    $regionalIsCurrent = $isCurrent;

    if ($isCurrent) {
        $periods = [];
        foreach (
            $xpath->query(
                '//div[contains(concat(" ", normalize-space(@class), " "), " regional-forecast ")]'
            ) as $forecastNode
        ) {
            $class = ' ' . $forecastNode->getAttribute('class') . ' ';
            $period = str_contains($class, ' night ') ? 'night' : (str_contains($class, ' day ') ? 'day' : '');
            $condition = $xpath->query(
                './/span[contains(concat(" ", normalize-space(@class), " "), " description ")]',
                $forecastNode
            )->item(0);
            $low = $xpath->query(
                './/span[contains(concat(" ", normalize-space(@class), " "), " low ")]',
                $forecastNode
            )->item(0);
            $high = $xpath->query(
                './/span[contains(concat(" ", normalize-space(@class), " "), " high ")]',
                $forecastNode
            )->item(0);
            $details = [];
            foreach ($xpath->query('.//div[contains(@class, "values-container")]/div', $forecastNode) as $detail) {
                $text = pagasaText($detail);
                if (preg_match('/^Wind Speed:\s*(.+)$/i', $text, $matches)) {
                    $details['wind_speed'] = trim($matches[1]);
                } elseif (preg_match('/^Direction:\s*(.+)$/i', $text, $matches)) {
                    $details['wind_direction'] = trim($matches[1]);
                }
            }

            $lowValue = $low ? pagasaTemperature($low) : null;
            $highValue = $high ? pagasaTemperature($high) : null;
            if ($period !== '' && $condition && $lowValue !== null && $highValue !== null) {
                $periods[$period] = [
                    'condition' => pagasaText($condition),
                    'low' => $lowValue,
                    'high' => $highValue,
                    'wind_speed' => $details['wind_speed'] ?? '',
                    'wind_direction' => $details['wind_direction'] ?? ''
                ];
            }
        }

        if (isset($periods['day'], $periods['night'])) {
            $forecast = ['periods' => $periods];
        }

        $advisorySections = [
            'rainfalls' => 'Heavy rainfall warning',
            'thunderstorms' => 'Thunderstorm advisory',
            'special-forecasts' => 'Special forecast',
            'impact-based-forecasts' => 'Impact-based forecast'
        ];
        foreach ($advisorySections as $sectionId => $label) {
            $section = $xpath->query('//*[@id="' . $sectionId . '"]')->item(0);
            if (!$section) {
                continue;
            }
            foreach ($xpath->query('./div[normalize-space(.) != ""]', $section) as $message) {
                $text = pagasaText($message);
                if ($text !== '' && !in_array($text, array_column($regionalAdvisories, 'message'), true)) {
                    $regionalAdvisories[] = ['label' => $label, 'message' => $text];
                }
            }
        }
    } else {
        $regionalIssued = '';
    }
}

$weatherFetched = $_SESSION['pagasa_weather']['northern_luzon']['fetched'] ?? null;
$weatherChecked = $_SESSION['pagasa_attempt']['northern_luzon'] ?? null;
$weatherDelayed = $weatherChecked && (!$weatherFetched || $weatherChecked > $weatherFetched);
$weatherCheckedLabel = $weatherChecked
    ? (new DateTimeImmutable('@' . $weatherChecked))
        ->setTimezone(new DateTimeZone('Asia/Manila'))
        ->format('M j, g:i A')
    : null;

$pagasaSources = [
    'cyclone' => 'https://www.pagasa.dost.gov.ph/tropical-cyclone/severe-weather-bulletin',
    'flood' => 'https://www.pagasa.dost.gov.ph/flood'
];
$sourceIsFresh = static function (string $key): bool {
    $fetched = $_SESSION['pagasa_weather'][$key]['fetched'] ?? null;
    $attempt = $_SESSION['pagasa_attempt'][$key] ?? null;
    return is_int($fetched)
        && time() - $fetched <= 600
        && (!is_int($attempt) || $attempt <= $fetched);
};
$warningDefaults = [
    'status' => 'unavailable',
    'status_label' => 'Information unavailable',
    'message' => 'PAGASA has not provided a verifiable current status here.',
    'issued' => null,
    'level' => null,
    'source_checked' => null,
    'covers_atok' => false
];
$formatSourceCheck = static function (string $key): ?string {
    $checked = $_SESSION['pagasa_attempt'][$key] ?? $_SESSION['pagasa_weather'][$key]['fetched'] ?? null;
    return is_int($checked)
        ? (new DateTimeImmutable('@' . $checked))->setTimezone(new DateTimeZone('Asia/Manila'))->format('g:i A, j M')
        : null;
};
$weatherWarnings = [
    'cyclone' => array_merge($warningDefaults, ['label' => 'Tropical cyclone', 'url' => $pagasaSources['cyclone'], 'source_checked' => $formatSourceCheck('cyclone')]),
    'rainfall' => array_merge($warningDefaults, ['label' => 'Heavy rainfall · Northern Luzon', 'url' => $pagasaUrl, 'source_checked' => $formatSourceCheck('northern_luzon')]),
    'flood' => array_merge($warningDefaults, ['label' => 'Flood · Ambuklao-Binga-San Roque basin', 'url' => $pagasaSources['flood'], 'source_checked' => $formatSourceCheck('flood')]),
    'thunderstorm' => array_merge($warningDefaults, ['label' => 'Thunderstorm · Northern Luzon', 'url' => $pagasaUrl, 'source_checked' => $formatSourceCheck('northern_luzon')])
];
$atokWarningMessages = [];
$issueInText = static function (string $text) use ($zone, $now): ?string {
    if (!preg_match('/Issued at\s*:?\s*(\d{1,2}:\d{2}\s*[AP]M[,]?\s*\d{1,2}\s+\w+[,.]?\s*\d{4})/i', $text, $matches)) {
        return null;
    }
    $dateText = preg_replace('/\s+/', ' ', str_replace(',', '', trim($matches[1]))) ?? '';
    foreach (['!g:i A j F Y', '!g:i A d F Y'] as $format) {
        $issued = DateTimeImmutable::createFromFormat($format, $dateText, $zone);
        if ($issued instanceof DateTimeImmutable && $issued <= $now && $now->getTimestamp() - $issued->getTimestamp() <= 86400) {
            return $issued->format('g:i A, j F Y');
        }
    }
    return null;
};
$setOfficialWarning = static function (
    string $key,
    string $label,
    string $message,
    ?string $issued,
    bool $coversAtok
) use (&$weatherWarnings, &$atokWarningMessages): void {
    $level = null;
    foreach (['red', 'orange', 'yellow'] as $candidate) {
        if (preg_match('/\b' . $candidate . '\b.{0,30}\b(?:warning|alert)\b|\b(?:warning|alert)\b.{0,30}\b' . $candidate . '\b/i', $message)) {
            $level = ucfirst($candidate);
            break;
        }
    }
    $explicitlyNoWarning = preg_match(
        '/\bno active tropical cyclone\b|\bno (?:active )?(?:heavy rainfall )?(?:warning|advisory)\b|\bnon-flood watch\b/i',
        $message
    ) === 1;
    $status = $explicitlyNoWarning && $level === null ? 'none' : 'active';
    $weatherWarnings[$key] = [
        'label' => $label,
        'url' => $weatherWarnings[$key]['url'],
        'status' => $status,
        'status_label' => $status === 'none'
            ? 'No active warning listed'
            : ($level ? $level . ' warning issued' : 'Official advisory issued'),
        'message' => $message,
        'issued' => $issued,
        'level' => $level ? strtolower($level) : null,
        'source_checked' => $weatherWarnings[$key]['source_checked'],
        'covers_atok' => $status === 'active' && $coversAtok
    ];
    if ($status === 'active' && $coversAtok) {
        $atokWarningMessages[] = $label . ': ' . $message;
    }
};

$cycloneHtml = fetchPagasa('cyclone', $pagasaSources['cyclone']);
$weatherWarnings['cyclone']['source_checked'] = $formatSourceCheck('cyclone');
if ($cycloneHtml && $sourceIsFresh('cyclone')) {
    $cycloneDocument = new DOMDocument();
    $cycloneDocument->loadHTML('<?xml encoding="UTF-8">' . $cycloneHtml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
    $cyclonePath = new DOMXPath($cycloneDocument);
    $mainContent = $cyclonePath->query(
        '//*[contains(concat(" ", normalize-space(@class), " "), " tropical-cyclone-weather-bulletin-page ")]//*[contains(concat(" ", normalize-space(@class), " "), " article-content ")]'
    )->item(0);
    if ($mainContent) {
        $cycloneText = pagasaText($mainContent);
        if (preg_match('/No Active Tropical Cyclone within the Philippine Area of Responsibility/i', $cycloneText)) {
            $setOfficialWarning(
                'cyclone',
                'Tropical cyclone',
                'No active tropical cyclone within the Philippine Area of Responsibility, according to the current PAGASA bulletin.',
                null,
                false
            );
        } elseif (
            preg_match('/Tropical Cyclone Bulletin No\\.|Tropical Cyclone Warning Signal|Tropical Cyclone Wind Signal/i', $cycloneText) &&
            ($cycloneIssued = $issueInText($cycloneText)) !== null
        ) {
            $setOfficialWarning(
                'cyclone',
                'Tropical cyclone',
                $cycloneText,
                $cycloneIssued,
                preg_match('/\b(Atok|Benguet|Cordillera)\b/i', $cycloneText) === 1
            );
        }
    }
}

$floodHtml = fetchPagasa('flood', $pagasaSources['flood']);
$weatherWarnings['flood']['source_checked'] = $formatSourceCheck('flood');
if ($floodHtml && $sourceIsFresh('flood')) {
    $floodDocument = new DOMDocument();
    $floodDocument->loadHTML('<?xml encoding="UTF-8">' . $floodHtml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
    $floodPath = new DOMXPath($floodDocument);
    foreach ($floodPath->query('//table//tr[td]') as $floodRow) {
        $cells = $floodPath->query('./td', $floodRow);
        if ($cells->length < 2 || !preg_match('/Ambuklao.{0,40}Binga.{0,40}San Roque/i', pagasaText($cells->item(0)))) {
            continue;
        }
        $basinStatus = pagasaText($cells->item(1));
        if (preg_match('/^(Non-Flood Watch|Flood Outlook|Flood Advisory|Flood Warning|Critical Flood Warning)\b/i', $basinStatus)) {
            $setOfficialWarning(
                'flood',
                'Flood · Ambuklao-Binga-San Roque basin',
                $basinStatus . '. PAGASA basin status is not a street-level flood prediction for Atok.',
                null,
                false
            );
        }
        break;
    }
}

if ($regionalIsCurrent && $sourceIsFresh('northern_luzon') && isset($xpath)) {
    foreach ([
        'rainfall' => ['rainfalls', 'Heavy rainfall warning · Northern Luzon', 'no heavy rainfall warning issued'],
        'thunderstorm' => ['thunderstorms', 'Thunderstorm · Northern Luzon', 'no thunderstorm advisory issued']
    ] as $warningKey => [$sectionId, $label, $nonePattern]) {
        $section = $xpath->query('//*[@id="' . $sectionId . '"]')->item(0);
        if (!$section) {
            continue;
        }
        $messages = [];
        foreach ($xpath->query('./div[normalize-space(.) != ""]', $section) as $messageNode) {
            $message = pagasaText($messageNode);
            if ($message !== '') {
                $messages[] = $message;
            }
        }
        $message = implode(' ', array_unique($messages));
        if ($message === '') {
            continue;
        }
        $issued = $issueInText($message) ?? $regionalIssued;
        if (preg_match('/' . $nonePattern . '/i', $message)) {
            $setOfficialWarning($warningKey, $label, $message, $issued, false);
        } elseif (
            preg_match('/\b(?:warning|advisory)\b/i', $message) &&
            preg_match('/\b(?:yellow|orange|red|warning|advisory)\b/i', $message)
        ) {
            $coversAtok = preg_match('/\b(Atok|Benguet|Cordillera)\b/i', $message) === 1;
            $setOfficialWarning($warningKey, $label, $message, $issued, $coversAtok);
        } elseif ($warningKey === 'thunderstorm' && preg_match('/Thunderstorm Information/i', $message)) {
            $weatherWarnings[$warningKey] = [
                'label' => $label,
                'url' => $pagasaUrl,
                'status' => 'unavailable',
                'status_label' => 'Information bulletin · warning status not verified',
                'message' => $message,
                'issued' => $issueInText($message),
                'source_checked' => $weatherWarnings[$warningKey]['source_checked'],
                'covers_atok' => false
            ];
        }
    }
}

// Keep the national synopsis, weather and winds from the same dated issue.
$bulletin = null;
$national = fetchPagasa('national', 'https://www.pagasa.dost.gov.ph/weather');
if ($national) {
    $doc = new DOMDocument();
    $doc->loadHTML('<?xml encoding="UTF-8">' . $national, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
    $path = new DOMXPath($doc);
    $stamp = $path->query('//b[contains(.,"Issued at:")]')->item(0);
    $synopsis = $path->query('//div[normalize-space(.)="Synopsis"]/following-sibling::div[1]')->item(0);
    $issue = $stamp ? DateTimeImmutable::createFromFormat('!g:i A, d F Y', trim(str_replace('Issued at:', '', pagasaText($stamp))), $zone) : false;
    // PAGASA occasionally posts the next issue a few minutes early.
    if ($issue && $issue > $now) unset($_SESSION['pagasa_weather']['national']);
    if ($issue && $issue <= $now && $now->getTimestamp() - $issue->getTimestamp() < 86400 && $synopsis) {
        $bulletin = ['issued'=>$issue->format('g:i A, d F Y'), 'synopsis'=>pagasaText($synopsis)];
        foreach (['weather'=>'Forecast Weather Conditions','wind'=>'Forecast Wind and Coastal Water Conditions'] as $kind=>$heading) {
            $best = 0;
            $rows = $path->query("//h3[normalize-space(.)='$heading']/following-sibling::table[1]//tr[td]");
            foreach ($rows as $row) {
                $cells = [];
                foreach ($path->query('./td', $row) as $cell) $cells[] = pagasaText($cell);
                if (count($cells) !== 4) continue;
                $score = 0;
                foreach (['rest of the country','rest of Luzon','Northern Luzon','Cordillera','CAR','Benguet','Atok'] as $rank=>$place) {
                    if (preg_match('/\b'.preg_quote($place,'/').'\b/i', $cells[0])) $score = $rank + 1;
                }
                if ($score > $best) {
                    $bulletin[$kind] = $cells;
                    $best = $score;
                }
            }
        }
        if (empty($bulletin['weather'])) $bulletin = null;
    }
}
$mapArea = json_decode(file_get_contents(__DIR__.'/../assets/data/atok.geojson'), true);
[$latSun, $lngSun] = $mapArea['properties']['opening_view'];
$rise = date_sun_info($now->setTime(12, 0)->getTimestamp(), $latSun, $lngSun)['sunrise'];
