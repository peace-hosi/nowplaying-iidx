<?php
declare(strict_types=1);

namespace Iidx;

require __DIR__ . '/_app/bootstrap.php';
headers();
header('X-Frame-Options: DENY');

$errorMessage = '';
$loggedIn = false;
$configured = false;
$csrf = '';

try {
    $hash = passwordHash();
    $configured = $hash !== null;
    if ($configured) {
        startSession();
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            checkCsrf($_POST['csrf'] ?? null);
            $action = $_POST['action'] ?? '';
            if ($action === 'logout') {
                $_SESSION = [];
                session_regenerate_id(true);
            } elseif ($action === 'login') {
                $password = $_POST['password'] ?? '';
                $db = database(true);
                $address = $_SERVER['REMOTE_ADDR'] ?? '';
                reserveLoginAttempt($db, $address);
                if (!is_string($password) || strlen($password) > 72 || str_contains($password, "\0")
                    || !password_verify($password, $hash)) {
                    throw new RequestError(401, 'パスワードが正しくありません。');
                }
                $db->prepare('DELETE FROM login_limits WHERE address = ?')->execute([$address]);
                if (!session_regenerate_id(true)) {
                    throw new \RuntimeException('Could not regenerate session ID.');
                }
                $_SESSION = ['login' => hash('sha256', $hash)];
            } else {
                throw new RequestError(400, '操作を確認できません。');
            }
            header('Location: control.php', true, 303);
            exit;
        }
        $loggedIn = authenticated($hash);
        $csrf = csrfToken();
        session_write_close();
    } else {
        http_response_code(503);
    }
} catch (RequestError $error) {
    http_response_code($error->status);
    $errorMessage = $error->getMessage();
    if (session_status() === PHP_SESSION_ACTIVE) {
        $csrf = csrfToken();
        session_write_close();
    }
} catch (\Throwable $error) {
    http_response_code(500);
    report($error);
    $errorMessage = pageError();
}
?>
<!doctype html>
<html lang="ja">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>IIDX LIVE CONTROL</title>
    <link rel="stylesheet" href="assets/control.css">
    <?php if ($loggedIn): ?>
        <script src="assets/poll.js" defer></script>
        <script src="assets/control.js" defer></script>
    <?php endif; ?>
