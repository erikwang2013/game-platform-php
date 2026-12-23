<?php
/*
 * Copyright (c) 2026 erik <erik@erik.xyz> — https://erik.xyz
 */
declare(strict_types=1);

namespace app\process;

use Workerman\Connection\TcpConnection;
use support\Log;
use support\Redis;

class ChatWebSocket
{
    /** 存活 WS 实例注册表（zset：member=instanceId，score=心跳过期时间戳） */
    private const INSTANCES_KEY = 'chat:ws:instances';
    /** 实例心跳间隔（秒） */
    private const HEARTBEAT_INTERVAL = 15;
    /** 实例心跳 TTL（秒）：进程崩溃后最多这么久就不再向它投递 */
    private const HEARTBEAT_TTL = 60;
    /** 单实例投递队列 TTL（秒）：防止已死实例的队列常驻 */
    private const QUEUE_TTL = 600;

    protected array $connections = [];

    private string $instanceId;

    public function __construct()
    {
        // 每个 WS 进程一条独立队列 + 唯一 ID：多实例部署下不能共用一条队列让 brpop 竞争
        // （消息会被不持有该用户连接的实例抢走而丢弃）。ID 含主机 pid + 随机数，重启后不会复用旧队列。
        $this->instanceId = (gethostname() ?: 'ws') . ':' . getmypid() . ':' . bin2hex(random_bytes(6));
    }

    private function deliveryQueueKey(): string
    {
        return 'chat:delivery_queue:' . $this->instanceId;
    }

    /**
     * 跨实例投递：把消息扇出到每个存活 WS 实例的独立队列，由持有该用户连接的实例本地投递。
     * 任一实例只消费自己的队列，因此消息不会被错误实例抢走。
     */
    public static function publish(array $data): void
    {
        $now = time();
        Redis::zremrangebyscore(self::INSTANCES_KEY, '-inf', (string) $now);
        $instances = Redis::zrangebyscore(self::INSTANCES_KEY, (string) $now, '+inf');
        if (!$instances) {
            Log::warning('ChatWebSocket publish: no active ws instance', [
                'to_user_id' => $data['to_user_id'] ?? null,
            ]);
            return;
        }

        $payload = json_encode($data);
        foreach ($instances as $instanceId) {
            Redis::eval(
                "redis.call('lpush', KEYS[1], ARGV[1]) redis.call('expire', KEYS[1], ARGV[2]) return 1",
                1,
                'chat:delivery_queue:' . $instanceId,
                $payload,
                self::QUEUE_TTL
            );
        }
    }

    private function heartbeat(): void
    {
        Redis::zadd(self::INSTANCES_KEY, time() + self::HEARTBEAT_TTL, $this->instanceId);
        Redis::expire(self::INSTANCES_KEY, self::HEARTBEAT_TTL * 3);
    }

    public function onConnect(TcpConnection $connection): void
    {
        $this->connections[$connection->id] = $connection;
    }

    public function onMessage(TcpConnection $connection, string $data): void
    {
        $msg = json_decode($data, true);
        if (!$msg) return;

        $action = $msg['action'] ?? '';
        switch ($action) {
            case 'auth':
                $token = $msg['token'] ?? '';
                if (empty($token)) { $connection->send(json_encode(['type' => 'error', 'message' => 'Token required'])); return; }
                try {
                    $payload = jwt_wrapper()->verify($token);
                    // 与 UserAuth 同一条判据：带 scope 的登录半成品（如 pending_2fa 票据）不得当访问令牌用。
                    // 抛进下面的 catch，对客户端与「令牌无效」不可区分（不泄漏命中了哪道闸）
                    if (($payload->scope ?? null) !== null) {
                        throw new \RuntimeException('Token scope not allowed');
                    }
                    $connection->userId = (int) $payload->sub;
                    $connection->send(json_encode(['type' => 'authenticated', 'user_id' => $connection->userId]));
                } catch (\Throwable $e) {
                    $connection->send(json_encode(['type' => 'error', 'message' => 'Invalid token']));
                }
                break;

            case 'ping':
                $connection->send(json_encode(['type' => 'pong']));
                break;
        }
    }

    public function onClose(TcpConnection $connection): void
    {
        unset($this->connections[$connection->id]);
    }

    public function onWorkerStart(): void
    {
        try {
            $this->heartbeat();
        } catch (\Throwable $e) {
            Log::warning('ChatWebSocket register failed: ' . $e->getMessage());
        }

        \Workerman\Timer::add(self::HEARTBEAT_INTERVAL, function () {
            try {
                $this->heartbeat();
            } catch (\Throwable $e) {
                Log::warning('ChatWebSocket heartbeat failed: ' . $e->getMessage());
            }
        });

        \Workerman\Timer::add(1, function () {
            try {
                while (true) {
                    // 超时必须短：phpredis 是**同步**调用，而本进程 count=1、与 WS 连接共用一个事件循环
                    // ⇒ 阻塞多久，这段时间内的 auth 握手与 ping 就一起卡住（客户端 connect() 后要干等
                    // 到超时结束才拿到 authenticated）。0.1 秒 = 队列空时单次停顿上限，语义不变。
                    $msg = Redis::brpop([$this->deliveryQueueKey()], 0.1);
                    if (!$msg) break;
                    $data = json_decode(is_array($msg) ? ($msg[1] ?? '{}') : '{}', true);
                    if ($data && isset($data['to_user_id'])) {
                        $this->deliverToUser((int) $data['to_user_id'], json_encode($data));
                    }
                }
            } catch (\Throwable $e) {
                Log::warning('ChatWebSocket brpop failed: ' . $e->getMessage());
            }
        });
    }

    public function onWorkerStop(): void
    {
        try {
            Redis::zrem(self::INSTANCES_KEY, $this->instanceId);
        } catch (\Throwable) {
        }
    }

    public function deliverToUser(int $userId, string $payload): void
    {
        $matched = false;
        foreach ($this->connections as $conn) {
            if (($conn->userId ?? 0) === $userId) {
                $matched = true;
                try {
                    $conn->send($payload);
                } catch (\Throwable $e) {
                    unset($this->connections[$conn->id]);
                }
            }
        }

        // 扇出后「本实例没有该用户连接」是常态（消息由持有连接的实例投递），不再逐条告警；
        // 仅当本实例一个连接都没有时留痕，便于识别路由到了空实例的情况。
        if (!$matched && count($this->connections) === 0) {
            Log::warning('ChatWebSocket delivery dropped: no local connection for user', [
                'to_user_id'  => $userId,
                'connections' => 0,
            ]);
        }
    }
}
