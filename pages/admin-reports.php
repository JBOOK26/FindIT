<?php

require __DIR__ . '/../includes/admin-reports.php';
require __DIR__ . '/../includes/admin-navigation.php';

requireAdminReportMethod('GET');
$pdo = appDatabase();
$filters = ['q' => '', 'type' => '', 'category' => '', 'status' => '', 'attention' => ''];
$categories = [];
$results = null;
$error = '';

try {
    [$filters, $page] = adminReportFilters($_GET);
    $categories = $pdo->query('SELECT id, name FROM categories ORDER BY name')->fetchAll(PDO::FETCH_ASSOC);
    $results = loadAdminReportPage($pdo, $filters, $page);
} catch (InvalidArgumentException $exception) {
    http_response_code(400);
    $error = 'Choose valid search and filter values.';
} catch (PDOException $exception) {
    http_response_code(503);
    error_log('FindIT could not load administrator reports.');
    $error = 'Reports are temporarily unavailable. Please try again.';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Manage Reports | FindIT</title>
    <link rel="stylesheet" href="../assets/css/findit.css?v=33">
    <script src="../assets/js/findit-ui.js?v=31" defer></script>
</head>
<body class="admin-interface page-reports">
<main class="staff-workspace">
    <?php renderAdminNavigation($pdo, 'reports'); ?>
    <header class="feed-heading">
        <div>
            <h1>Manage reports</h1>
            <p class="intro">Search campus reports and review items that need staff attention.</p>
        </div>
    </header>

    <form class="glass staff-filters" method="get" role="search" aria-label="Search and filter reports">
        <div class="staff-search">
            <label for="q">Search title, description, or location</label>
            <div class="search-field">
                <span class="icon-search" aria-hidden="true"></span>
                <input type="search" id="q" name="q" maxlength="120" value="<?= claimHtml($filters['q']) ?>">
            </div>
        </div>
        <div>
            <label for="type">Item type</label>
            <select id="type" name="type">
                <option value="">All types</option>
                <option value="lost" <?= $filters['type'] === 'lost' ? 'selected' : '' ?>>Lost</option>
                <option value="found" <?= $filters['type'] === 'found' ? 'selected' : '' ?>>Found</option>
            </select>
        </div>
        <div>
            <label for="category">Category</label>
            <select id="category" name="category">
                <option value="">All categories</option>
                <?php foreach ($categories as $category): ?>
                    <option value="<?= (int) $category['id'] ?>" <?= $filters['category'] === (string) $category['id'] ? 'selected' : '' ?>><?= claimHtml($category['name']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div>
            <label for="status">Status</label>
            <select id="status" name="status">
                <option value="">All statuses</option>
                <?php foreach (ADMIN_REPORT_STATUSES as $status => $label): ?>
                    <option value="<?= $status ?>" <?= $filters['status'] === $status ? 'selected' : '' ?>><?= $label ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div>
            <label for="attention">Review queue</label>
            <select id="attention" name="attention">
                <option value="">All reports</option>
                <option value="pending" <?= $filters['attention'] === 'pending' ? 'selected' : '' ?>>Pending claim review</option>
            </select>
        </div>
        <div class="actions staff-filter-actions">
            <button type="submit">Apply filters</button>
            <a class="button-secondary" href="admin-reports.php">Clear filters</a>
        </div>
    </form>

    <?php if ($error !== ''): ?>
        <p class="error" role="alert"><?= claimHtml($error) ?></p>
    <?php elseif ($results['reports'] === []): ?>
        <section class="empty glass">
            <h2>No reports found</h2>
            <p>Try a different search term or clear your filters.</p>
        </section>
    <?php else: ?>
        <section aria-labelledby="staff-report-results">
            <h2 id="staff-report-results"><?= number_format($results['total']) ?> <?= $results['total'] === 1 ? 'report' : 'reports' ?></h2>
            <div class="staff-report-list">
                <?php foreach ($results['reports'] as $report): ?>
                    <article class="staff-report-row glass">
                        <div>
                            <div class="feed-post-meta">
                                <span class="badge" data-kind="<?= claimHtml($report['item_type']) ?>"><?= claimHtml(ucfirst($report['item_type'])) ?></span>
                                <span class="badge status" data-status="<?= claimHtml($report['status']) ?>"><?= ADMIN_REPORT_STATUSES[$report['status']] ?></span>
                                <?php if ($report['pending_claim']): ?>
                                    <span class="badge staff-attention">Pending claim review</span>
                                <?php endif; ?>
                            </div>
                            <h3><?= claimHtml($report['title']) ?></h3>
                            <p class="match-meta">
                                <?= claimHtml($report['category_name']) ?> &middot; <?= claimHtml($report['location']) ?>
                                &middot; <?= claimHtml(date('M j, Y', strtotime($report['created_at']))) ?>
                            </p>
                        </div>
                        <a class="button-secondary" href="admin-report-details.php?id=<?= rawurlencode((string) $report['id']) ?>">
                            Review report<span class="admin-match-sr-only"> <?= claimHtml($report['title']) ?></span>
                        </a>
                    </article>
                <?php endforeach; ?>
            </div>
        </section>
        <?php if ($results['pages'] > 1): ?>
            <nav class="pagination glass" aria-label="Report result pages">
                <?php if ($results['page'] > 1): ?>
                    <a class="button-secondary" rel="prev" href="<?= claimHtml(adminReportListUrl($filters, $results['page'] - 1)) ?>">Previous</a>
                <?php endif; ?>
                <span>Page <?= $results['page'] ?> of <?= $results['pages'] ?></span>
                <?php if ($results['page'] < $results['pages']): ?>
                    <a class="button-secondary" rel="next" href="<?= claimHtml(adminReportListUrl($filters, $results['page'] + 1)) ?>">Next</a>
                <?php endif; ?>
            </nav>
        <?php endif; ?>
    <?php endif; ?>
</main>
</body>
</html>
