<?php

require_once __DIR__ . '/admin-claims.php';

const ADMIN_REPORT_STATUSES = [
    'open' => 'Open',
    'matched' => 'Matched',
    'claimed' => 'Claimed',
    'resolved' => 'Resolved',
    'cancelled' => 'Cancelled',
];
const ADMIN_REPORTS_PER_PAGE = 12;

function requireAdminReportMethod(string ...$methods): array
{
    $actor = requireAdminClaimSession();
    if (!in_array($_SERVER['REQUEST_METHOD'], $methods, true)) {
        header('Allow: ' . implode(', ', $methods));
        http_response_code(405);
        exit;
    }
    return $actor;
}

function loadAdminReportSummary(PDO $pdo): array
{
    return $pdo->query("SELECT COUNT(*) AS total,
        COUNT(CASE WHEN item_type = 'lost' THEN 1 END) AS lost,
        COUNT(CASE WHEN item_type = 'found' THEN 1 END) AS found,
        COUNT(CASE WHEN status = 'open' THEN 1 END) AS open,
        COUNT(CASE WHEN status = 'resolved' THEN 1 END) AS resolved,
        COUNT(CASE WHEN status = 'cancelled' THEN 1 END) AS cancelled
        FROM items")->fetch(PDO::FETCH_ASSOC);
}

function adminReportFilters(array $input): array
{
    $filters = [
        'q' => $input['q'] ?? '',
        'type' => $input['type'] ?? '',
        'category' => $input['category'] ?? '',
        'status' => $input['status'] ?? '',
        'attention' => $input['attention'] ?? '',
    ];
    $page = $input['page'] ?? '1';

    if (!is_string($filters['q']) || preg_match('/\A.{0,120}\z/us', $filters['q']) !== 1
        || !in_array($filters['type'], ['', 'lost', 'found'], true)
        || ($filters['category'] !== '' && filter_var($filters['category'], FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1, 'max_range' => 4294967295]]) === false)
        || !in_array($filters['status'], ['', ...array_keys(ADMIN_REPORT_STATUSES)], true)
        || !in_array($filters['attention'], ['', 'pending'], true)
        || !is_string($page) || preg_match('/\A[1-9][0-9]{0,6}\z/', $page) !== 1
    ) {
        throw new InvalidArgumentException('Choose valid search and filter values.');
    }

    $filters['q'] = trim($filters['q']);
    if ($filters['category'] !== '') {
        $filters['category'] = (string) (int) $filters['category'];
    }
    return [$filters, (int) $page];
}

function loadAdminReportPage(PDO $pdo, array $filters, int $page): array
{
    $conditions = [];
    $params = [];
    if ($filters['q'] !== '') {
        $pattern = '%' . strtr($filters['q'], ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
        $conditions[] = "(i.title LIKE :title ESCAPE '!' OR i.description LIKE :description ESCAPE '!'
            OR i.location LIKE :location ESCAPE '!')";
        $params = ['title' => $pattern, 'description' => $pattern, 'location' => $pattern];
    }
    foreach (['type' => 'item_type', 'category' => 'category_id', 'status' => 'status'] as $filter => $column) {
        if ($filters[$filter] !== '') {
            $conditions[] = "i.$column = :$filter";
            $params[$filter] = $filters[$filter];
        }
    }

    $pending = "EXISTS (SELECT 1 FROM claims pending WHERE pending.item_id = i.id AND pending.status = 'pending')";
    if ($filters['attention'] === 'pending') {
        $conditions[] = $pending;
    }
    $where = $conditions !== [] ? ' WHERE ' . implode(' AND ', $conditions) : '';

    $count = $pdo->prepare('SELECT COUNT(*) FROM items i' . $where);
    $count->execute($params);
    $total = (int) $count->fetchColumn();
    $pages = intdiv(max(0, $total - 1), ADMIN_REPORTS_PER_PAGE) + 1;
    $page = min($page, $pages);

    $list = $pdo->prepare("SELECT i.id, i.title, i.item_type, i.location, i.status, i.created_at,
        c.name AS category_name, $pending AS pending_claim
        FROM items i INNER JOIN categories c ON c.id = i.category_id" . $where
        . ' ORDER BY i.id DESC LIMIT :limit OFFSET :offset');
    foreach ($params as $key => $value) {
        $list->bindValue(':' . $key, $value);
    }
    $list->bindValue(':limit', ADMIN_REPORTS_PER_PAGE, PDO::PARAM_INT);
    $list->bindValue(':offset', ($page - 1) * ADMIN_REPORTS_PER_PAGE, PDO::PARAM_INT);
    $list->execute();

    return ['reports' => $list->fetchAll(PDO::FETCH_ASSOC), 'total' => $total, 'page' => $page, 'pages' => $pages];
}

function adminReportListUrl(array $filters, int $page): string
{
    $query = array_filter($filters, static fn (string $value): bool => $value !== '');
    $query['page'] = $page;
    return 'admin-reports.php?' . http_build_query($query);
}

function loadAdminReport(PDO $pdo, string $id): ?array
{
    $query = $pdo->prepare("SELECT i.id, i.reporter_id, i.title, i.description, i.item_type,
        i.location, i.status, i.image_path, i.occurred_at, i.created_at,
        c.name AS category_name, u.full_name AS reporter_name,
        EXISTS (SELECT 1 FROM claims WHERE item_id = i.id) AS has_claims,
        EXISTS (SELECT 1 FROM claims WHERE item_id = i.id AND status = 'pending') AS pending_claim
        FROM items i INNER JOIN categories c ON c.id = i.category_id
        INNER JOIN users u ON u.id = i.reporter_id
        WHERE i.id = :id");
    $query->execute(['id' => $id]);
    return $query->fetch(PDO::FETCH_ASSOC) ?: null;
}

function adminCancelReport(PDO $pdo, string $id, int $actor): int
{
    $pdo->beginTransaction();
    try {
        // Lock the report before the administrator row, as administrator claim review does.
        $item = $pdo->prepare('SELECT id FROM items WHERE id = :id FOR UPDATE');
        $item->execute(['id' => $id]);
        $itemExists = $item->fetchColumn() !== false;
        verifyActiveClaimAdministrator($pdo, $actor, true);
        if (!$itemExists) {
            $pdo->rollBack();
            return 404;
        }

        $update = $pdo->prepare("UPDATE items SET status = 'cancelled'
            WHERE id = :id AND status = 'open'
            AND NOT EXISTS (SELECT 1 FROM claims WHERE claims.item_id = items.id)");
        $update->execute(['id' => $id]);
        if ($update->rowCount() !== 1) {
            $pdo->rollBack();
            return 409;
        }

        $audit = $pdo->prepare("INSERT INTO activity_logs (actor_id, item_id, action, details)
            VALUES (:actor, :id, 'admin_report_cancelled',
                JSON_OBJECT('previous_status', 'open', 'new_status', 'cancelled'))");
        $audit->execute(['actor' => $actor, 'id' => $id]);
        $pdo->commit();
        return 303;
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}
