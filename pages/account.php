<?php
require __DIR__ . '/../includes/auth.php';
$user = requireAuthenticatedUser();
$pdo = appDatabase();
require_once __DIR__ . '/../includes/notification-ui.php';

$isStudent = $user['role'] === 'student';
$showWelcome = $isStudent && ($_SESSION['registration_welcome'] ?? false) === true;
unset($_SESSION['registration_welcome']);
$csrfToken = getCsrfToken();
$reportSummary = null;
$recentReports = [];
$matchHighlight = null;

if ($isStudent) {
    try {
        $summaryQuery = $pdo->prepare("SELECT COUNT(*) AS total,
            COUNT(CASE WHEN status = 'open' AND item_type = 'lost' THEN 1 END) AS open_lost,
            COUNT(CASE WHEN status = 'open' AND item_type = 'found' THEN 1 END) AS open_found
            FROM items WHERE reporter_id = :owner");
        $summaryQuery->execute(['owner' => $user['id']]);
        $summary = $summaryQuery->fetch(PDO::FETCH_ASSOC);

        $recentQuery = $pdo->prepare('SELECT i.id, i.title, i.item_type, i.status, i.created_at, c.name AS category
            FROM items i INNER JOIN categories c ON c.id = i.category_id
            WHERE i.reporter_id = :owner ORDER BY i.id DESC LIMIT 4');
        $recentQuery->execute(['owner' => $user['id']]);
        $recentReports = $recentQuery->fetchAll(PDO::FETCH_ASSOC);
        $reportSummary = $summary;
    } catch (PDOException $exception) {
        error_log('FindIT could not load the student report dashboard.');
    }

    if ($reportSummary !== null && (int) $reportSummary['open_lost'] > 0) {
        try {
            // Use discovered events and the inbox's eligibility rules instead of ranking candidates on every visit.
            $matchHighlight = notificationQuery($pdo, "SELECT n.id, lost.title" . NOTIFICATION_INBOX_SCOPE
                . " AND n.type = 'possible_match' AND (" . NOTIFICATION_AVAILABLE . ")
                    ORDER BY n.created_at DESC, n.id DESC LIMIT 1", notificationScopeParameters($user))
                ->fetch(PDO::FETCH_ASSOC) ?: null;
        } catch (PDOException $exception) {
            error_log('FindIT could not load the dashboard match highlight.');
        }
    }
}

function escapeAccountHtml(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Account | FindIT</title>
    <link rel="stylesheet" href="../assets/css/findit.css?v=33">
    <script src="../assets/js/findit-ui.js?v=31" defer></script>
</head>
<body class="page-dashboard<?= $isStudent ? ' student-dashboard' : ' admin-interface admin-account' ?>">
<main>
    <?php if ($isStudent): ?>
    <header class="topbar glass">
        <a class="brand" href="account.php">FindIT</a>
        <nav aria-label="Main navigation">
            <a href="browse-items.php">Browse items</a>
            <a href="report-item.php">Report an item</a>
            <a href="my-reports.php">My reports</a>
            <a href="account.php" aria-current="page">Account</a>
            <?php renderNotificationBell($pdo); ?>
        </nav>
    </header>
    <?php else: ?>
        <?php require_once __DIR__ . '/../includes/admin-navigation.php'; renderAdminNavigation($pdo, 'account'); ?>
    <?php endif; ?>

    <?php if ($isStudent): ?>
        <section class="student-welcome" aria-labelledby="dashboard-title">
            <?php if ($showWelcome): ?>
                <p class="student-welcome-note" role="status">Welcome to FindIT!</p>
            <?php endif; ?>
            <h1 id="dashboard-title">Welcome, <?= escapeAccountHtml($user['name']) ?></h1>
            <div class="student-report-actions">
                <a class="button-primary" href="report-item.php?type=lost">Report a lost item</a>
                <a class="button-secondary" href="report-item.php?type=found">Report a found item</a>
            </div>
        </section>
    <?php else: ?>
        <section class="dashboard-hero" aria-labelledby="dashboard-title">
            <div class="hero-copy">
                <p class="eyebrow">Staff dashboard</p>
                <h1 id="dashboard-title">Welcome, <?= escapeAccountHtml($user['name']) ?></h1>
                <p>Review potential matches and help students recover their belongings.</p>
            </div>
            <div class="locator-art" aria-hidden="true">
                <div class="locator-orbit"></div>
                <div class="locator-tile"><span class="locator-pin"></span></div>
            </div>
        </section>
    <?php endif; ?>


    <?php if ($isStudent && $reportSummary !== null): ?>
        <dl class="dashboard-stats" aria-label="Your report summary">
            <div><dt>Total reports</dt><dd><?= (int) $reportSummary['total'] ?></dd></div>
            <div><dt>Open Lost</dt><dd><?= (int) $reportSummary['open_lost'] ?></dd></div>
            <div><dt>Open Found</dt><dd><?= (int) $reportSummary['open_found'] ?></dd></div>
        </dl>
    <?php endif; ?>

    <?php if ($matchHighlight !== null): ?>
        <section class="dashboard-match" aria-labelledby="dashboard-match-title">
            <div>
                <h2 id="dashboard-match-title">Possible match</h2>
                <p>A match alert is available for <strong><?= escapeAccountHtml($matchHighlight['title']) ?></strong>.</p>
            </div>
            <a class="button-secondary" href="notifications.php?open=<?= rawurlencode((string) $matchHighlight['id']) ?>">Check suggestion</a>
        </section>
    <?php endif; ?>

    <?php if ($isStudent): ?>
        <section class="dashboard-recent" aria-labelledby="recent-heading">
            <div class="dashboard-section-heading">
                <h2 id="recent-heading">Recent reports</h2>
                <a href="my-reports.php">View all reports</a>
            </div>
            <?php if ($reportSummary === null): ?>
                <p class="message" role="status">Your reports are temporarily unavailable. Please try again later.</p>
            <?php elseif ($recentReports === []): ?>
                <p class="dashboard-empty">Your reports will appear here after you submit a lost or found item.</p>
            <?php else: ?>
                <ul class="dashboard-report-list">
                    <?php foreach ($recentReports as $report): ?>
                        <li>
                            <span class="badge" data-kind="<?= escapeAccountHtml($report['item_type']) ?>"><?= escapeAccountHtml(ucfirst($report['item_type'])) ?></span>
                            <div class="dashboard-report-label">
                                <a href="my-report-details.php?id=<?= rawurlencode((string) $report['id']) ?>"><?= escapeAccountHtml($report['title']) ?></a>
                                <span><?= escapeAccountHtml($report['category']) ?> · <?= escapeAccountHtml(date('M j, Y', strtotime($report['created_at']))) ?></span>
                            </div>
                            <span class="badge status"><?= escapeAccountHtml(ucfirst($report['status'])) ?></span>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </section>
    <?php endif; ?>

    <section class="dashboard-shortcuts" aria-labelledby="actions-heading">
        <h2 class="dashboard-label" id="actions-heading">Quick actions</h2>
        <div class="<?= $isStudent ? 'student-shortcuts' : 'dashboard-actions' ?>">
            <a class="<?= $isStudent ? 'student-shortcut' : 'shortcut glass' ?>" href="browse-items.php">
                <?php if (!$isStudent): ?>
                    <span class="shortcut-icon icon-search" aria-hidden="true"></span>
                <?php endif; ?>
                <span class="shortcut-title">Browse Items</span>
                <span class="shortcut-description">Search campus lost and found reports.</span>
            </a>
            <?php if ($isStudent): ?>
                <a class="student-shortcut" href="my-claims.php">
                    <span class="shortcut-title">My Claims</span>
                    <span class="shortcut-description">Track your item recovery requests.</span>
                </a>
                <a class="student-shortcut" href="notifications.php">
                    <span class="shortcut-title">Notifications</span>
                    <span class="shortcut-description">View match suggestions and claim updates.</span>
                </a>
            <?php else: ?>
                <a class="shortcut glass" href="admin-dashboard.php">
                    <span class="shortcut-icon icon-list" aria-hidden="true"></span>
                    <span class="shortcut-title">Admin Dashboard</span>
                    <span class="shortcut-description">View campus report totals and open moderation tools.</span>
                </a>
                <a class="shortcut glass" href="admin-claims.php">
                    <span class="shortcut-icon icon-list" aria-hidden="true"></span>
                    <span class="shortcut-title">Manage Claims</span>
                    <span class="shortcut-description">Review requests and confirm item handoffs.</span>
                </a>
                <a class="shortcut glass" href="admin-matches.php">
                    <span class="shortcut-icon icon-search" aria-hidden="true"></span>
                    <span class="shortcut-title">Administrator Matches</span>
                    <span class="shortcut-description">Review possible links between Lost and Found reports.</span>
                </a>
            <?php endif; ?>
        </div>
    </section>

    <?php if ($isStudent): ?>
    <div class="dashboard-footer">
        <form method="post" action="logout.php">
            <input type="hidden" name="csrf_token" value="<?= escapeAccountHtml($csrfToken) ?>">
            <button class="button-secondary" type="submit">Log Out</button>
        </form>
    </div>
    <?php endif; ?>
</main>
</body>
</html>
