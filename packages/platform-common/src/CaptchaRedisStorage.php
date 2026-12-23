<?php
/*
 * Copyright (c) 2026 erik <erik@erik.xyz> — https://erik.xyz
 */

declare(strict_types=1);

namespace common;

use Erikwang2013\Poster\PosterConfig;
use Erikwang2013\Poster\Storage\StorageInterface;
use support\Redis;

/**
 * 验证码 Redis 存储 —— 走应用自己的 support\Redis 连接配置。
 *
 * vendor 的 RedisStorage 硬编码 connect('127.0.0.1', 6379) 且不读 REDIS_HOST/REDIS_PASSWORD，
 * 连不上时 StorageFactory('auto') 会静默回退到本机文件：多机负载均衡下生成与校验落到不同
 * 实例即永远验不过（Docker 里 Redis 主机名不是 127.0.0.1 时同样触发）。
 * 键格式与 vendor 最新版保持一致（payload JSON + :att 原子计数键），保证与直接用库函数写入的
 * 验证码互通（如测试脚本 captcha_seed）。
 */
final class CaptchaRedisStorage implements StorageInterface
{
    private string $prefix;

    public function __construct(?string $prefix = null)
    {
        $this->prefix = $prefix ?? (string) PosterConfig::get('captcha.redis.prefix', 'poster:captcha:');
    }

    public function set(string $key, array $data, int $ttl = 300): bool
    {
        $payload = [
            'data'      => $data,
            'expire_at' => time() + $ttl,
            'attempts'  => $data['attempts'] ?? 0,
        ];
        $ok = (bool) Redis::setex(
            $this->prefix . $key,
            $ttl,
            json_encode($payload, JSON_UNESCAPED_UNICODE)
        );
        // 独立原子计数键：get+setex 非原子会丢计数，INCR 无此问题
        $counterOk = (bool) Redis::setex($this->prefix . $key . ':att', $ttl, '0');

        return $ok && $counterOk;
    }

    public function get(string $key): ?array
    {
        $content = Redis::get($this->prefix . $key);
        if (!is_string($content) || $content === '') {
            return null;
        }
        $payload = json_decode($content, true);
        if (!is_array($payload) || !is_array($payload['data'] ?? null)) {
            return null;
        }
        $att = Redis::get($this->prefix . $key . ':att');
        $attempts = ($att === false || $att === null || $att === '')
            ? (int) ($payload['attempts'] ?? 0)
            : (int) $att;

        return array_merge($payload['data'], ['attempts' => $attempts]);
    }

    public function del(string $key): bool
    {
        Redis::del($this->prefix . $key, $this->prefix . $key . ':att');
        return true;
    }

    public function has(string $key): bool
    {
        return (int) Redis::exists($this->prefix . $key) > 0;
    }

    public function incrementAttempts(string $key): int
    {
        $counterKey = $this->prefix . $key . ':att';
        $attempts = Redis::incr($counterKey);
        if (!is_int($attempts) || $attempts <= 0) {
            // 与各存储实现的约定一致：0 = 自增不可用（键已过期/写入失败），不是第 1 次
            return 0;
        }
        if ($attempts === 1) {
            // 旧版本写入的键没有计数键，首次 INCR 时补上过期时间
            try {
                $ttl = (int) Redis::ttl($this->prefix . $key);
                if ($ttl > 0) {
                    Redis::expire($counterKey, $ttl);
                }
            } catch (\Throwable) {
                // 补 TTL 失败不影响本次计数；主键过期后由后续 del/过期自然回收
            }
        }

        return $attempts;
    }
}
