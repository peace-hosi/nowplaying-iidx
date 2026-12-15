<?php
declare(strict_types=1);

namespace Iidx;

require __DIR__ . '/_app/bootstrap.php';
headers();

try {
    $method = $_SERVER['REQUEST_METHOD'];
    if (!in_array($method, ['GET', 'POST'], true)) {
        header('Allow: GET, POST');
        throw new RequestError(405, 'このメソッドは使用できません。');
    }

    $control = $method === 'POST' || ($_GET['view'] ?? '') === 'control';
    if ($control) {
        startSession();
        if (!authenticated(passwordHash())) {
            throw new RequestError(401, '管理画面にログインしてください。');
        }
        if ($method === 'POST') {
            checkCsrf($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null);
        }
        session_write_close();
    }
    if ($method === 'GET') {
        respond(['state' => snapshot(database($control), $control)]);
    }

    if (strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '', 2)[0])) !== 'application/json') {
        throw new RequestError(415, 'JSONで送信してください。');
    }
    $body = file_get_contents('php://input', false, null, 0, 16385);
    if ($body === false || strlen($body) > 16384) {
        throw new RequestError(413, 'リクエストが大きすぎます。');
    }
    try {
        $input = json_decode($body, true, 16, JSON_THROW_ON_ERROR);
    } catch (\JsonException) {
        throw new RequestError(400, 'JSONの形式を確認してください。');
    }
    if (!is_array($input)) {
        throw new RequestError(400, 'JSONオブジェクトを指定してください。');
    }
    [$status, $state] = updateState(database(true), $input);
    $result = ['state' => $state];
    if ($status === 409) {
        $result['error'] = '別の端末で更新されました。最新の配置を確認してから再操作してください。';
    }
    respond($result, $status);
} catch (RequestError $error) {
    respond(['error' => $error->getMessage()], $error->status);
} catch (\PDOException $error) {
    report($error);
    $busy = in_array((int) ($error->errorInfo[1] ?? 0), [5, 6], true);
    respond(['error' => $busy ? '保存先が混み合っています。少し待って再試行してください。' : pageError()], $busy ? 503 : 500);
} catch (\Throwable $error) {
    report($error);
    respond(['error' => pageError()], 500);
}
