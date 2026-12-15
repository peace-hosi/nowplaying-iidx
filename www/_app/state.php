<?php
declare(strict_types=1);

namespace Iidx;

use PDO;

function transaction(PDO $db, callable $work, bool $write = false): mixed
{
    $db->exec($write ? 'BEGIN IMMEDIATE' : 'BEGIN');
    try {
        $result = $work();
        $db->exec('COMMIT');
        return $result;
    } catch (\Throwable $error) {
        $db->exec('ROLLBACK');
        throw $error;
    }
}

function database(bool $initialize = false): ?PDO
{
    $file = privateFile('state.sqlite');
    if (!$initialize && !is_file($file)) {
        return null;
    }
    // SQLite creates its database and any journal with private permissions.
    umask(0077);
    $dir = dirname($file);
    if ($initialize && !is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
        throw new \RuntimeException('Could not create private storage directory.');
    }
    $db = new PDO('sqlite:' . $file, options: [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::SQLITE_ATTR_OPEN_FLAGS => $initialize
            ? PDO::SQLITE_OPEN_READWRITE | PDO::SQLITE_OPEN_CREATE
            : PDO::SQLITE_OPEN_READONLY,
    ]);
    $db->exec('PRAGMA busy_timeout = 3000');
    if ((int) $db->query('PRAGMA user_version')->fetchColumn() === 0) {
        if (!$initialize) {
            return null;
        }
        transaction($db, static function () use ($db): void {
            $db->exec(<<<'SQL'
                CREATE TABLE IF NOT EXISTS players (
                    id INTEGER PRIMARY KEY,
                    name TEXT NOT NULL,
                    active INTEGER NOT NULL CHECK (active IN (0, 1))
                );
                CREATE TABLE IF NOT EXISTS live_state (
                    id INTEGER PRIMARY KEY CHECK (id = 1),
                    version INTEGER NOT NULL DEFAULT 0,
                    next_player_id INTEGER NOT NULL DEFAULT 1,
                    mode TEXT NOT NULL DEFAULT 'sp' CHECK (mode IN ('sp', 'dp')),
                    p1 INTEGER, p2 INTEGER, dp INTEGER,
                    settings TEXT NOT NULL DEFAULT '{}',
                    undo TEXT
                );
                CREATE TABLE IF NOT EXISTS login_limits (
                    address TEXT PRIMARY KEY,
                    expires INTEGER NOT NULL,
                    attempts INTEGER NOT NULL
                );
                INSERT OR IGNORE INTO live_state (id) VALUES (1);
                PRAGMA user_version = 1;
                SQL);
        }, true);
    }
    return $db;
}

