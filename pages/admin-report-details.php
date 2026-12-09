<?php

require __DIR__ . '/../includes/admin-reports.php';
require __DIR__ . '/../includes/admin-navigation.php';
require_once __DIR__ . '/../includes/item-photos.php';

$administrator = requireAdminReportMethod('GET', 'POST');
$pdo = appDatabase();
$id = $_GET['id'] ?? null;
$report = null;
$error = '';
$showCancelledNotice = false;
$confirmCancellation = ($_GET['confirm'] ?? null) === 'cancel';
$isPost = $_SERVER['REQUEST_METHOD'] === 'POST';

if (!claimIdIsValid($id)) {
    http_response_code(404);
    $error = 'This report could not be found.';
} else {
    try {
        if ($isPost) {
            if (!isValidCsrfToken($_POST['csrf_token'] ?? null)) {
                http_response_code(403);
                $error = 'Your form session has expired. Reload the report and try again.';
            } elseif (($_POST['action'] ?? null) !== 'cancel') {
                http_response_code(400);
                $error = 'The requested action is unavailable.';
            } elseif (!$confirmCancellation || ($_POST['confirm_cancel'] ?? null) !== '1') {
                http_response_code(422);
                $error = 'Review the report and confirm cancellation.';
            } else {
                $result = adminCancelReport($pdo, $id, $administrator['id']);
                if ($result === 303) {
                    $_SESSION['admin_report_cancelled'] = $id;
                    header('Location: admin-report-details.php?id=' . rawurlencode($id), true, 303);
                    exit;
                }
                http_response_code($result);
                $error = $result === 404 ? 'This report could not be found.'
                    : 'Only open reports without claims can be cancelled.';
            }
        }
        $report = loadAdminReport($pdo, $id);
        if ($report === null) {
            http_response_code(404);
            $error = 'This report could not be found.';
        } elseif (!$isPost && ($_SESSION['admin_report_cancelled'] ?? null) === $id) {
            $showCancelledNotice = $report['status'] === 'cancelled';
            unset($_SESSION['admin_report_cancelled']);
        }
    } catch (AdminClaimAccessDenied $exception) {
        denyFindItAccess('An active administrator account is required.');
    } catch (PDOException $exception) {
        error_log('FindIT administrator report operation failed.');
        http_response_code(503);
        $error = 'Reports are temporarily unavailable. Please try again.';
    }
}

$canCancel = $report !== null && $report['status'] === 'open' && !$report['has_claims'];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Report Details | FindIT Admin</title>
    <link rel="stylesheet" href="../assets/css/findit.css?v=33">
    <script src="../assets/js/findit-ui.js?v=31" defer></script>
</head>
<body class="admin-interface page-details">
<main class="staff-workspace">
    <?php renderAdminNavigation($pdo, 'reports'); ?>
    <header class="feed-heading">
        <div>
            <h1>Report details</h1>
            <p class="intro">Review report contents and available staff actions.</p>
        </div>
        <a class="button-secondary" href="admin-reports.php">Back to reports</a>
    </header>

    <?php if ($error !== ''): ?>
        <p class="error" role="alert"><?= claimHtml($error) ?></p>
    <?php endif; ?>
    <?php if ($showCancelledNotice): ?>
        <p class="notice" role="status">Report cancelled. The action was recorded in the activity log.</p>
    <?php endif; ?>

    <?php if ($report !== null): ?>
        <article class="content-panel glass staff-report-detail" aria-labelledby="report-title">
            <div class="feed-post-meta">
                <span class="badge" data-kind="<?= claimHtml($report['item_type']) ?>"><?= claimHtml(ucfirst($report['item_type'])) ?></span>
                <span class="badge status" data-status="<?= claimHtml($report['status']) ?>"><?= ADMIN_REPORT_STATUSES[$report['status']] ?></span>
                <?php if ($report['pending_claim']): ?>
                    <a class="badge staff-attention" href="admin-claims.php?status=pending">Pending claim review</a>
                <?php endif; ?>
            </div>
            <h2 id="report-title"><?= claimHtml($report['title']) ?></h2>

            <div class="staff-detail-layout">
                <div class="detail-photo">
                    <?php if ($report['status'] === 'cancelled'): ?>
                        <p class="message">Photos of cancelled reports are visible to the reporter.</p>
                    <?php else: ?>
                        <?php renderItemPhoto($id, $report['image_path'], $report['title'], false); ?>
                    <?php endif; ?>
                </div>
                <dl class="staff-report-facts">
                    <div><dt>Report ID</dt><dd><?= claimHtml($id) ?></dd></div>
                    <div><dt>Category</dt><dd><?= claimHtml($report['category_name']) ?></dd></div>
                    <div><dt>Location</dt><dd><?= claimHtml($report['location']) ?></dd></div>
                    <div><dt>Reported by</dt><dd><?= claimHtml($report['reporter_name']) ?> (account #<?= claimHtml((string) $report['reporter_id']) ?>)</dd></div>
                    <div><dt>Occurrence (Philippine time)</dt><dd><?= claimHtml(formatCampusOccurrence($report['occurred_at'])) ?></dd></div>
                    <div><dt>Date submitted</dt><dd><?= claimHtml(date('M j, Y', strtotime($report['created_at']))) ?></dd></div>
                </dl>
            </div>

            <h3>Description</h3>
            <p class="staff-description"><?= claimHtml($report['description']) ?></p>

            <?php if ($report['status'] === 'open' && $report['item_type'] === 'lost'): ?>
                <a class="button-secondary" href="admin-matches.php?lost_id=<?= rawurlencode($id) ?>#selected-report">Review possible matches</a>
            <?php endif; ?>
        </article>

        <?php if ($canCancel && $confirmCancellation): ?>
            <section class="confirm" aria-labelledby="staff-confirm-title">
                <h2 id="staff-confirm-title">Cancel this report?</h2>
                <p>Cancellation is final. This report will be removed from Browse Items and remain in the reporter’s My Reports.</p>
                <form method="post" action="admin-report-details.php?id=<?= rawurlencode($id) ?>&amp;confirm=cancel">
                    <input type="hidden" name="csrf_token" value="<?= claimHtml(getCsrfToken()) ?>">
                    <input type="hidden" name="action" value="cancel">
                    <label class="staff-confirm-choice">
                        <input type="checkbox" name="confirm_cancel" value="1" required>
                        <span>I confirm cancellation of this report.</span>
                    </label>
                    <div class="actions">
                        <button type="submit" data-submit-label="Cancelling…">Confirm cancellation</button>
                        <a class="button-secondary" href="admin-report-details.php?id=<?= rawurlencode($id) ?>">Keep report</a>
                    </div>
                </form>
            </section>
        <?php else: ?>
            <section class="content-panel glass staff-report-actions" aria-labelledby="staff-actions-title">
                <h2 id="staff-actions-title">Moderation</h2>
                <?php if ($canCancel): ?>
                    <a class="button-secondary staff-danger-link" href="admin-report-details.php?id=<?= rawurlencode($id) ?>&amp;confirm=cancel">Review cancellation</a>
                <?php elseif ($report['has_claims']): ?>
                    <p class="intro">This report has a claim history. Use the claim review workflow for any eligible claim actions.</p>
                    <a class="button-secondary" href="admin-claims.php">Manage claims</a>
                <?php else: ?>
                    <p class="intro">Only open reports without claims can be cancelled.</p>
                <?php endif; ?>
            </section>
        <?php endif; ?>
    <?php endif; ?>
</main>
</body>
</html>
