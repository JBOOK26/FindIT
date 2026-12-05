<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

require __DIR__ . '/http.php';

function sessionCookie(CurlHandle $client): string
{
    $cookieName = session_name();
    $cookies = curl_getinfo($client, CURLINFO_COOKIELIST);
    $sessionCookie = '';
    foreach ($cookies ?: [] as $entry) {
        $parts = explode("\t", $entry);
        if (count($parts) === 7 && $parts[5] === $cookieName && preg_match('/\A[a-zA-Z0-9,-]+\z/', $parts[6]) === 1) {
            $sessionCookie = $cookieName . '=' . $parts[6];
            break;
        }
    }
    check($sessionCookie !== '', 'Expected an authenticated session cookie in memory.');
    return $sessionCookie;
}

function replaySession(string $cookie, int $expectedStatus): array
{
    $replay = client();
    check(curl_setopt($replay, CURLOPT_COOKIE, $cookie), 'Could not set the preserved cookie on a fresh client.');
    return request($replay, '/pages/account.php', $expectedStatus);
}

try {
    $http = client();
    $probe = request($http, '/findit-ci-runtime.php', 200, attempts: 20);
    $runtime = json_decode($probe['body'], true, flags: JSON_THROW_ON_ERROR);
    check(($runtime['sapi'] ?? null) === 'apache2handler', 'The runtime probe did not execute under Apache mod_php.');
    check(intdiv($runtime['version_id'] ?? 0, 100) === 804, 'Apache is not running PHP 8.4.');
    redirect(request($http, '/', 303), 'pages/login.php');
    $login = request($http, '/pages/login.php', 200);
    contains($login, 'Log in to FindIT', 'The real FindIT login page did not render.');
    printf("PASS A: FindIT served by Apache with PHP %s.\n", $runtime['version']);

    foreach (['pdo_mysql', 'fileinfo', 'mbstring', 'session', 'session_writable', 'uploads_writable', 'logs_all_errors'] as $property) {
        check(($runtime[$property] ?? null) === true, "Apache runtime check failed for {$property}.");
    }
    check(($runtime['claims_enabled'] ?? null) === false, 'Student claims must stay disabled.');
    echo "PASS B: Apache extensions, writable fixture directories, and error reporting verified.\n";

    foreach (['/config/database.php', '/database/schema.sql', '/includes/auth.php', '/uploads/private-probe.txt'] as $path) {
        request($http, $path, 403);
    }
    echo "PASS: Apache denied direct access to private application paths.\n";

    redirect(request($http, '/pages/account.php', 303), '/pages/login.php');
    echo "PASS G: Signed-out account access redirected to login.\n";

    // Use the fixture connection for database assertions only. All authentication uses HTTP.
    require '/var/www/html/config/database.php';
    $identity = $pdo->query('SELECT DATABASE(), @@hostname, @@character_set_connection')->fetch(PDO::FETCH_NUM);
    check($identity === ['findit', $argv[1] ?? '', 'utf8mb4'], 'PDO did not connect to the expected disposable FindIT database.');
    $collation = $pdo->query('SELECT DEFAULT_COLLATION_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = DATABASE()')->fetchColumn();
    check($collation === 'utf8mb4_unicode_ci', 'FindIT database collation is incorrect.');
    $tables = $pdo->query("SELECT TABLE_NAME FROM information_schema.TABLES
        WHERE TABLE_SCHEMA = DATABASE() AND ENGINE = 'InnoDB' ORDER BY TABLE_NAME")->fetchAll(PDO::FETCH_COLUMN);
    check($tables === ['activity_logs', 'categories', 'claims', 'items', 'notifications', 'users'], 'Expected all six InnoDB tables.');
    check((int) $pdo->query('SELECT COUNT(*) FROM categories WHERE is_active = 1')->fetchColumn() === 7, 'Expected seven active categories.');
    check((int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn() === 0, 'Expected no pre-existing users.');
    check((int) $pdo->query('SELECT COUNT(*) FROM items')->fetchColumn() === 0, 'Expected no pre-existing reports.');
    echo "PASS J: PDO identity, InnoDB schema, notifications migration, and category seeds verified.\n";

    $marker = bin2hex(random_bytes(8));
    $email = "findit-smoke-{$marker}@example.test";
    $studentId = "CI-{$marker}";
    $name = 'FindIT Smoke Student';
    $password = bin2hex(random_bytes(24));
    $form = request($http, '/pages/register.php', 200);
    contains($form, 'Create a student account', 'The registration form did not render.');
    $registration = request($http, '/pages/register.php', 303, [
        'csrf_token' => csrf($form, 'register.php'),
        'full_name' => $name,
        'student_id' => $studentId,
        'email' => $email,
        'password' => $password,
        'confirm_password' => $password,
        'role' => 'administrator',
    ]);
    $studentQuery = $pdo->prepare('SELECT full_name, student_id, role, account_status, password_hash FROM users WHERE email = ?');
    $studentQuery->execute([$email]);
    $student = $studentQuery->fetch();
    check(
        $student !== false && $student['full_name'] === $name && $student['student_id'] === $studentId
        && $student['role'] === 'student' && $student['account_status'] === 'active'
        && password_verify($password, $student['password_hash'])
        && (int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn() === 1,
        'Registration did not create exactly one matching active student with a valid password hash.'
    );
    echo "PASS C: Registration created exactly one active student despite a submitted administrator role field.\n";

    redirect($registration, 'account.php');
    $account = request($http, '/pages/account.php', 200);
    contains($account, "Welcome, {$name}", 'Registration did not establish the student session.');
    contains($account, 'Welcome to FindIT!', 'The registration welcome message did not render.');
    echo "PASS D: Registration automatically signed the student in.\n";

    $denial = request($http, '/pages/admin-dashboard.php', 403);
    contains($denial, 'An active administrator account is required.', 'Expected an administrator access denial.');
    echo "PASS H: A signed-in student was denied administrator dashboard access.\n";

    $browse = request($http, '/pages/browse-items.php', 200);
    contains($browse, 'Browse items', 'The Browse Items page did not render.');
    contains($browse, 'No reports yet', 'The Browse Items empty state did not render.');
    echo "PASS I: Browse Items loaded with the expected empty state.\n";

    $methodDenial = request($http, '/pages/logout.php', 405);
    check(($methodDenial['headers']['allow'] ?? '') === 'POST', 'Logout did not advertise POST as the allowed method.');
    foreach ([[], ['csrf_token' => 'invalid']] as $fields) {
        $csrfDenial = request($http, '/pages/logout.php', 400, $fields);
        contains($csrfDenial, 'Your session has expired.', 'Expected logout CSRF rejection.');
    }
    $signedIn = request($http, '/pages/account.php', 200);
    contains($signedIn, "Welcome, {$name}", 'Rejected logout requests changed the authenticated session.');
    $cookieBeforeLogout = sessionCookie($http);
    contains(replaySession($cookieBeforeLogout, 200), "Welcome, {$name}", 'The preserved cookie did not authenticate before logout.');
    redirect(request($http, '/pages/logout.php', 303, ['csrf_token' => csrf($signedIn, 'logout.php')]), 'login.php');
    redirect(request($http, '/pages/account.php', 303), '/pages/login.php');
    redirect(replaySession($cookieBeforeLogout, 303), '/pages/login.php');
    unset($cookieBeforeLogout);
    echo "PASS F: Logout required POST and a valid CSRF token and invalidated the original session.\n";

    $http = client();
    $login = request($http, '/pages/login.php', 200);
    $wrongLogin = request($http, '/pages/login.php', 200, [
        'csrf_token' => csrf($login, 'login.php'),
        'email' => $email,
        'password' => 'incorrect-' . $password,
    ]);
    contains($wrongLogin, 'Email or password is incorrect.', 'Invalid credentials were not rejected as expected.');
    redirect(request($http, '/pages/account.php', 303), '/pages/login.php');
    redirect(request($http, '/pages/login.php', 303, [
        'csrf_token' => csrf($wrongLogin, 'login.php'),
        'email' => $email,
        'password' => $password,
    ]), 'account.php');
    contains(request($http, '/pages/account.php', 200), "Welcome, {$name}", 'Valid credentials did not establish the student session.');
    echo "PASS E: Login rejected invalid credentials and accepted valid credentials.\n";
} catch (Throwable $exception) {
    fwrite(STDERR, sprintf("FAIL: %s at line %d. Exception details withheld.\n", get_class($exception), $exception->getLine()));
    exit(1);
}
