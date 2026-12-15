<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

fwrite(STDERR, 'Admin password (visible while typing): ');
$line = fgets(STDIN);
$password = $line === false ? '' : rtrim($line, "\r\n");
if ($password === '' || strlen($password) > 72 || str_contains($password, "\0")) {
    fwrite(STDERR, "Enter a password of 1 to 72 bytes without NUL characters.\n");
    exit(1);
}

echo json_encode(['password_hash' => password_hash($password, PASSWORD_DEFAULT)], JSON_THROW_ON_ERROR), PHP_EOL;
