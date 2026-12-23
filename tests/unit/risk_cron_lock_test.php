<?php
/*
 * Copyright (c) 2026 erik <erik@erik.xyz> — https://erik.xyz
 */

/**
 * RiskIpCron 多实例互斥自检（stub 掉 Redis/DB/Log，无扩展依赖）：
 *   php tests/unit/risk_cron_lock_test.php
 */

namespace support {
    class Redis
    {
        public static array $data = [];

        public static function set(string $key, string $value, string $ex = '', int $ttl = 0, string $mode = ''): bool
        {
            if ($mode === 'NX' && isset(self::$data[$key])) {
                return false;
            }
            self::$data[$key] = $value;
            return true;
        }

        public static function eval(string $script, int $numKeys, ...$args): int
        {
            $key = $args[0] ?? '';
            $token = $args[1] ?? '';
            if (($key !== '') && ((self::$data[$key] ?? null) === $token)) {
                unset(self::$data[$key]);
                return 1;
            }
            return 0;
        }

        public static function del(string $key): int
        {
            unset(self::$data[$key]);
            return 1;
        }
    }

    class Log
    {
        public static array $errors = [];

        public static function info($message, $context = []): void
        {
        }

        public static function error($message, $context = []): void
        {
            self::$errors[] = $message;
        }
    }
}

namespace common\model {
    class IpReputation
    {
        public static int $chunkCalls = 0;

        public static function where($col, $op = null, $value = null)
        {
            return new RiskIpReputationQuery();
        }
    }

    class RiskIpReputationQuery
    {
        public function where($col, $op = null, $value = null)
        {
            return $this;
        }

        public function chunkById(int $count, callable $callback): bool
        {
            IpReputation::$chunkCalls++;
            return true;
        }
    }

    class RiskLog
    {
        public static bool $failOnce = false;

        public static function where($col, $op = null, $value = null)
        {
            return new RiskLogQuery();
        }
    }

    class RiskLogQuery
    {
        public function limit(int $limit)
        {
            return $this;
        }

        public function delete(): int
        {
            if (RiskLog::$failOnce) {
                RiskLog::$failOnce = false;
                throw new \RuntimeException('db down');
            }
            return 0;
        }
    }
}

namespace app\process {
    // 固定到 03:00 窗口，才能命中 tick() 的日维护分支
    function date(string $format, ?int $timestamp = null): string
    {
        if ($format === 'G') {
            return '3';
        }
        if ($format === 'Y-m-d') {
            return '2026-12-23';
        }
        return \date($format, $timestamp ?? \time());
    }
}

namespace {
    require __DIR__ . '/../../admin/app/process/RiskIpCron.php';

    function check(string $name, bool $ok): void
    {
        if (!$ok) {
            fwrite(STDERR, "FAIL $name\n");
            exit(1);
        }
        echo "ok $name\n";
    }

    $a = new \app\process\RiskIpCron();
    $a->tick();
    check('首个实例抢到锁并执行日维护', \common\model\IpReputation::$chunkCalls === 1);
    check('按日期写入互斥键', isset(\support\Redis::$data['risk:ip_cron:daily:2026-12-23']));

    $b = new \app\process\RiskIpCron();
    $b->tick();
    check('第二个实例抢不到锁不重复执行', \common\model\IpReputation::$chunkCalls === 1);

    // 模拟第二天 / 锁已被清理，验证失败路径会释放锁以便下个 tick 重试
    \support\Redis::$data = [];
    \common\model\RiskLog::$failOnce = true;
    $c = new \app\process\RiskIpCron();
    $c->tick();
    check('执行失败后释放自己的锁', !isset(\support\Redis::$data['risk:ip_cron:daily:2026-12-23']));
    check('执行失败记错误日志', count(\support\Log::$errors) === 1);

    $c->tick();
    check('下个 tick 可重试并成功', \common\model\IpReputation::$chunkCalls === 3);
}
