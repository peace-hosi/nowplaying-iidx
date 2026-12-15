<?php
declare(strict_types=1);

namespace Iidx;

require_once __DIR__ . '/settings.php';
require_once __DIR__ . '/state.php';

ini_set('display_errors', '0');

final class RequestError extends \RuntimeException
{
    public function __construct(public readonly int $status, string $message)
    {
        parent::__construct($message);
    }
}

function headers(): void
{
    header('Content-Type: text/html; charset=UTF-8');
    header('Cache-Control: no-store, max-age=0');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: no-referrer');
    header("Content-Security-Policy: default-src 'self'; object-src 'none'; base-uri 'none'; form-action 'self'; frame-ancestors 'self'");
}

function escape(string $text): string
{
    return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function json(mixed $value): string
{
    return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
}

function respond(array $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=UTF-8');
    echo json($data);
    exit;
}

function pathKey(string $path): string
{
    $path = rtrim(str_replace('\\', '/', $path), '/');
    return PHP_OS_FAMILY === 'Windows' ? strtolower($path) : $path;
}

function inside(string $path, string $root): bool
{
    $path = pathKey($path);
    $root = pathKey($root);
    return $path === $root || str_starts_with($path, $root . '/');
}

function storagePath(): string
{
    static $path;
    if (isset($path)) {
        return $path;
    }

    $app = dirname(__DIR__);
    $documentRoot = realpath($_SERVER['DOCUMENT_ROOT'] ?? '');
    if ($documentRoot === false || !inside($app, $documentRoot)) {
        throw new \RuntimeException('The application must be inside DOCUMENT_ROOT.');
    }
    $webRoot = $documentRoot;
    // Sakura can map a custom domain to a subdirectory of the account's www.
    for ($dir = $documentRoot; dirname($dir) !== $dir; $dir = dirname($dir)) {
        if (strcasecmp(basename($dir), 'www') === 0) {
            $webRoot = $dir;
        }
    }
    $relative = substr($app, strlen(rtrim($webRoot, '/\\')));
    $candidate = getenv('IIDX_DATA_DIR') ?: dirname($webRoot) . '/.iidx-live' . $relative;
    $candidate = rtrim(str_replace('\\', '/', $candidate), '/');
    if (!preg_match('~^(?:[A-Za-z]:)?/[^/]~', $candidate)
        || preg_match('~(?:^|/)\.{1,2}(?:/|$)~', $candidate)
        || inside($candidate, $webRoot)
        || inside($candidate, $documentRoot)) {
        throw new \RuntimeException('Storage must be outside the public web root.');
    }
    for ($dir = $candidate; dirname($dir) !== $dir; $dir = dirname($dir)) {
        $resolved = realpath($dir);
        if (is_link($dir)
            || ($resolved !== false && (inside($resolved, $webRoot) || inside($resolved, $documentRoot)))) {
            throw new \RuntimeException('Storage must resolve outside the public web root.');
        }
    }
    return $path = $candidate;
}

function privateFile(string $name): string
{
    $file = storagePath() . '/' . $name;
    if (is_link($file)) {
        throw new \RuntimeException('Private files must not be symbolic links.');
    }
    return $file;
}

function passwordHash(): ?string
{
    $file = privateFile('config.json');
    if (!is_file($file)) {
        return null;
    }
    $config = json_decode((string) file_get_contents($file), true, 8, JSON_THROW_ON_ERROR);
    $hash = $config['password_hash'] ?? null;
    if (!is_string($hash) || password_get_info($hash)['algo'] === null) {
        throw new \RuntimeException('Invalid password_hash in config.json.');
    }
    return $hash;
}

function startSession(): void
{
    $https = !empty($_SERVER['HTTPS']) && strtolower($_SERVER['HTTPS']) !== 'off';
    $path = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'])), '/') . '/';
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    session_name('IIDX' . substr(hash('sha256', __DIR__), 0, 12));
    session_cache_limiter('');
    if (!session_start(['cookie_path' => $path, 'cookie_secure' => $https,
        'cookie_httponly' => true, 'cookie_samesite' => 'Strict'])) {
        throw new \RuntimeException('Could not start session.');
    }
}

function authenticated(?string $hash): bool
{
    return $hash !== null && isset($_SESSION['login'])
        && hash_equals(hash('sha256', $hash), $_SESSION['login']);
}

function csrfToken(): string
{
    return $_SESSION['csrf'] ??= bin2hex(random_bytes(32));
}

function checkCsrf(mixed $token): void
{
    if (!is_string($token) || !isset($_SESSION['csrf']) || !hash_equals($_SESSION['csrf'], $token)) {
        throw new RequestError(403, 'セッションを確認できません。管理画面を再読み込みしてください。');
    }
}

function report(\Throwable $error): void
{
    error_log('[IIDX Live Control] ' . $error->getMessage());
}

function pageError(): string
{
    return 'サーバーの設定または保存先を確認してください。';
}
