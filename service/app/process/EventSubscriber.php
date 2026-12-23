<?php
/*
 * Copyright (c) 2026 erik <erik@erik.xyz> — https://erik.xyz
 */

declare(strict_types=1);

namespace app\process;

use app\event\EventBus;
use support\Log;
use support\Redis;

/**
 * Redis Pub/Sub 消费进程：承接非关键事件（game.played/referral.applied 等）。
 * 与 Outbox 轮询进程（EventConsumer）共用静态 dispatch，派发逻辑不重复实现。
 */
class EventSubscriber
{
    /** 跨实例去重键 TTL（秒）：Pub/Sub 是即时扇出，窗口只需覆盖各实例并发处理的间隔 */
    private const DEDUPE_TTL = 600;

    public function onWorkerStart(): void
    {
        Log::info('EventSubscriber started', ['channel' => EventBus::CHANNEL]);

        while (true) {
            try {
                EventBus::subscribe(function (string $message): void {
                    $this->dispatchMessage($message);
                });
            } catch (\Throwable $e) {
                Log::warning('EventSubscriber subscribe interrupted, reconnecting: ' . $e->getMessage());
                sleep(3);
            }
        }
    }

    private function dispatchMessage(string $message): void
    {
        try {
            $data = json_decode($message, true);
            if (!is_array($data) || empty($data['event'])) {
                Log::warning('EventSubscriber invalid message', [
                    'raw' => substr($message, 0, 200),
                ]);
                return;
            }

            $event = (string) $data['event'];
            $payload = is_array($data['payload'] ?? null) ? $data['payload'] : [];
            // id 由发布者（EventBus::emit）生成，本进程只透传，绝不在此另生成一个：
            // 每个订阅者各生成一个 id 会让同一个事件在不同消费者眼里是不同的东西。
            // 老格式消息无 id ⇒ null；非标量（数组/对象）同样落 null，避免 (string) 转型告警。
            // 两条路的 id【不同源】：outbox 路径传行上的业务键，本路径传 emit() 的 snowflake；
            // 因此 WebhookController 的 outbox 查询式去重不适用于本路径，改由下面的消费端去重兜住。
            $eventId = is_scalar($data['id'] ?? null) ? (string) $data['id'] : null;

            // 多实例下每个 service 实例都订阅同一频道，Redis 会把同一条消息广播给全部实例；
            // 不拦会导致活动进度/反作弊计数/webhook 按实例数重复执行 N 次。同一条消息在所有
            // 实例上 id 相同 ⇒ SET NX 只放行第一个实例，其余视为重复直接跳过。
            if ($eventId !== null && $eventId !== '') {
                try {
                    if (!Redis::set('events:pubsub:dedupe:' . $eventId, '1', 'EX', self::DEDUPE_TTL, 'NX')) {
                        return;
                    }
                } catch (\Throwable $e) {
                    // fail-closed：重放会重复累计进度/发奖，宁丢本条非关键事件也不重复执行
                    Log::warning('EventSubscriber dedupe failed, skipping event: ' . $e->getMessage(), [
                        'event'    => $event,
                        'event_id' => $eventId,
                    ]);
                    return;
                }
            }

            EventConsumer::dispatch($event, $payload, $eventId);
        } catch (\Throwable $e) {
            Log::warning('EventSubscriber dispatch failed: ' . $e->getMessage());
        }
    }
}
