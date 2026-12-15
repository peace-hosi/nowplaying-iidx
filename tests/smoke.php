<?php
declare(strict_types=1);

// Extra CLI arguments after this script are passed to the test PHP server.
function expect(bool $condition, string $description): void
{
    if (!$condition) {
        throw new RuntimeException($description);
    }
}

final class TestClient
{
    private string $cookie = '';
    private string $csrf = '';

    public function __construct(private readonly string $base)
    {
    }

    public function request(string $path, int $expected = 200, ?string $body = null, array $headers = []): string
    {
        if ($this->cookie !== '') {
            $headers[] = 'Cookie: ' . $this->cookie;
        }
        $response = file_get_contents($this->base . $path, false, stream_context_create(['http' => [
            'method' => $body === null ? 'GET' : 'POST',
            'content' => $body ?? '',
            'header' => implode("\r\n", $headers),
            'ignore_errors' => true,
            'follow_location' => 0,
            'timeout' => 8,
        ]]));
        $statusLine = $http_response_header[0] ?? '';
        expect(str_contains($statusLine, ' ' . $expected . ' '), "$path expected $expected, got $statusLine: $response");
        if (str_contains($path, '.php')) {
            expect((bool) preg_grep('/^Cache-Control: no-store/i', $http_response_header), "$path missing no-store");
        }
        foreach ($http_response_header as $header) {
            if (preg_match('/^Set-Cookie: ([^;]+)/i', $header, $match)) {
                $this->cookie = $match[1];
            }
        }
        return (string) $response;
    }

    public function login(string $password): void
    {
        $html = $this->request('control.php');
        expect(preg_match('/name="csrf" value="([a-f0-9]+)"/', $html, $match) === 1, 'Login CSRF field missing');
        $this->request('control.php', 303, http_build_query([
            'csrf' => $match[1], 'password' => $password, 'action' => 'login',
        ]), ['Content-Type: application/x-www-form-urlencoded']);
        $html = $this->request('control.php');
        expect(preg_match('/data-csrf="([a-f0-9]+)"/', $html, $match) === 1, 'Admin CSRF field missing');
        $this->csrf = $match[1];
    }

    public function state(bool $control = false): array
    {
        $data = json_decode($this->request($control ? 'api.php?view=control' : 'api.php'), true, 32, JSON_THROW_ON_ERROR);
        return $data['state'];
    }

    public function write(array $input, int $version, int $expected = 200, bool $csrf = true): array
    {
        $headers = ['Content-Type: application/json'];
        if ($csrf) {
            $headers[] = 'X-CSRF-Token: ' . $this->csrf;
        }
        $result = $this->request('api.php', $expected, json_encode($input + ['version' => $version], JSON_THROW_ON_ERROR), $headers);
        return json_decode($result, true, 32, JSON_THROW_ON_ERROR)['state'] ?? [];
    }
}

