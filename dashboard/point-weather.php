<?php
require __DIR__ . '/../includes/session.php';
requireRole('staff');
require_once __DIR__ . '/../map/boundary.php';

$_SESSION['weather_signing_key'] ??= bin2hex(random_bytes(32));
$key = $_SESSION['weather_signing_key'];
session_write_close();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $entries = json_decode(posted('snapshot'), true);
    if (!is_array($entries) || !$entries || count($entries) > 5) {
        http_response_code(400);
        exit('Select a location before printing.');
    }

    $rows = [];
    foreach ($entries as $entry) {
        $snapshot = $entry['snapshot'] ?? null;
        $signature = $entry['signature'] ?? null;
        if (!is_string($snapshot) || !is_string($signature) ||
            !hash_equals(hash_hmac('sha256', $snapshot, $key), $signature)) {
            http_response_code(400);
            exit('Refresh the weather checks before printing.');
        }
        $sample = json_decode($snapshot, true);
        $data ??= $sample;
        if (
            !is_array($sample) ||
            ($sample['point'] ?? null) !== ($data['point'] ?? null) ||
            !isset($sample['row']) ||
            !is_array($sample['row'])
        ) {
            http_response_code(400);
            exit('Print checks for one selected location.');
        }
        $rows[] = $sample['row'];
    }

    require __DIR__ . '/../includes/report_pdf.php';
    $pdf = startOfficeReport('Atok Weather Planning Summary');
    $pdf->fields(['Selected place' => $data['place'], 'Coordinates' => $data['point']]);
    $pdf->lineText('Open-Meteo model estimates. Website checked: ' . $data['checked'] . ' PHT.');
    $pdf->lineText('Estimate time: ' . $data['estimate_time'] . ' PHT. Provider data fetched: ' . $data['source_checked'] . ' PHT.');
    $pdf->section('Latest five checks');
    $pdf->table(
        $data['headers'],
        $rows,
        [20,20,28,12,16,16,14,14,16,20]
    );
    $pdf->section('Estimated rainfall totals at estimate time');
    $rainRows = [];
    foreach (['1 hour' => 'previous_1h', '3 hours' => 'previous_3h', '6 hours' => 'previous_6h', '24 hours' => 'previous_24h'] as $label => $keyName) {
        $amount = $data['accumulations'][$keyName] ?? null;
        $rainRows[] = [$label, is_numeric($amount) ? number_format((float) $amount, 1) . ' mm' : 'Unavailable'];
    }
    $pdf->table(['Period', 'Estimated rainfall'], $rainRows, [88,88]);
    if (!empty($data['next_hours'])) {
        $pdf->section('Estimated rainfall for the next six hours');
        $futureRows = array_map(
            static fn(array $hour): array => [
                $hour['time'],
                is_numeric($hour['probability']) ? $hour['probability'] . '%' : 'Unavailable',
                is_numeric($hour['precipitation']) ? number_format((float) $hour['precipitation'], 1) . ' mm' : 'Unavailable'
            ],
            $data['next_hours']
        );
        $pdf->table(['Hour (PHT)', 'Rain chance', 'Rainfall estimate'], $futureRows, [58,59,59]);
    }
    $pdf->lineText('Rainfall, precipitation probability, humidity, wind and temperature are model estimates, not station observations or official warnings.');
    if (posted('delayed') === '1') {
        $pdf->lineText('The latest request failed. The five-check table contains the last successful readings.');
    }
    $pdf->Output('I', 'atok-weather-summary.pdf');
    exit;
}

$lat = filter_input(INPUT_GET, 'lat', FILTER_VALIDATE_FLOAT);
$lng = filter_input(INPUT_GET, 'lng', FILTER_VALIDATE_FLOAT);
if (!is_float($lat) || !is_float($lng) || !insideAtok($lat, $lng)) {
    jsonResponse(['error' => 'Choose a point inside Atok.'], 400);
}