</head>
<body>
<main class="shell<?= $loggedIn ? '' : ' shell--login' ?>"<?= $loggedIn ? ' id="control" data-csrf="' . escape($csrf) . '"' : '' ?>>
    <header class="topbar">
        <h1>IIDX<span> LIVE CONTROL</span></h1>
        <?php if ($loggedIn): ?>
            <form method="post">
                <input type="hidden" name="csrf" value="<?= escape($csrf) ?>">
                <button class="quiet-button" name="action" value="logout">ログアウト</button>
            </form>
        <?php endif; ?>
    </header>

    <?php if (!$loggedIn): ?>
        <section class="panel login-panel">
            <h2><?= $configured ? '管理画面にログイン' : '初期設定' ?></h2>
            <?php if ($errorMessage !== ''): ?>
                <p class="error-text" role="alert"><?= escape($errorMessage) ?></p>
            <?php endif; ?>
            <?php if ($configured && $csrf !== ''): ?>
                <form method="post" class="stack">
                    <input type="hidden" name="csrf" value="<?= escape($csrf) ?>">
                    <label for="password">管理パスワード</label>
                    <input id="password" name="password" type="password" autocomplete="current-password" required autofocus>
                    <button class="primary" name="action" value="login">ログイン</button>
                </form>
            <?php elseif (!$configured && $errorMessage === ''): ?>
                <p>README.md の「設置と初期設定」に沿って管理パスワードを設定してください。</p>
            <?php endif; ?>
        </section>
    <?php else: ?>
        <div class="workspace">
            <section class="panel board" aria-labelledby="board-title">
                <div class="section-head">
                    <div>
                        <h2 id="board-title">プレイヤー配置</h2>
                        <p id="connection" class="connection" role="status" data-status="loading">接続中</p>
                    </div>
                    <div class="segmented" role="group" aria-label="プレイモード">
                        <button type="button" data-mode="sp" aria-pressed="false" disabled>SP</button>
                        <button type="button" data-mode="dp" aria-pressed="false" disabled>DP</button>
                    </div>
                </div>

                <div class="sides">
                    <?php foreach (['1p' => '1P SIDE', '2p' => '2P SIDE', 'dp' => 'DOUBLE PLAY'] as $slot => $label): ?>
                        <div class="side side--<?= $slot ?>" data-drop="<?= $slot ?>"<?= $slot === 'dp' ? ' hidden' : '' ?>>
                            <button type="button" class="side-target" data-target="<?= $slot ?>" disabled>
                                <span class="side-label"><?= $label ?></span>
                                <span class="seat-name">空席</span>
                            </button>
                        </div>
                    <?php endforeach; ?>
                </div>
                <p id="selection" class="hint" role="status">プレイヤーを選び、配置先をタップ。PCではドラッグでも交代できます。</p>
                <div class="actions">
                    <button type="button" data-action="swap" disabled>左右入れ替え</button>
                    <button type="button" data-action="clear" disabled>全員待機</button>
                    <button type="button" data-action="undo" disabled>UNDO</button>
                </div>
                <p id="notice" class="notice" role="status" hidden></p>
                <div class="waiting" data-drop="waiting">
                    <div class="section-head">
                        <h3>WAITING PLAYERS <span id="waiting-count" class="count">0</span></h3>
                        <button type="button" id="return-waiting" data-target="waiting" hidden disabled>待機へ移動</button>
                    </div>
                    <div id="waiting-list" class="waiting-list"></div>
                    <p id="waiting-empty" class="muted">待機中のプレイヤーはいません</p>
                </div>

                <div class="participants">
                    <form id="add-player" class="inline-form">
                        <label class="sr-only" for="player-name">追加するプレイヤー名</label>
                        <input id="player-name" name="name" maxlength="120" placeholder="プレイヤー名" required disabled>
                        <button class="primary" disabled>＋ プレイヤー追加</button>
                    </form>
                    <details id="roster">
                        <summary>参加者編集</summary>
                        <div id="roster-list" class="roster-list"></div>
                    </details>
                </div>
            </section>

            <section class="panel obs" aria-labelledby="obs-title">
                <div class="section-head">
                    <h2 id="obs-title">OBSプレビュー</h2>
                    <label class="sr-only" for="preview-mode">プレビューの表示内容</label>
                    <select id="preview-mode">
                        <?php foreach (['all' => OVERLAY_MODES['all']] + OVERLAY_MODES as $mode => $label): ?>
                            <option value="<?= $mode ?>"><?= escape($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <iframe id="preview" title="OBSブラウザソースのプレビュー" src="overlay.php?mode=all"></iframe>
                <div class="obs-links">
                    <h3>ブラウザソースURL</h3>
                    <?php foreach (OVERLAY_MODES as $mode => $label): ?>
                        <div class="obs-link">
                            <span><?= escape($label) ?></span>
                            <button type="button" data-copy="<?= $mode ?>" aria-label="<?= escape($label) ?> のURLをコピー">コピー</button>
                        </div>
                    <?php endforeach; ?>
                    <p id="copy-status" class="muted" role="status" hidden></p>
                    <input id="copy-fallback" type="url" aria-label="コピーするOBS用URL" readonly hidden>
                </div>
                <details id="display-options">
                    <summary>表示設定</summary>
                    <form id="settings-form" class="stack">
                        <div class="settings-grid">
                            <?php foreach (settingFields() as $key => [$label, $placeholder, $rule]): ?>
                                <label>
                                    <span><?= escape($label) ?></span>
                                    <?php if (is_array($rule) && !array_is_list($rule)): ?>
                                        <select name="<?= $key ?>" disabled>
                                            <option value="">CSSの既定値</option>
                                            <?php foreach ($rule as $value => $option): ?>
                                                <option value="<?= escape($value) ?>"><?= escape($option) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    <?php elseif (is_array($rule)): ?>
                                        <input type="number" name="<?= $key ?>" min="<?= $rule[0] ?>" max="<?= $rule[1] ?>" placeholder="<?= escape($placeholder) ?>" disabled>
                                    <?php else: ?>
                                        <input name="<?= $key ?>" placeholder="<?= escape($placeholder) ?>" maxlength="120" disabled>
                                    <?php endif; ?>
                                </label>
                            <?php endforeach; ?>
                        </div>
                        <p class="muted">空欄にはCSSの既定値が適用されます。</p>
                        <p id="settings-status" class="notice" role="status" hidden></p>
                        <div class="actions">
                            <button class="primary" id="save-settings" disabled>表示設定を保存</button>
                            <button type="button" id="reset-settings" disabled>既定値を入力</button>
                        </div>
                    </form>
                </details>
            </section>
        </div>

        <dialog id="edit-dialog" aria-labelledby="edit-title">
            <form id="edit-player" class="stack">
                <h2 id="edit-title">参加者編集</h2>
                <label for="edit-name">表示名</label>
                <input id="edit-name" name="name" maxlength="120" required>
                <label class="check"><input id="edit-active" type="checkbox"> 参加中</label>
                <p class="muted">チェックを外して保存すると退出し、プレイ中なら空席になります。</p>
                <p id="edit-status" class="notice" role="status" hidden></p>
                <div class="actions">
                    <button type="button" class="danger" id="delete-player">完全削除</button>
                    <button type="button" id="cancel-edit">キャンセル</button>
                    <button class="primary" id="save-edit">保存</button>
                </div>
            </form>
        </dialog>
        <noscript><p class="notice">管理画面を操作するにはJavaScriptを有効にしてください。</p></noscript>
    <?php endif; ?>
</main>
</body>
</html>
