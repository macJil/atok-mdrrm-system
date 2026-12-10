<?php
require __DIR__ . '/../includes/session.php';
requireRole('staff');
require_once __DIR__ . '/../map/boundary.php';

$pageTitle = 'Atok weather';
$area = in_array($_GET['barangay'] ?? '', BARANGAYS, true) ? $_GET['barangay'] : '';
require __DIR__ . '/../includes/header.php';
require __DIR__ . '/tabs.php';
require __DIR__ . '/../includes/weather.php';
?>
<section class="dashboard-card pagasa-panel" data-live="weather" aria-labelledby="weather-title">
    <h2 class="h4" id="weather-title">Official weather warnings</h2>
    <p>Only warning levels explicitly published by PAGASA are shown. Gray means this page cannot verify a local status; open the official bulletin for confirmation.</p>
    <div class="weather-warning-grid" aria-label="PAGASA weather warning status">
        <?php foreach ($weatherWarnings as $warning): ?>
            <?php
            $warningClass = match ($warning['status']) {
                'active' => $warning['level'] ? 'weather-warning-level-' . $warning['level'] : 'weather-warning-active',
                'none' => 'weather-warning-none',
                default => 'weather-warning-unavailable'
            };
            ?>
            <article class="weather-warning <?= $warningClass ?>">
                <h3><?= h($warning['label']) ?></h3>
                <p><strong><?= h($warning['status_label']) ?></strong></p>
                <p><?= h($warning['message']) ?></p>
                <a href="<?= h($warning['url']) ?>" target="_blank" rel="noopener noreferrer">Open PAGASA source</a>
                <?php if ($warning['issued']): ?><p class="small mb-0">Issued at <?= h($warning['issued']) ?> PHT</p><?php endif; ?>
                <?php if ($warning['source_checked']): ?><p class="small mb-0">Source checked at <?= h($warning['source_checked']) ?> PHT</p><?php endif; ?>
            </article>
        <?php endforeach; ?>
    </div>
    <?php if ($atokWarningMessages): ?>
        <aside class="weather-dashboard-warning" role="alert">
            <strong>Official PAGASA warning explicitly mentions Atok or Benguet:</strong>
            <ul class="mb-0"><?php foreach ($atokWarningMessages as $warningMessage): ?><li><?= h($warningMessage) ?></li><?php endforeach; ?></ul>
        </aside>
    <?php endif; ?>

    <?php if ($bulletin): ?>
        <details class="weather-forecast-details mt-3">
            <summary>Weather forecast</summary>
            <?php $forecastHeading = 'weather-forecast-heading'; require __DIR__ . '/../includes/forecast.php'; ?>
            <?php if ($forecast): ?>
                <details class="mb-3">
                    <summary>Northern Luzon day and night temperatures</summary>
                    <p>Regional forecast issued <?= h($regionalIssued) ?></p>
                    <?php foreach (['day' => 'Day', 'night' => 'Night'] as $period => $label): ?>
                        <p><?= h($label) ?> · <?= h($forecast['periods'][$period]['low']) ?>–<?= h($forecast['periods'][$period]['high']) ?> °C</p>
                    <?php endforeach; ?>
                </details>
            <?php endif; ?>
        </details>
    <?php else: ?>
        <details class="weather-forecast-details mt-3">
            <summary>Weather forecast</summary>
            <h3 class="h5 mt-3" id="weather-forecast-heading">PAGASA Northern Luzon regional forecast</h3>
            <p class="pagasa-location">Published area: Northern Luzon, including Atok. These are regional forecast values, not measurements taken in Atok.</p>
            <?php if ($regionalIssued): ?><p class="pagasa-issued"><strong>Issued at: <?= h($regionalIssued) ?></strong></p><?php endif; ?>
            <?php if ($weatherCheckedLabel): ?><p class="small">Last source check: <?= h($weatherCheckedLabel) ?> Philippine time.</p><?php endif; ?>
            <?php if ($weatherDelayed): ?><p role="status">PAGASA could not be reached on the latest check. Check the official bulletin for urgent updates.</p><?php endif; ?>
            <?php if ($forecast): ?>
                <div class="pagasa-forecast-grid">
                    <?php foreach (['night' => 'Night forecast', 'day' => 'Day forecast'] as $period => $label): ?>
                        <?php $periodForecast = $forecast['periods'][$period]; ?>
                        <article class="pagasa-forecast">
                            <h4 class="h5"><?= h($label) ?></h4>
                            <p class="pagasa-condition"><?= h($periodForecast['condition']) ?></p>
                            <p class="mb-2"><strong>Regional temperature range:</strong> <?= h($periodForecast['low']) ?>–<?= h($periodForecast['high']) ?> °C</p>
                            <p class="mb-0"><strong>Wind:</strong> <?= h($periodForecast['wind_speed']) ?>, <?= h($periodForecast['wind_direction']) ?></p>
                        </article>
                    <?php endforeach; ?>
                </div>
            <?php else: ?>
                <p role="status">A current PAGASA Northern Luzon regional forecast could not be verified. No forecast values are shown.</p>
            <?php endif; ?>
            <p class="small"><strong>Source:</strong> <a href="<?= h($pagasaUrl) ?>" target="_blank" rel="noopener noreferrer">DOST-PAGASA Northern Luzon regional forecast</a>. Use the official page for urgent warnings.</p>
        </details>
    <?php endif; ?>
