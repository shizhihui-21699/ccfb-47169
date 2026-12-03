<?php
declare(strict_types=1);

// 极简 PSR-4 风格自动加载（Wam\ → src/），无 Composer 依赖，适配内网离线环境。
spl_autoload_register(function (string $class): void {
    $prefix = 'Wam\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $rel = str_replace('\\', '/', substr($class, strlen($prefix)));
    $file = __DIR__ . '/' . $rel . '.php';
    if (is_file($file)) {
        require_once $file;
    }
});

date_default_timezone_set('Asia/Shanghai');

function wam_json(mixed $data, int $code = 200): never
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function wam_read_json(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === false || $raw === '') {
        return $_POST ?? [];
    }
    $data = json_decode($raw, true);
    return is_array($data) ? $data : [];
}
