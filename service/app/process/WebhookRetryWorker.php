<?php
/*
 * Copyright (c) 2026 erik <erik@erik.xyz> — https://erik.xyz
 */

declare(strict_types=1);

namespace app\process;

use app\api\v1\controller\WebhookController;
use app\model\WebhookDelivery;
use common\model\PlatformConfig;
use support\Log;
use Workerman\Timer;

/**
 * Webhook 按订阅者重试进程：消费 webhook_delivery 队列。
 * 多实例安全靠乐观锁认领：条件 update 把 attempts+1、next_attempt_at 推成租约时刻，
 * 抢不到（affected=0）说明别的实例已认领；认领者崩溃后租约到期由后续 poll 接管。
 */
class WebhookRetryWorker
{
    /** 轮询间隔（秒） */
    private const POLL_INTERVAL = 10;
    /** 总尝试次数上限（含首次直投失败那次） */
    public const MAX_ATTEMPTS = 5;
    /** 退避基数（秒）：第 n 次失败后等待 min(BASE << (n-1), MAX) */
    private const RETRY_BASE = 60;
    /** 退避上界（秒） */
    private const RETRY_MAX = 3600;
    /** 认领租约（秒）：须大于单次投递超时（5s），崩溃后租约到期自动可被接管 */
    private const CLAIM_LEASE = 120;
    private const BATCH_LIMIT = 50;

    public function onWorkerStart(): void
    {
        Log::info('WebhookRetryWorker started');
        // 首轮启动即补跑，之后定时轮询；用 Timer 而非阻塞循环，保证信号可派发
        Timer::add(1, static fn () => self::drainBatch(), [], false);
        Timer::add(self::POLL_INTERVAL, static fn () => self::drainBatch());
    }

    public static function drainBatch(): void
    {
        try {
            $now = date('Y-m-d H:i:s');
            $rows = WebhookDelivery::where('status', WebhookDelivery::STATUS_PENDING)
                ->where('next_attempt_at', '<=', $now)
                ->orderBy('next_attempt_at')
                ->limit(self::BATCH_LIMIT)
                ->get();

            foreach ($rows as $row) {
                $claim = (int) $row->attempts;
                $attempt = $claim + 1;
                $claimed = WebhookDelivery::where('id', $row->id)
                    ->where('status', WebhookDelivery::STATUS_PENDING)
                    ->where('attempts', $claim)
                    ->where('next_attempt_at', '<=', $now)
                    ->update([
                        'attempts'        => $attempt,
                        'next_attempt_at' => date('Y-m-d H:i:s', time() + self::CLAIM_LEASE),
                    ]);
                if (!$claimed) {
                    continue;
                }

                // 订阅已被删除则终止重试，不再往旧地址回调
                if (!PlatformConfig::where('group', 'webhook')->where('key', (string) $row->subscription_key)->exists()) {
                    WebhookDelivery::where('id', $row->id)->delete();
                    continue;
                }

                $body = json_decode((string) $row->body, true);
                if (!is_array($body)) {
                    self::markDead($row, $attempt, 'invalid stored body');
                    continue;
                }

                $error = null;
                if (WebhookController::deliverBody((string) $row->url, $body, $error)) {
                    WebhookDelivery::where('id', $row->id)->delete();
                    continue;
                }

                if ($attempt >= self::MAX_ATTEMPTS) {
                    self::markDead($row, $attempt, (string) $error);
                } else {
                    WebhookDelivery::where('id', $row->id)->where('attempts', $attempt)->update([
                        'next_attempt_at' => date('Y-m-d H:i:s', time() + self::backoffSeconds($attempt)),
                        'last_error'      => mb_substr((string) $error, 0, 500),
                    ]);
                }
            }
        } catch (\Throwable $e) {
            Log::warning('WebhookRetryWorker drain failed: ' . $e->getMessage());
        }
    }

    private static function markDead(WebhookDelivery $row, int $attempt, string $error): void
    {
        WebhookDelivery::where('id', $row->id)->where('attempts', $attempt)->update([
            'status'     => WebhookDelivery::STATUS_DEAD,
            'last_error' => mb_substr($error, 0, 500),
        ]);
        Log::error('Webhook delivery dead-lettered after ' . $attempt . ' attempts', [
            'subscription_key' => $row->subscription_key,
            'event'            => $row->event,
            'event_id'         => $row->event_id,
            'url'              => $row->url,
            'error'            => $error,
        ]);
    }

    /** 第 n 次失败后的等待秒数：min(RETRY_BASE << (n-1), RETRY_MAX) */
    public static function backoffSeconds(int $attempt): int
    {
        if ($attempt <= 0) {
            return 0;
        }
        return (int) min(self::RETRY_BASE << min($attempt - 1, 16), self::RETRY_MAX);
    }
}