</section>

<section class="mt-4" data-live="point-weather" aria-labelledby="local-heading">
    <h2 id="local-heading">Weather by location</h2>
    <p>Search for an Atok landmark or click the map. Readings are Open-Meteo model estimates, not live station measurements or official warnings. The page checks every five seconds; estimate times can repeat while the provider model is unchanged.</p>
    <?php require __DIR__ . '/../map/search-controls.php'; ?>
    <div class="weather-location-layout">
        <div class="weather-map-column">
            <button type="button" id="show-atok" class="btn btn-outline-secondary mb-2">Show all Atok</button>
            <div id="community-map" aria-label="Atok weather location map"></div>
            <small id="tile-message"></small>
        </div>
        <aside class="weather-location-panel" aria-labelledby="weather-place">
            <h3 id="weather-place">Select a location</h3>
            <p id="point-status" role="status" aria-live="polite">Weather readings appear here after you select a map point.</p>
            <div id="weather-readings" hidden>
                <p>Selected-point estimate time: <strong id="weather-estimate-time"></strong> PHT</p>
                <p>Website checked: <strong id="weather-checked-time"></strong> PHT</p>
                <p>Open-Meteo data last fetched: <strong id="weather-source-time"></strong> PHT</p>
                <dl class="weather-current-grid">
                    <div><dt>Condition</dt><dd data-reading="condition"></dd></div>
                    <div><dt>Temperature estimate</dt><dd data-reading="temperature"></dd></div>
                    <div><dt>Precipitation chance</dt><dd data-reading="precipitation_probability"></dd></div>
                    <div><dt>Rainfall, past hour</dt><dd data-reading="precipitation"></dd></div>
                    <div><dt>Humidity</dt><dd data-reading="humidity"></dd></div>
                    <div><dt>Wind speed</dt><dd data-reading="wind_speed"></dd></div>
                    <div><dt>Wind gust</dt><dd data-reading="wind_gust"></dd></div>
                    <div><dt>Wind direction</dt><dd data-reading="wind_direction"></dd></div>
                </dl>
                <h4 class="h5">Estimated accumulated rainfall</h4>
                <dl class="weather-rain-totals">
                    <div><dt>Previous 1 hour</dt><dd data-rain-total="previous_1h"></dd></div>
                    <div><dt>Previous 3 hours</dt><dd data-rain-total="previous_3h"></dd></div>
                    <div><dt>Previous 6 hours</dt><dd data-rain-total="previous_6h"></dd></div>
                    <div><dt>Previous 24 hours</dt><dd data-rain-total="previous_24h"></dd></div>
                </dl>
                <h4 class="h5">Estimated rainfall · next six hours</h4>
                <div class="table-responsive">
                    <table class="table table-sm">
                        <thead><tr><th>Time (PHT)</th><th>Rain chance</th><th>Rainfall</th></tr></thead>
                        <tbody id="weather-next-hours"></tbody>
                    </table>
                </div>
                <form action="point-weather.php" method="post" target="_blank">
                    <?= csrfField() ?>
                    <input type="hidden" name="snapshot"><input type="hidden" name="delayed">
                    <button class="btn btn-outline-primary" id="weather-print" disabled>Print weather summary (PDF)</button>
                </form>
            </div>
        </aside>
    </div>
    <div id="weather-history" hidden>
        <h3 class="h5 mt-3">Latest five weather checks</h3>
        <p>Each row includes both the website check time and estimate time. Repeated estimate times mean the model data has not advanced between checks.</p>
        <div class="table-responsive">
            <table class="table">
                <caption class="caption-top">Open-Meteo model estimates · Philippine time</caption>
                <thead id="weather-columns"></thead><tbody id="weather-rows"></tbody>
            </table>
        </div>
        <p class="mb-0">Source: <a href="https://open-meteo.com/">Open-Meteo</a> (<a href="https://creativecommons.org/licenses/by/4.0/">CC BY 4.0</a>). Official warning classifications are shown only from PAGASA.</p>
    </div>
</section>
<link rel="stylesheet" href="../assets/vendor/leaflet/leaflet.css">
<script src="../assets/vendor/leaflet/leaflet.js"></script>
<script src="../assets/js/map.js?v=10"></script>
<script src="../assets/js/place-search.js"></script>
<script type="application/json" id="weather-settings"><?= json_encode(['boundary' => atokBoundary(), 'key' => $cartoApiKey ?? ''], JSON_HEX_TAG) ?></script>
<script src="../assets/js/point-weather.js?v=5"></script>
<?php require __DIR__ . '/../includes/footer.php'; ?>
