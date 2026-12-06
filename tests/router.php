<?php

/**
 * 冒烟测试用 mock 服务端：
 * - POST /           上传（{ops, path, content}）；带 action 字段一律返回 code=1（模拟只支持上传的服务端）
 * - GET/HEAD /files/ 从 tests/storage 提供直链访问
 */

$storage = __DIR__ . '/storage';
$uri = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$method = $_SERVER['REQUEST_METHOD'];

header_remove('X-Powered-By');

if ($method === 'POST') {
    header('Content-Type: application/json; charset=utf-8');

    if (isset($_POST['action'])) {
        echo json_encode(['code' => 1, 'msg' => 'action not supported'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $path = (string) ($_POST['path'] ?? '');
    $content = (string) ($_POST['content'] ?? '');

    if ($path === '') {
        http_response_code(400);
        echo json_encode(['code' => 1, 'msg' => 'missing path'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $dest = $storage . '/' . $path;
    if (!is_dir(dirname($dest))) {
        mkdir(dirname($dest), 0777, true);
    }
    file_put_contents($dest, $content);

    echo json_encode(['code' => 0, 'msg' => 'ok'], JSON_UNESCAPED_UNICODE);
    exit;
}

if (($method === 'GET' || $method === 'HEAD') && str_starts_with($uri, '/files/')) {
    $file = $storage . '/' . ltrim(substr($uri, strlen('/files/')), '/');

    if (is_file($file)) {
        header('Content-Type: ' . (mime_content_type($file) ?: 'application/octet-stream'));
        header('Content-Length: ' . filesize($file));
        header('Last-Modified: ' . gmdate('D, d M Y H:i:s', filemtime($file)) . ' GMT');

        if ($method === 'HEAD') {
            exit;
        }

        readfile($file);
        exit;
    }
}

http_response_code(404);