function startServer(string $host, array $phpArgs, string $dir): mixed
{
    $log = $dir . '/server.log';
    $process = proc_open(
        [PHP_BINARY, ...$phpArgs, '-d', 'session.save_path=' . $dir, '-S', $host, '-t', dirname(__DIR__) . '/www'],
        [0 => ['pipe', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']],
        $pipes
    );
    expect(is_resource($process), 'Could not launch PHP server');
    fclose($pipes[0]);
    for ($attempt = 0; $attempt < 35; $attempt++) {
        $socket = @stream_socket_client('tcp://' . $host, timeout: 0.1);
        if ($socket) {
            fclose($socket);
            return $process;
        }
        usleep(100000);
    }
    stopServer($process);
    throw new RuntimeException('PHP server did not become ready');
}

function stopServer(mixed $process): void
{
    if (is_resource($process)) {
        proc_terminate($process);
        proc_close($process);
    }
}

$dir = sys_get_temp_dir() . '/iidx-smoke-' . bin2hex(random_bytes(8));
mkdir($dir, 0700);
putenv('IIDX_DATA_DIR=' . $dir);
$portFinder = stream_socket_server('tcp://127.0.0.1:0');
$host = stream_socket_get_name($portFinder, false);
fclose($portFinder);
$process = null;
$phpArgs = array_slice($argv, 1);

try {
    $process = startServer($host, $phpArgs, $dir);
    $base = 'http://' . $host . '/';
    $public = new TestClient($base);
    $a = new TestClient($base);
    $b = new TestClient($base);
    $public->request('control.php', 503);
    expect($public->state()['waiting'] === [], 'Public slate should start blank');
    expect(!is_file($dir . '/state.sqlite'), 'Public reads should not initialize storage');
    $password = bin2hex(random_bytes(16));
    file_put_contents($dir . '/config.json', json_encode(['password_hash' => password_hash($password, PASSWORD_DEFAULT)]));
    $public->request('api.php?view=control', 401);
    $public->write(['action' => 'clear'], 0, 401);
    $a->login($password);
    $b->login($password);
    $a->write(['action' => 'clear'], 0, 403, false);
    expect(is_file($dir . '/state.sqlite'), 'Login should initialize storage');
    $public->request('state.sqlite', 404);
    $public->request('config.json', 404);

    $state = $a->state(true);
    foreach (['あかり', 'ヒカリ', '奏 <IIDX>', 'DJ 4'] as $name) {
        $state = $a->write(['action' => 'add', 'name' => $name], $state['version']);
    }
    [$one, $two, $three, $four] = array_column($state['players'], 'id');
    expect(count($state['waiting']) === 4, 'All newly registered players should be waiting');
    $change = static function (array $input, int $expected = 200) use ($a, &$state): void {
        $new = $a->write($input, $state['version'], $expected);
        if ($new !== []) {
            $state = $new;
        }
    };
    $old = $b->state(true);
    $change(['action' => 'assign', 'id' => $one, 'target' => '1p']);
    $conflict = $b->write(['action' => 'assign', 'id' => $two, 'target' => '2p'], $old['version'], 409);
    expect($conflict === $state && $b->state(true) === $state, 'Stale mutation must return current state and leave it intact');
    $change(['action' => 'assign', 'id' => $two, 'target' => '2p']);
    $change(['action' => 'assign', 'id' => $three, 'target' => '1p']);
    expect(array_column($state['waiting'], 'id') === [$one, $four], 'Replaced player should return to waiting');
    $change(['action' => 'assign', 'id' => $three, 'target' => '2p']);
    expect($state['slots'] === ['1p' => null, '2p' => $three, 'dp' => null], 'Moving between SP sides must clear the old seat');
    $change(['action' => 'swap']);
    expect($state['slots']['1p'] === $three && $state['slots']['2p'] === null, 'Swap should move an occupied seat');
    $change(['action' => 'assign', 'id' => $four, 'target' => '2p']);
    $change(['action' => 'swap']);
    expect($state['slots']['1p'] === $four && $state['slots']['2p'] === $three, 'Swap should exchange two players');
    $change(['action' => 'assign', 'id' => $four, 'target' => 'waiting']);
    expect($state['slots']['1p'] === null, 'Moving to waiting should clear a seat');
    $change(['action' => 'clear']);
    expect(count($state['waiting']) === 4, 'Clear should return everyone to waiting');
    $change(['action' => 'undo']);
    expect($state['slots']['2p'] === $three && !$state['canUndo'], 'Undo should restore the previous state once');
    $change(['action' => 'undo'], 422);
    $change(['action' => 'mode', 'mode' => 'dp']);
    expect(count($state['waiting']) === 4, 'Entering DP should clear the SP seats');
    $change(['action' => 'assign', 'id' => $two, 'target' => '1p'], 422);
    $change(['action' => 'assign', 'id' => $two, 'target' => 'dp']);
    $change(['action' => 'edit', 'id' => $two, 'name' => 'ひかり改', 'active' => true]);
    $publicState = $public->state();
    expect($publicState['slots'] === ['1p' => null, '2p' => null, 'dp' => 'ひかり改'], 'DP name is exposed only in the DP slot');
    expect($publicState['waiting'] === ['あかり', '奏 <IIDX>', 'DJ 4'], 'Waiting names must exclude the DP player');
    expect(!isset($publicState['players'], $publicState['canUndo']), 'Public API must omit admin data');
    $change(['action' => 'edit', 'id' => $two, 'name' => 'ひかり改', 'active' => false]);
    expect($state['slots']['dp'] === null && count($state['waiting']) === 3, 'Exiting must clear the DP seat and remove its waiting entry');
    $change(['action' => 'undo']);
    expect($state['slots']['dp'] === $two && $state['players'][1]['active'], 'Undo should restore participation and the DP seat');
    $change(['action' => 'delete', 'id' => $two]);
    expect(array_column($state['players'], 'id') === [$one, $three, $four], 'Deleting must remove the player from the roster');
    expect($public->state()['slots']['dp'] === null, 'Deleting an assigned player must clear their seat for OBS');
    $change(['action' => 'delete', 'id' => $two], 422);
    $change(['action' => 'undo']);
    expect($state['slots']['dp'] === $two && $state['players'][1]['active'], 'Undo must restore the deleted player and seat');
    $change(['action' => 'edit', 'id' => $one, 'name' => 'あかり', 'active' => false]);
    $change(['action' => 'edit', 'id' => $one, 'name' => 'あかり', 'active' => true]);
    expect(in_array($one, array_column($state['waiting'], 'id'), true), 'Rejoining should return a registered player to waiting');
    $change(['action' => 'delete', 'id' => $three]);
    expect($public->state()['waiting'] === ['あかり', 'DJ 4'], 'Deleting a waiting player must remove their OBS name');
    $change(['action' => 'undo']);
    $change(['action' => 'edit', 'id' => $four, 'name' => 'DJ 4', 'active' => false]);
    $change(['action' => 'delete', 'id' => $four]);
    expect(array_column($state['players'], 'id') === [$one, $two, $three], 'An inactive player must also be deletable');
    $change(['action' => 'settings', 'settings' => ['size' => '48', 'layout' => 'row', 'color' => '#ffee00']]);
    $change(['action' => 'settings', 'settings' => ['size' => '9999']], 422);
    expect($public->state()['settings']['size'] === '48', 'Settings must persist and out-of-range values must be rejected');
    foreach (['1p', '2p', 'dp', 'waiting', 'all'] as $mode) {
        $html = $public->request('overlay.php?mode=' . $mode . '&size=56&layout=row');
        expect(str_contains($html, 'data-settings="{&quot;size&quot;:&quot;56&quot;'), 'Overlay URL override missing');
        expect(substr_count($html, 'data-section=') === ($mode === 'all' ? 4 : 1), 'Unexpected overlay sections');
    }
    stopServer($process);
    $process = startServer($host, $phpArgs, $dir);
    expect($a->state(true) === $state, 'State and UNDO metadata must survive a PHP server restart');
    $change(['action' => 'undo']);
    expect($state['settings'] === [] && $state['slots']['dp'] === $two, 'Undo should work after restart');
    $change(['action' => 'mode', 'mode' => 'sp']);
    expect(count($state['waiting']) === 3 && $state['slots']['dp'] === null, 'Returning to SP should clear DP');
    echo "PASS: setup, authentication, CSRF, two clients, SP/DP, waiting, edit, delete, settings, overlays, restart and UNDO\n";
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . "\n");
    if (is_file($dir . '/server.log')) {
        fwrite(STDERR, (string) file_get_contents($dir . '/server.log'));
    }
    $failed = true;
} finally {
    stopServer($process);
    foreach (new FilesystemIterator($dir, FilesystemIterator::SKIP_DOTS) as $file) {
        if ($file->isFile() && !$file->isLink()) {
            unlink($file->getPathname());
        }
    }
    rmdir($dir);
}
exit(empty($failed) ? 0 : 1);
