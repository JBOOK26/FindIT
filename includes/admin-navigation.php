<?php

require_once __DIR__ . '/notification-ui.php';

function renderAdminNavigation(PDO $pdo, string $current): void
{
    $links = [
        'dashboard' => ['admin-dashboard.php', 'Admin dashboard'],
        'reports' => ['admin-reports.php', 'Manage reports'],
        'matches' => ['admin-matches.php', 'Matches'],
        'claims' => ['admin-claims.php', 'Claims'],
        'account' => ['account.php', 'Account'],
    ];
    ?>
    <header class="topbar glass">
        <a class="brand" href="admin-dashboard.php">FindIT</a>
        <nav aria-label="Administrator navigation">
            <?php foreach ($links as $key => [$url, $label]): ?>
                <a href="<?= $url ?>"<?= $current === $key ? ' aria-current="page"' : '' ?>><?= $label ?></a>
            <?php endforeach; ?>
            <form class="staff-logout" method="post" action="logout.php">
                <input type="hidden" name="csrf_token" value="<?= claimHtml(getCsrfToken()) ?>">
                <button class="button-secondary" type="submit">Log out</button>
            </form>
            <?php renderNotificationBell($pdo); ?>
        </nav>
    </header>
    <?php
}
