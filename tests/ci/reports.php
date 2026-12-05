<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

require __DIR__ . '/http.php';

function createReportStudent(PDO $pdo, string $marker, string $suffix): array
{
    $name = "FindIT Report Student {$suffix}";
    $email = "findit-reports-{$marker}-{$suffix}@example.test";
    $password = bin2hex(random_bytes(24));

    $insert = $pdo->prepare("INSERT INTO users (student_id, full_name, email, password_hash, role, account_status)
        VALUES (?, ?, ?, ?, 'student', 'active')");
    $insert->execute(["CI-{$marker}-{$suffix}", $name, $email, password_hash($password, PASSWORD_DEFAULT)]);
    $id = $pdo->lastInsertId();
    check($id !== false && $id !== '0', 'Could not create the fictional student fixture.');
    return ['id' => $id, 'name' => $name, 'email' => $email, 'password' => $password];
}

function signInReportStudent(CurlHandle $client, array $student): array
{
    $login = request($client, '/pages/login.php', 200);
    redirect(request($client, '/pages/login.php', 303, [
        'csrf_token' => csrf($login, 'login.php'),
        'email' => $student['email'],
        'password' => $student['password'],
    ]), 'account.php');

    $account = request($client, '/pages/account.php', 200);
    contains($account, 'Welcome, ' . $student['name'], 'The expected fictional student did not sign in.');
    return $account;
}

function reportRow(PDOStatement $query, string $id): array
{
    $query->execute([$id]);
    $report = $query->fetch(PDO::FETCH_ASSOC);
    check($report !== false, 'The original report row is missing.');
    return $report;
}

function checkReportFields(array $report, array $expected): void
{
    foreach ($expected as $field => $value) {
        check(isset($report[$field]) && (string) $report[$field] === $value, "Unexpected stored report field {$field}.");
    }
}

function checkReportPayloadHidden(array $response, array $fixture, string $context): void
{
    $body = $response['body'];
    // Check both HTML attributes and text that may be split by inline elements.
    $content = html_entity_decode($body . "\n" . strip_tags($body), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    check(
        !str_contains($content, $fixture['title']) && !str_contains($content, $fixture['description']),
        "{$context} exposed the report title or description."
    );
}

function checkPrivateReportControlsHidden(array $response, string $id): void
{
    preg_match_all(
        '~<(a|form|button|input)(?=[\s/>])((?:"[^"]*"|\'[^\']*\'|[^<>"\'])*)>~i',
        $response['body'],
        $controls,
        PREG_SET_ORDER
    );
    foreach ($controls as [, $tag, $attributeText]) {
        $destinationAttribute = match (strtolower($tag)) {
            'a' => 'href',
            'form' => 'action',
            default => 'formaction',
        };
        $attributes = htmlAttributes($attributeText);
        $destination = parse_url($attributes[$destinationAttribute] ?? '');
        $page = basename($destination['path'] ?? '');
        if (!in_array($page, ['edit-report.php', 'my-report-details.php'], true)) {
            continue;
        }

        parse_str($destination['query'] ?? '', $parameters);
        check(($parameters['id'] ?? null) !== $id, 'Private report denial exposed a report-specific owner control.');
    }
}

try {
    $ownerClient = client();
    $otherClient = client();
    $probe = request($ownerClient, '/findit-ci-runtime.php', 200, attempts: 20);
    $runtime = json_decode($probe['body'], true, flags: JSON_THROW_ON_ERROR);
    check(
        ($runtime['sapi'] ?? null) === 'apache2handler' && intdiv($runtime['version_id'] ?? 0, 100) === 804
        && ($runtime['pdo_mysql'] ?? null) === true && ($runtime['session_writable'] ?? null) === true,
        'Expected PHP 8.4 with PDO MySQL and writable sessions under Apache.'
    );
    check(($runtime['claims_enabled'] ?? null) === false, 'Student claims must stay disabled.');

    // Seed users and inspect results through PDO. All report actions and sign-ins use HTTP.
    require '/var/www/html/config/database.php';
    $expectedHost = $argv[1] ?? '';
    $identity = $pdo->query('SELECT DATABASE(), @@hostname, @@character_set_connection')->fetch(PDO::FETCH_NUM);
    check($expectedHost !== '' && $identity === ['findit', $expectedHost, 'utf8mb4'], 'Unexpected database identity for report fixtures.');
    check(
        (int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn() === 0
        && (int) $pdo->query('SELECT COUNT(*) FROM items')->fetchColumn() === 0,
        'Expected a fresh database with no users or reports.'
    );
    $category = $pdo->query("SELECT id FROM categories WHERE name = 'Electronics' AND is_active = 1")->fetchColumn();
    check($category !== false, 'The seeded active category was not found.');

    $marker = bin2hex(random_bytes(8));
    $owner = createReportStudent($pdo, $marker, 'A');
    $other = createReportStudent($pdo, $marker, 'B');
    check($owner['id'] !== $other['id'], 'The report fixture needs two distinct accounts.');
    signInReportStudent($ownerClient, $owner);
    $otherAccount = signInReportStudent($otherClient, $other);
    $otherCsrf = csrf($otherAccount, 'logout.php');

    $fields = [
        'item_type' => 'lost',
        'category_id' => (string) $category,
        'title' => "FindIT report fixture {$marker}",
        'description' => "Fictional blue notebook & reference {$marker}.",
        'location' => 'Fictional library east desk',
        'occurred_at' => '2026-01-15T09:30',
    ];
    $expected = array_replace($fields, ['occurred_at' => '2026-01-15 09:30:00']) + [
        'reporter_id' => $owner['id'],
        'status' => 'open',
    ];

    $form = request($ownerClient, '/pages/report-item.php', 200);
    redirect(request($ownerClient, '/pages/report-item.php', 303, $fields + [
        'csrf_token' => csrf($form, 'report-item.php'),
        'reporter_id' => $other['id'],
    ], multipart: true), 'report-item.php?reported=1');

    $createdQuery = $pdo->prepare('SELECT * FROM items WHERE title = ?');
    $createdQuery->execute([$fields['title']]);
    $created = $createdQuery->fetchAll(PDO::FETCH_ASSOC);
    check(count($created) === 1, 'Expected exactly one report with the fixture title.');
    checkReportFields($created[0], $expected);
    check($created[0]['image_path'] === null, 'Creating a report without a photo stored a photo reference.');
    $id = rawurlencode((string) $created[0]['id']);
    $query = $pdo->prepare('SELECT * FROM items WHERE id = ?');
    echo "PASS A: The open report belongs to the authenticated student.\n";

    $editAction = "edit-report.php?id={$id}";
    $privateAction = "my-report-details.php?id={$id}";
    $cancelAction = $privateAction . '&confirm=1';
    $publicAction = "item-details.php?id={$id}";
    $browsePath = '/pages/browse-items.php?' . http_build_query(['q' => $marker]);
    $publicLink = 'href="' . $publicAction . '"';
    $updates = ['title' => $fields['title'] . ' revised', 'location' => 'Fictional library west desk'];
    $editFields = array_replace($fields, $updates);
    $edit = request($ownerClient, '/pages/' . $editAction, 200);
    redirect(request($ownerClient, '/pages/' . $editAction, 303, $editFields + [
        'csrf_token' => csrf($edit, $editAction),
        'reporter_id' => $other['id'],
    ], multipart: true), $privateAction . '&updated=1');
    $edited = reportRow($query, $id);
    checkReportFields($edited, array_replace($expected, $updates));
    check($edited['image_path'] === null, 'Editing the report changed its empty photo reference.');
    echo "PASS B: The owner edited the report and ownership stayed unchanged.\n";

    contains(request($otherClient, $browsePath, 200), $publicLink, 'The open report is missing from the other student’s Browse results.');
    contains(request($otherClient, '/pages/' . $publicAction, 200), $updates['title'], 'The other student could not view the public item details.');
    $privateDenial = request($otherClient, '/pages/' . $privateAction, 404);
    checkReportPayloadHidden($privateDenial, $fields, 'Private report denial');
    checkPrivateReportControlsHidden($privateDenial, $id);
    check(reportRow($query, $id) === $edited, 'The other student’s private-details request changed the report.');
    request($otherClient, '/pages/' . $editAction, 404);
    request($otherClient, '/pages/' . $editAction, 404, array_replace($editFields, [
        'title' => $fields['title'] . ' unauthorized edit',
    ]) + ['csrf_token' => $otherCsrf], multipart: true);
    check(reportRow($query, $id) === $edited, 'The other student’s edit requests changed the report.');
    request($otherClient, '/pages/' . $cancelAction, 404, [
        'action' => 'cancel',
        'csrf_token' => $otherCsrf,
    ]);
    check(reportRow($query, $id) === $edited, 'The other student’s cancellation request changed the report.');
    echo "PASS C: Public viewing worked, private access and writes were denied, and the report was unchanged.\n";

    foreach ([[], ['csrf_token' => 'invalid']] as $csrfFields) {
        request($ownerClient, '/pages/' . $cancelAction, 403, ['action' => 'cancel'] + $csrfFields);
        check(reportRow($query, $id) === $edited, 'A cancellation with a missing or invalid CSRF token changed the report.');
    }
    echo "PASS D: Cancellation without a valid CSRF token returned 403 and left the report unchanged.\n";

    $confirmation = request($ownerClient, '/pages/' . $cancelAction, 200);
    redirect(request($ownerClient, '/pages/' . $cancelAction, 303, [
        'action' => 'cancel',
        'csrf_token' => csrf($confirmation, $cancelAction),
    ]), $privateAction . '&cancelled=1');
    $cancelled = reportRow($query, $id);
    check($cancelled['status'] === 'cancelled', 'The report row did not change to cancelled.');
    $changedColumns = ['status' => true, 'updated_at' => true];
    check(
        array_diff_key($cancelled, $changedColumns) === array_diff_key($edited, $changedColumns),
        'Cancellation changed fields other than status or the update timestamp.'
    );
    check((int) $pdo->query('SELECT COUNT(*) FROM items')->fetchColumn() === 1, 'The suite did not leave exactly one report row.');

    contains(request($ownerClient, '/pages/my-reports.php', 200), 'href="' . $privateAction . '"', 'My Reports no longer links to the cancelled report.');
    contains(request($ownerClient, '/pages/' . $privateAction, 200), $updates['title'], 'The owner could not view the cancelled report privately.');
    $filtered = request($otherClient, $browsePath, 200);
    check(!str_contains($filtered['body'], $publicLink), 'The cancelled report still appears in Browse results.');
    checkReportPayloadHidden($filtered, $fields, 'Browse after cancellation');
    $publicDenial = request($otherClient, '/pages/' . $publicAction, 404);
    checkReportPayloadHidden($publicDenial, $fields, 'Public item details denial');
    check(reportRow($query, $id) === $cancelled, 'Viewing a cancelled report changed its stored state.');
    echo "PASS E: Cancellation preserved the owner’s report row and removed it from public views.\n";
} catch (Throwable $exception) {
    fwrite(STDERR, sprintf("FAIL: %s at line %d. Exception details withheld.\n", get_class($exception), $exception->getLine()));
    exit(1);
}
