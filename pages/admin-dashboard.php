<?php

require __DIR__ . '/../includes/admin-reports.php';
require __DIR__ . '/../includes/admin-navigation.php';

$administrator = requireAdminReportMethod('GET');
$pdo = appDatabase();

$summary = null;
try {
    $summary = loadAdminReportSummary($pdo);
} catch (PDOException $exception) {
    error_log('FindIT could not load the administrator report summary.');
    http_response_code(503);
}

$cards = [
    'total' => ['Total reports', 'admin-reports.php'],
    'lost' => ['Lost reports', 'admin-reports.php?type=lost'],
    'found' => ['Found reports', 'admin-reports.php?type=found'],
    'open' => ['Open reports', 'admin-reports.php?status=open'],
    'resolved' => ['Resolved reports', 'admin-reports.php?status=resolved'],
    'cancelled' => ['Cancelled reports', 'admin-reports.php?status=cancelled'],
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Admin Dashboard | FindIT</title>
    <link rel="stylesheet" href="../assets/css/findit.css?v=33">
    <script src="../assets/js/findit-ui.js?v=31" defer></script>
</head>
<body class="admin-interface page-dashboard">
<main class="staff-workspace">
    <?php renderAdminNavigation($pdo, 'dashboard'); ?>
    <section class="feed-heading staff-dashboard-heading" aria-labelledby="dashboard-title">
        <div>
            <h1 id="dashboard-title">Admin dashboard</h1>
            <p class="intro">Welcome, <?= claimHtml($administrator['name']) ?>. Review reports, claims, and possible matches across campus.</p>
        </div>
        <div class="actions">
            <a class="button-primary" href="admin-reports.php">Manage reports</a>
            <a class="button-secondary" href="admin-reports.php?attention=pending">Reports with pending claims</a>
        </div>
    </section>

    <section aria-labelledby="report-overview">
        <h2 id="report-overview">Report overview</h2>
        <?php if ($summary === null): ?>
            <p class="message" role="alert">Report totals are temporarily unavailable.</p>
        <?php else: ?>
            <ul class="staff-stats">
                <?php foreach ($cards as $key => [$label, $url]): ?>
                    <li class="glass"><a href="<?= $url ?>">
                        <span><?= $label ?></span>
                        <strong data-stat="<?= $key ?>"><?= number_format((int) $summary[$key]) ?></strong>
                    </a></li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </section>

    <section class="staff-tools" aria-labelledby="staff-tools">
        <h2 id="staff-tools">Review tools</h2>
        <div class="dashboard-actions">
            <a class="shortcut glass" href="admin-matches.php">
                <span class="shortcut-icon icon-search" aria-hidden="true"></span>
                <span class="shortcut-title">Match review</span>
                <span class="shortcut-description">Compare possible Lost and Found matches.</span>
            </a>
            <a class="shortcut glass" href="admin-claims.php">
                <span class="shortcut-icon icon-list" aria-hidden="true"></span>
                <span class="shortcut-title">Manage claims</span>
                <span class="shortcut-description">Review existing claims and record handoffs.</span>
            </a>
        </div>
    </section>
</main>
</body>
</html>
