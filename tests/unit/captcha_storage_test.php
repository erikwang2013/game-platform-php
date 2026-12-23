<?php
/*
 * Copyright (c) 2026 erik <erik@erik.xyz> — https://erik.xyz
 */

/**
 * 验证码 Redis 存储自检（stub 掉 poster 包与 Redis 门面，无扩展依赖）：
 *   php tests/unit/captcha_storage_test.php
 */

namespace Erikwang2013\Poster {
    class PosterConfig
    {
        public static function get(string $key, mixed $default = null): mixed
        {
            return $default;
        }
    }
}

namespace Erikwang2013\Poster\Storage {
    interface StorageInterface
    {
        public function set(string $key, array $data, int $ttl = 300): bool;
        public function get(string $key): ?array;
        public function del(string $key): bool;
        public function has(string $key): bool;
        public function incrementAttempts(string $key): int;
    }
}

namespace support {
    class Redis
    {
        public static array $data = [];
        public static bool $failIncr = false;

        public static function setex(string $key, int $ttl, $value): bool
        {
            self::$data[$key] = (string) $value;
            return true;
        }

        public static function get(string $key)
        {
            return self::$data[$key] ?? false;
        }

        public static function del(string ...$keys): int
        {
            foreach ($keys as $key) {
                unset(self::$data[$key]);
            }
            return count($keys);
        }

        public static function exists(string $key): int
        {
            return isset(self::$data[$key]) ? 1 : 0;
        }

        public static function incr(string $key)
        {
            if (self::$failIncr) {
                return false;
            }
            $next = (int) (self::$data[$key] ?? 0) + 1;
            self::$data[$key] = (string) $next;
            return $next;
        }

        public static function ttl(string $key): int
        {
            return isset(self::$data[$key]) ? 300 : -2;
        }

        public static function expire(string $key, int $ttl): bool
        {
            return true;
        }
    }
}

namespace {
    require __DIR__ . '/../../packages/platform-common/src/CaptchaRedisStorage.php';

    function check(string $name, bool $ok): void
    {
        if (!$ok) {
            fwrite(STDERR, "FAIL $name\n");
            exit(1);
        }
        echo "ok $name\n";
    }

    $storage = new \common\CaptchaRedisStorage('poster:captcha:');
    $ok = $storage->set('k1', ['targets' => [['x' => 1, 'y' => 2]], 'type' => 'click'], 300);
    check('set 返回成功', $ok);
    $payload = json_decode(\support\Redis::$data['poster:captcha:k1'] ?? '', true);
    check('写入 payload 含 data.targets', ($payload['data']['targets'][0]['x'] ?? null) === 1);
    check('写入独立计数键', (\support\Redis::$data['poster:captcha:k1:att'] ?? null) === '0');
    check('has 命中', $storage->has('k1') === true);

    $got = $storage->get('k1');
    check('get 还原数据与 attempts', $got !== null && $got['targets'][0]['y'] === 2 && $got['attempts'] === 0);
    check('首次 incrementAttempts 返回 1', $storage->incrementAttempts('k1') === 1);
    check('get 读到 updated attempts', ($storage->get('k1')['attempts'] ?? null) === 1);

    // 旧格式键没有 :att，attempts 存在 payload 内
    unset(\support\Redis::$data['poster:captcha:k1:att']);
    check('旧格式回落 payload attempts', ($storage->get('k1')['attempts'] ?? null) === 0);

    \support\Redis::$failIncr = true;
    check('INCR 失败返回 0', $storage->incrementAttempts('k1') === 0);
    \support\Redis::$failIncr = false;

    check('del 清掉主键与计数键', $storage->del('k1') === true
        && !isset(\support\Redis::$data['poster:captcha:k1'])
        && !isset(\support\Redis::$data['poster:captcha:k1:att']));
    check('删除后 get 返回 null', $storage->get('k1') === null);
    check('删除后 has 为 false', $storage->has('k1') === false);
}