$fields = [
    'weather_code',
    'temperature_2m',
    'precipitation',
    'precipitation_probability',
    'relative_humidity_2m',
    'wind_speed_10m',
    'wind_direction_10m',
    'wind_gusts_10m'
];
$params = [
    'latitude' => $lat,
    'longitude' => $lng,
    'timezone' => 'Asia/Manila',
    'past_days' => 2,
    'forecast_days' => 2,
    'hourly' => implode(',', $fields)
];
$cache = sys_get_temp_dir() . '/atok-hourly-v2-' . hash('sha256', sprintf('%.5f,%.5f', $lat, $lng));
$sourceChecked = is_file($cache) ? (int) filemtime($cache) : 0;
$hourly = [];
if ($sourceChecked && time() - $sourceChecked < 300) {
    $cached = file_get_contents($cache);
    if (is_string($cached)) {
        $hourly = json_decode($cached, true) ?: [];
    }
}

if (empty($hourly['time'])) {
    if (!function_exists('curl_init')) {
        jsonResponse(['error' => 'Weather connection is unavailable. Try again when internet access is restored.'], 503);
    }
    $curl = curl_init('https://api.open-meteo.com/v1/forecast?' . http_build_query($params));
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_TIMEOUT => 8,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS
    ]);
    $body = curl_exec($curl);
    $httpStatus = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    $curlError = curl_error($curl);
    $response = is_string($body) ? json_decode($body, true) : null;
    $hourly = is_array($response) && is_array($response['hourly'] ?? null) ? $response['hourly'] : [];

    if ($httpStatus !== 200 || empty($hourly['time'])) {
        error_log('Open-Meteo forecast request failed: ' . ($curlError ?: 'HTTP ' . $httpStatus));
        jsonResponse(['error' => 'Weather estimates are temporarily unavailable. The map and other reports remain usable.'], 503);
    }
    $sourceChecked = time();
    $encoded = json_encode($hourly, JSON_THROW_ON_ERROR);
    if (file_put_contents($cache, $encoded, LOCK_EX) === false) {
        error_log('Open-Meteo hourly cache could not be written.');
    }
}

$zone = new DateTimeZone('Asia/Manila');
$now = new DateTimeImmutable('now', $zone);
$times = $hourly['time'] ?? [];
$estimateIndex = null;
foreach ($times as $index => $time) {
    if (!is_string($time) || $time > $now->format('Y-m-d\TH:i')) {
        continue;
    }
    $estimateIndex = $index;
}
if ($estimateIndex === null) {
    jsonResponse(['error' => 'No current or recent weather estimate is available for this point.'], 503);
}

$metric = static function (string $field, int $index) use ($hourly): ?float {
    $values = $hourly[$field] ?? null;
    if (!is_array($values) || !isset($values[$index]) || !is_numeric($values[$index])) {
        return null;
    }
    return (float) $values[$index];
};
$accumulateRain = static function (int $hours) use ($metric, $estimateIndex): ?float {
    if ($estimateIndex + 1 < $hours) {
        return null;
    }
    $total = 0.0;
    for ($index = $estimateIndex - $hours + 1; $index <= $estimateIndex; $index++) {
        $amount = $metric('precipitation', $index);
        if ($amount === null) {
            return null;
        }
        $total += $amount;
    }
    return round($total, 1);
};
$compass = static function (?float $degrees): ?string {
    if ($degrees === null) {
        return null;
    }
    return ['N', 'NE', 'E', 'SE', 'S', 'SW', 'W', 'NW'][(int) round($degrees / 45) % 8];
};
$conditions = [
    0 => 'Clear', 1 => 'Mainly clear', 2 => 'Partly cloudy', 3 => 'Overcast',
    45 => 'Fog', 48 => 'Rime fog', 51 => 'Light drizzle', 53 => 'Drizzle',
    55 => 'Dense drizzle', 56 => 'Freezing drizzle', 57 => 'Freezing drizzle',
    61 => 'Light rain', 63 => 'Rain', 65 => 'Heavy rain', 66 => 'Freezing rain',
    67 => 'Freezing rain', 71 => 'Light snow', 73 => 'Snow', 75 => 'Heavy snow',
    77 => 'Snow grains', 80 => 'Light showers', 81 => 'Showers', 82 => 'Violent showers',
    85 => 'Snow showers', 86 => 'Heavy snow showers', 95 => 'Thunderstorm',
    96 => 'Thunderstorm with hail', 99 => 'Thunderstorm with hail'
];
$weatherCode = $metric('weather_code', $estimateIndex);
$direction = $compass($metric('wind_direction_10m', $estimateIndex));
$condition = $weatherCode === null ? null : ($conditions[(int) $weatherCode] ?? null);
$estimateTime = str_replace('T', ' ', $times[$estimateIndex]);
$place = is_string($_GET['place'] ?? null) ? mb_substr(trim($_GET['place']), 0, 160) : '';
$checked = $now->format('Y-m-d H:i:s');
$sourceCheckedLabel = (new DateTimeImmutable('@' . $sourceChecked))
    ->setTimezone($zone)
    ->format('Y-m-d H:i:s');
