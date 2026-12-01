<?php

ini_set('display_errors', '0');
header('Cache-Control: private, no-store');

$https = strtolower((string) ($_SERVER['HTTPS'] ?? ''));
$tester = $_SERVER['REMOTE_USER'] ?? null;

// REMOTE_USER must come from the server after Protected Directories authenticates the tester.
if (!in_array($https, ['on', '1'], true) || !is_string($tester) || $tester === '') {
    http_response_code(403);
    exit('This FindIT demo is restricted to invited testers.');
}

define('FINDIT_HOSTED_REQUEST', true);
session_name('FindITGroupSession');
