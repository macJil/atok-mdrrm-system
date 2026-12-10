<?php if (!isset($bulletin)) return; ?>
<h2 class="h4 fw-bold mb-1" id="<?= h($forecastHeading) ?>">WEATHER FORECAST</h2>
<p>Issued at <?= h($bulletin['issued']) ?></p>
<p><?= h($bulletin['synopsis']) ?></p>
<?php [$coverage, $conditions, $cause, $impacts] = $bulletin['weather']; ?>
<?php $coverageSubject = preg_match('/^Metro Manila\b/i', $coverage) ? $coverage : 'The ' . $coverage; ?>
<p><?= h($coverageSubject) ?> will experience <?= h(rtrim($conditions, '.')) ?><?php if ($cause): ?> caused by the <?= h(rtrim($cause, '.')) ?><?php endif; ?>.
    <?= h(rtrim($impacts, '.')) ?><?= $impacts ? '.' : '' ?></p>
<?php if (isset($bulletin['wind'])): ?>
    <?php [$windArea, $speed, $direction] = $bulletin['wind']; ?>
    <p>Meanwhile, <?= h(strtolower($speed)) ?> winds blowing from the <?= h($direction) ?> will prevail over <?= h($windArea) ?>.</p>
<?php endif; ?>
<?php if (is_int($rise)): ?>
    <p>The sun will rise at <?= h($now->setTimestamp($rise)->format('g:i A')) ?>.</p>
<?php endif; ?>
<p><strong>Source:</strong> <a href="https://www.pagasa.dost.gov.ph/weather" target="_blank" rel="noopener">DOST-PAGASA</a></p>
<?php if (($_SESSION['pagasa_attempt']['national'] ?? 0) > ($_SESSION['pagasa_weather']['national']['fetched'] ?? 0)): ?>
    <p role="status">Showing the last available bulletin. The latest check failed.</p>
<?php endif; ?>
