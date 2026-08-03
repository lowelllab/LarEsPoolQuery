<?php

namespace Lowell\EsQueryBuilder\Client;

use Http\Discovery\Psr18ClientDiscovery;
use Psr\Http\Client\ClientInterface;

/**
 * 为探活 / 软嗅探构造 PSR-18 客户端。
 *
 * 官方 Transport 的 ping 与 /_nodes/http 请求不走主客户端，
 * 若不显式传递 TLS 策略，自签证书集群会出现「查询正常但节点探活/嗅探全失败」。
 */
final class PsrHttpClientFactory
{
    /**
     * @param float $timeoutSeconds 0 表示不设限；探活/嗅探必须设限，否则不可达地址会阻塞 nextNode()
     */
    public static function make(bool $sslVerification, float $timeoutSeconds = 0.0): ClientInterface
    {
        $needsOptions = !$sslVerification || $timeoutSeconds > 0;

        if ($needsOptions && class_exists(\GuzzleHttp\Client::class)) {
            $options = ['verify' => $sslVerification, 'http_errors' => false];
            if ($timeoutSeconds > 0) {
                $options['timeout'] = $timeoutSeconds;
                $options['connect_timeout'] = $timeoutSeconds;
            }
            return new \GuzzleHttp\Client($options);
        }

        return Psr18ClientDiscovery::find();
    }
}
