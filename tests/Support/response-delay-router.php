<?php

declare(strict_types=1);

// 仅供 RequestResilienceTest 的本地 PHP 内置服务器使用。只转发测试请求，记录中不写入请求内容。
$log = getenv('ESQB_PROXY_LOG');
$uri = $_SERVER['REQUEST_URI'] ?? '';
if (PHP_SAPI !== 'cli-server' || !$log || !is_file($log)
    || !preg_match('#^/(?:lowell_esqb_test_fault_[a-f0-9]+/_(?:doc|search))?(?:\?.*)?$#D', $uri)) {
    http_response_code(404);
    return;
}

$status = (int) getenv('ESQB_PROXY_ERROR');
if ($status > 0) {
    // 可重复地模拟网关错误，无需错误凭据或压满集群队列。
    header('X-Elastic-Product: Elasticsearch');
    header('Content-Type: application/json');
    $body = json_encode(['error' => 'private-gateway-details', 'status' => $status]);
} else {
    $headers = [];
    foreach (getallheaders() as $name => $value) {
        if (in_array(strtolower($name), ['authorization', 'content-type', 'accept'], true)) {
            $headers[] = $name . ': ' . $value;
        }
    }
    $curl = curl_init(rtrim(getenv('ES_HOSTS') ?: 'http://127.0.0.1:9200', '/') . $uri);
    $verify = filter_var(getenv('ES_SSL_VERIFICATION'), FILTER_VALIDATE_BOOLEAN);
    curl_setopt_array($curl, [
        CURLOPT_CUSTOMREQUEST => $_SERVER['REQUEST_METHOD'],
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 5,
        CURLOPT_SSL_VERIFYPEER => $verify,
        CURLOPT_SSL_VERIFYHOST => $verify ? 2 : 0,
        CURLOPT_HEADERFUNCTION => static function ($handle, string $line): int {
            if (preg_match('/^(?:x-elastic-product|content-type):/i', $line)) {
                header(trim($line));
            }
            return strlen($line);
        },
    ]);
    $payload = file_get_contents('php://input');
    if ($payload !== '') {
        curl_setopt($curl, CURLOPT_POSTFIELDS, $payload);
    }
    $body = curl_exec($curl);
    $status = $body === false ? 502 : curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
}

// 先拿到完整的上游响应，再延迟下发。即使客户端已超时，也能证明 ES 已经执行了写入。
file_put_contents($log, $status . "\n", FILE_APPEND | LOCK_EX);
if (count(file($log)) <= (int) getenv('ESQB_PROXY_DELAY_COUNT')) {
    sleep(4);
}
http_response_code($status);
echo $body;
