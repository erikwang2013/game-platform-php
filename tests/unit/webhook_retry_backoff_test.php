<?php
/*
 * Copyright (c) 2026 erik <erik@erik.xyz> — https://erik.xyz
 */

/**
 * WebhookRetryWorker 退避公式自检（stub 掉框架/DB，无扩展依赖）：
 *   php tests/unit/webhook_retry_backoff_test.php
 */

namespace support {
    class Log
    {
        public static function info($message, $context = []): void
        {
        }

        public static function warning($message, $context = []): void
        {
        }

        public static function error($message, $context = []): void
        {
        }
    }
}

namespace Workerman {
    class Timer
    {
        public static function add($interval, $callback, $args = [], $persistent = true): void
        {
        }
    }
}

namespace app\api\v1\controller {
    class WebhookController
    {
        public static function deliverBody(string $url, array $data, ?string &$error = null): bool
        {
            return true;
        }
    }
}

namespace app\model {
    class WebhookDelivery
    {
        public const STATUS_PENDING = 0;
        public const STATUS_DEAD = 1;
    }
}

namespace {
    require __DIR__ . '/../../service/app/process/WebhookRetryWorker.php';

    function check(string $name, bool $ok): void
    {
        if (!$ok) {
            fwrite(STDERR, "FAIL $name\n");
            exit(1);
        }
        echo "ok $name\n";
    }

    check('第 1 次失败后等 60s', \app\process\WebhookRetryWorker::backoffSeconds(1) === 60);
    check('第 2 次失败后等 120s', \app\process\WebhookRetryWorker::backoffSeconds(2) === 120);
    check('退避有上界 3600s', \app\process\WebhookRetryWorker::backoffSeconds(20) === 3600);
    check('非法尝试次数返回 0', \app\process\WebhookRetryWorker::backoffSeconds(0) === 0);
    check('总尝试上限为 5（含首次直投失败）', \app\process\WebhookRetryWorker::MAX_ATTEMPTS === 5);
}
