<?php
/*
 * Copyright (c) 2026 erik <erik@erik.xyz> — https://erik.xyz
 */

/**
 * EventSubscriber 多实例去重自检（stub 掉 Redis/Log/EventConsumer，无扩展依赖）：
 *   php tests/unit/event_subscriber_dedupe_test.php
 */

namespace support {
    class Redis
    {
        public static array $data = [];
        public static bool $throw = false;

        public static function set(string $key, string $value, string $ex = '', int $ttl = 0, string $mode = ''): bool
        {
            if (self::$throw) {
                throw new \RuntimeException('redis down');
            }
            if ($mode === 'NX' && isset(self::$data[$key])) {
                return false;
            }
            self::$data[$key] = $value;
            return true;
        }
    }

    class Log
    {
        public static array $warnings = [];

        public static function info($message, $context = []): void
        {
        }

        public static function warning($message, $context = []): void
        {
            self::$warnings[] = $message;
        }
    }
}

namespace app\event {
    class EventBus
    {
        public const CHANNEL = 'platform:events';
    }
}

namespace app\process {
    class EventConsumer
    {
        public static array $dispatched = [];

        public static function dispatch(string $event, array $payload, ?string $eventId = null): void
        {
            self::$dispatched[] = [$event, $payload, $eventId];
        }
    }
}

namespace {
    require __DIR__ . '/../../service/app/process/EventSubscriber.php';

    function check(string $name, bool $ok): void
    {
        if (!$ok) {
            fwrite(STDERR, "FAIL $name\n");
            exit(1);
        }
        echo "ok $name\n";
    }

    $rc = new ReflectionClass(\app\process\EventSubscriber::class);
    $sub = $rc->newInstanceWithoutConstructor();
    $dispatch = $rc->getMethod('dispatchMessage');
    $dispatch->setAccessible(true);

    $msg = json_encode([
        'id'      => 'evt-1',
        'event'   => 'game.played',
        'payload' => ['user_id' => 7],
    ]);
    $dispatch->invoke($sub, $msg);
    check('首个实例处理事件', count(\app\process\EventConsumer::$dispatched) === 1);
    check('去重键按 event id 写入', isset(\support\Redis::$data['events:pubsub:dedupe:evt-1']));

    // 同一消息被 Redis 广播给第二个实例：SET NX 失败，跳过
    $dispatch->invoke($sub, $msg);
    check('第二个实例跳过重复事件', count(\app\process\EventConsumer::$dispatched) === 1);

    // 无 id 的旧格式消息无法去重，保持原行为
    $legacy = json_encode(['event' => 'game.played', 'payload' => ['user_id' => 7]]);
    $dispatch->invoke($sub, $legacy);
    $dispatch->invoke($sub, $legacy);
    check('无 id 消息照常派发', count(\app\process\EventConsumer::$dispatched) === 3);

    // Redis 写去重键异常：fail-closed，不派发
    \support\Log::$warnings = [];
    \support\Redis::$throw = true;
    $dispatch->invoke($sub, json_encode(['id' => 'evt-2', 'event' => 'game.played', 'payload' => []]));
    check('去重异常时跳过事件', count(\app\process\EventConsumer::$dispatched) === 3);
    check('去重异常留告警', count(\support\Log::$warnings) === 1);
}