$format = static fn(?float $value, string $unit = ''): string => $value === null
    ? 'Unavailable'
    : rtrim(rtrim(number_format($value, 1, '.', ''), '0'), '.') . $unit;
$wind = $metric('wind_speed_10m', $estimateIndex);
$gust = $metric('wind_gusts_10m', $estimateIndex);

$row = [
    $checked,
    $estimateTime,
    $condition ?? 'Unavailable',
    $format($metric('temperature_2m', $estimateIndex)),
    $format($metric('precipitation_probability', $estimateIndex)),
    $format($metric('precipitation', $estimateIndex)),
    $format($metric('relative_humidity_2m', $estimateIndex)),
    $format($wind),
    $format($gust),
    $direction ?? 'Unavailable'
];
$nextHours = [];
foreach ($times as $index => $time) {
    if (!is_string($time) || $time <= $now->format('Y-m-d\TH:i')) {
        continue;
    }
    $nextHours[] = [
        'time' => str_replace('T', ' ', $time),
        'probability' => $metric('precipitation_probability', $index),
        'precipitation' => $metric('precipitation', $index)
    ];
    if (count($nextHours) === 6) {
        break;
    }
}
$data = [
    'place' => $place ?: 'Selected point',
    'point' => sprintf('%.5f, %.5f', $lat, $lng),
    'checked' => $checked,
    'source_checked' => $sourceCheckedLabel,
    'estimate_time' => $estimateTime,
    'headers' => [
        'Website checked (PHT)',
        'Estimate time (PHT)',
        'Condition',
        'Temp (°C)',
        'Rain chance (%)',
        'Rain (mm, past hour)',
        'Humidity (%)',
        'Wind (km/h)',
        'Gust (km/h)',
        'Direction'
    ],
    'row' => $row,
    'current' => [
        'condition' => $condition,
        'temperature' => $metric('temperature_2m', $estimateIndex),
        'precipitation_probability' => $metric('precipitation_probability', $estimateIndex),
        'precipitation' => $metric('precipitation', $estimateIndex),
        'humidity' => $metric('relative_humidity_2m', $estimateIndex),
        'wind_speed' => $wind,
        'wind_gust' => $gust,
        'wind_direction' => $direction
    ],
    'accumulations' => [
        'previous_1h' => $accumulateRain(1),
        'previous_3h' => $accumulateRain(3),
        'previous_6h' => $accumulateRain(6),
        'previous_24h' => $accumulateRain(24)
    ],
    'next_hours' => $nextHours
];
$snapshot = json_encode($data, JSON_THROW_ON_ERROR);
jsonResponse(['snapshot' => $snapshot, 'signature' => hash_hmac('sha256', $snapshot, $key)]);
