<?php
/*
 * Copyright (c) 2026 erik <erik@erik.xyz> — https://erik.xyz
 */

/**
 * ChatWebSocket 跨实例投递自检（无框架/无扩展依赖，stub 掉 Redis/Log）：
 *   php tests/unit/chat_websocket_publish_test.php
 */

namespace support {
    class Redis
    {
        public static array $calls = [];
        public static array $instances = [];

        public static function zremrangebyscore($key, $min, $max)
        {
            self::$calls[] = ['zremrangebyscore', $key];
            return 0;
        }

        public static function zrangebyscore($key, $min, $max)
        {
            return self::$instances;
        }

        public static function eval($script, $numKeys, ...$args)
        {
            self::$calls[] = ['eval', ...$args];
            return 1;
        }
    }

    class Log
    {
        public static array $warnings = [];

        public static function warning($message, $context = [])
        {
            self::$warnings[] = $message;
        }
    }
}

namespace Workerman\Connection {
    class TcpConnection
    {
        public $id;
        public $userId = 0;
        public array $sent = [];

        public function send($data)
        {
            $this->sent[] = $data;
        }
    }
}

namespace {
    require __DIR__ . '/../../service/app/process/ChatWebSocket.php';

    function check(string $name, bool $ok): void
    {
        if (!$ok) {
            fwrite(STDERR, "FAIL $name\n");
            exit(1);
        }
        echo "ok $name\n";
    }

    // 1. 扇出：每个存活实例各收到一份投递
    \support\Redis::$calls = [];
    \support\Redis::$instances = ['ws-a', 'ws-b'];
    \app\process\ChatWebSocket::publish(['type' => 'message', 'to_user_id' => 7]);
    $evals = array_values(array_filter(\support\Redis::$calls, fn ($c) => $c[0] === 'eval'));
    check('扇出到两个实例', count($evals) === 2);
    check('队列键按实例隔离', $evals[0][1] === 'chat:delivery_queue:ws-a' && $evals[1][1] === 'chat:delivery_queue:ws-b');
    check('载荷保留 to_user_id', str_contains($evals[0][2], '"to_user_id":7'));

    // 2. 无存活实例：不写队列，只留告警
    \support\Redis::$calls = [];
    \support\Redis::$instances = [];
    \support\Log::$warnings = [];
    \app\process\ChatWebSocket::publish(['type' => 'message', 'to_user_id' => 7]);
    check('无实例不投递', count(array_filter(\support\Redis::$calls, fn ($c) => $c[0] === 'eval')) === 0);
    check('无实例留告警', count(\support\Log::$warnings) === 1);

    // 3. 本地投递只发给匹配用户
    $ws = new \app\process\ChatWebSocket();
    $c1 = new \Workerman\Connection\TcpConnection();
    $c1->id = 'c1';
    $c1->userId = 7;
    $c2 = new \Workerman\Connection\TcpConnection();
    $c2->id = 'c2';
    $c2->userId = 8;
    $ws->onConnect($c1);
    $ws->onConnect($c2);
    $ws->deliverToUser(7, '{"type":"message"}');
    check('只投递给匹配连接', $c1->sent === ['{"type":"message"}'] && $c2->sent === []);
}