function reserveLoginAttempt(PDO $db, string $address): void
{
    transaction($db, static function () use ($db, $address): void {
        $now = time();
        $db->prepare('DELETE FROM login_limits WHERE expires <= ?')->execute([$now]);
        $query = $db->prepare('SELECT attempts FROM login_limits WHERE address = ?');
        $query->execute([$address]);
        if ((int) $query->fetchColumn() >= 8) {
            throw new RequestError(429, 'ログイン試行回数の上限に達しました。5分ほど待って再試行してください。');
        }
        $db->prepare('INSERT INTO login_limits VALUES (?, ?, 1)
            ON CONFLICT(address) DO UPDATE SET attempts = attempts + 1')->execute([$address, $now + 300]);
    }, true);
}

function readState(PDO $db): array
{
    $row = $db->query('SELECT * FROM live_state WHERE id = 1')->fetch();
    $players = [];
    foreach ($db->query('SELECT id, name, active FROM players ORDER BY id') as $player) {
        $id = (int) $player['id'];
        $players[$id] = ['id' => $id, 'name' => $player['name'], 'active' => (bool) $player['active']];
    }
    $state = [
        'mode' => $row['mode'],
        'slots' => [
            '1p' => $row['p1'] === null ? null : (int) $row['p1'],
            '2p' => $row['p2'] === null ? null : (int) $row['p2'],
            'dp' => $row['dp'] === null ? null : (int) $row['dp'],
        ],
        'settings' => json_decode($row['settings'], true, 16, JSON_THROW_ON_ERROR),
        'players' => $players,
    ];
    return [$state, (int) $row['version'], (int) $row['next_player_id'], $row['undo']];
}

function presentState(array $state, int $version, bool $canUndo = false, bool $control = false): array
{
    $players = $state['players'];
    $activeSlots = array_filter($state['slots'], static fn ($id) => $id !== null);
    $waiting = [];
    foreach ($players as $id => $player) {
        if ($player['active'] && !in_array($id, $activeSlots, true)) {
            $waiting[] = $control ? $player : $player['name'];
        }
    }
    $slots = array_map(
        static fn ($id) => $control ? $id : ($players[$id]['name'] ?? null),
        $state['slots']
    );
    $result = [
        'version' => $version, 'mode' => $state['mode'], 'slots' => $slots,
        'waiting' => $waiting, 'settings' => (object) $state['settings'],
    ];
    if ($control) {
        $result['players'] = array_values($players);
        $result['canUndo'] = $canUndo;
    }
    return $result;
}

function emptySlots(): array
{
    return ['1p' => null, '2p' => null, 'dp' => null];
}

function snapshot(?PDO $db, bool $control): array
{
    if ($db === null) {
        return presentState(['mode' => 'sp', 'slots' => emptySlots(), 'settings' => [], 'players' => []], 0);
    }
    return transaction($db, static function () use ($db, $control): array {
        [$state, $version, , $undo] = readState($db);
        return presentState($state, $version, $undo !== null, $control);
    });
}

function playerName(mixed $raw): string
{
    if (is_string($raw)) {
        $name = preg_replace('/^[\p{Z}\s]+|[\p{Z}\s]+$/u', '', $raw);
        if ($name !== null && preg_match('/^[^\p{Cc}\p{Zl}\p{Zp}]{1,60}$/uD', $name) === 1) {
            return $name;
        }
    }
    throw new RequestError(422, '名前は1〜60文字で入力してください。');
}

function playerId(array $state, mixed $id, bool $activeOnly = false): int
{
    if (!is_int($id) || !isset($state['players'][$id]) || ($activeOnly && !$state['players'][$id]['active'])) {
        throw new RequestError(422, '参加者を確認できません。');
    }
    return $id;
}

function clearPlayer(array &$slots, int $id): void
{
    foreach ($slots as &$occupant) {
        if ($occupant === $id) {
            $occupant = null;
        }
    }
}

function applyAction(array $state, array $input, int &$nextId): array
{
    switch ($input['action'] ?? null) {
        case 'add':
            $id = $nextId++;
            $state['players'][$id] = ['id' => $id, 'name' => playerName($input['name'] ?? null), 'active' => true];
            break;
        case 'edit':
            $id = playerId($state, $input['id'] ?? null);
            $active = $input['active'] ?? null;
            if (!is_bool($active)) {
                throw new RequestError(422, '参加状態を指定してください。');
            }
            $state['players'][$id] = ['id' => $id, 'name' => playerName($input['name'] ?? null), 'active' => $active];
            if (!$active) {
                clearPlayer($state['slots'], $id);
            }
            break;
        case 'delete':
            $id = playerId($state, $input['id'] ?? null);
            clearPlayer($state['slots'], $id);
            unset($state['players'][$id]);
            break;
        case 'assign':
            $id = playerId($state, $input['id'] ?? null, true);
            $target = $input['target'] ?? null;
            $targets = $state['mode'] === 'sp' ? ['1p', '2p', 'waiting'] : ['dp', 'waiting'];
            if (!in_array($target, $targets, true)) {
                throw new RequestError(422, '現在のプレイモードでは、その配置先を使えません。');
            }
            clearPlayer($state['slots'], $id);
            if ($target !== 'waiting') {
                $state['slots'][$target] = $id;
            }
            break;
        case 'swap':
            if ($state['mode'] !== 'sp') {
                throw new RequestError(422, '左右交換はSPモードで使えます。');
            }
            [$state['slots']['1p'], $state['slots']['2p']] = [$state['slots']['2p'], $state['slots']['1p']];
            break;
        case 'clear':
            $state['slots'] = emptySlots();
            break;
        case 'mode':
            $mode = $input['mode'] ?? null;
            if (!in_array($mode, ['sp', 'dp'], true)) {
                throw new RequestError(422, 'SPまたはDPを指定してください。');
            }
            if ($mode !== $state['mode']) {
                $state['mode'] = $mode;
                $state['slots'] = emptySlots();
            }
            break;
        case 'settings':
            if (!is_array($input['settings'] ?? null)) {
                throw new RequestError(422, '表示設定を確認してください。');
            }
            $state['settings'] = settingsFrom($input['settings'], true);
            break;
        default:
            throw new RequestError(422, '操作を確認できません。');
    }
    return $state;
}

function updateState(PDO $db, array $input): array
{
    if (!is_int($input['version'] ?? null) || !is_string($input['action'] ?? null)) {
        throw new RequestError(422, '操作と現在のバージョンを指定してください。');
    }
    return transaction($db, static function () use ($db, $input): array {
        [$before, $version, $nextId, $undo] = readState($db);
        if ($input['version'] !== $version) {
            return [409, presentState($before, $version, $undo !== null, true)];
        }
        $isUndo = $input['action'] === 'undo';
        if ($isUndo) {
            if ($undo === null) {
                throw new RequestError(422, '取り消せる操作がありません。');
            }
            $after = json_decode($undo, true, 32, JSON_THROW_ON_ERROR);
        } else {
            $after = applyAction($before, $input, $nextId);
        }
        if ($after === $before) {
            return [200, presentState($before, $version, $undo !== null, true)];
        }
        $remove = $db->prepare('DELETE FROM players WHERE id = ?');
        foreach (array_diff_key($before['players'], $after['players']) as $id => $player) {
            $remove->execute([$id]);
        }
        $upsert = $db->prepare('INSERT INTO players (id, name, active) VALUES (?, ?, ?)
            ON CONFLICT(id) DO UPDATE SET name = excluded.name, active = excluded.active');
        foreach ($after['players'] as $id => $player) {
            if (($before['players'][$id] ?? null) !== $player) {
                $upsert->execute([$id, $player['name'], (int) $player['active']]);
            }
        }
        $slots = $after['slots'];
        $db->prepare('UPDATE live_state SET version = ?, next_player_id = ?, mode = ?, p1 = ?,
            p2 = ?, dp = ?, settings = ?, undo = ? WHERE id = 1')->execute([
            ++$version, $nextId, $after['mode'], $slots['1p'], $slots['2p'], $slots['dp'],
            json((object) $after['settings']), $isUndo ? null : json($before),
        ]);
        return [200, presentState($after, $version, !$isUndo, true)];
    }, true);
}
