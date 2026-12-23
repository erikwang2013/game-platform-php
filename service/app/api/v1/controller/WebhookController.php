<?php
/*
 * Copyright (c) 2026 erik <erik@erik.xyz> — https://erik.xyz
 */
declare(strict_types=1);
namespace app\api\v1\controller;
use app\event\EventBus;
use app\model\EventOutbox;
use app\model\WebhookDelivery;
use common\model\PlatformConfig;
use common\SnowflakeService;
use erikwang2013\apidoc\annotation as Apidoc;
use support\Log;
use support\Request;
use support\Response;

#[Apidoc\Title("Webhook 订阅")]
#[Apidoc\Group("webhook")]
class WebhookController extends BaseController
{
    /** 首次投递失败后入队重试的初始延迟（秒），与 WebhookRetryWorker::backoffSeconds(1) 一致 */
    private const RETRY_BASE = 60;

    private string $configGroup = 'webhook';

    #[Apidoc\Title("Webhook 订阅列表")]
    #[Apidoc\Url("/api/v1/webhook/list")]
    #[Apidoc\Method("GET")]
    #[Apidoc\Returned(name: "list", type: "array", desc: "订阅列表，元素含 id/url/events/created_at")]
    public function list(Request $request): Response
    {
        // 转义 LIKE 通配符：key 为 "{userId}_{hookId}"，不转义时 userId=1 可匹配到 userId=10 的配置
        $hooks = PlatformConfig::where('group', $this->configGroup)->where('key', 'like', $request->userId . '\_%')->get();
        $items = [];
        foreach ($hooks as $h) {
            $items[] = json_decode($h->value, true);
        }
        return $this->success(['list' => $items]);
    }

    #[Apidoc\Title("注册 Webhook 订阅")]
    #[Apidoc\Url("/api/v1/webhook/register")]
    #[Apidoc\Method("POST")]
    #[Apidoc\Param(name: "url", type: "string", require: true, desc: "回调地址（仅支持 https 公网地址）")]
    #[Apidoc\Param(name: "events", type: "array", require: true, desc: "订阅事件，可多选：deposit.completed/withdraw.completed/exchange.completed/game.played/user.registered/risk.alert/user.vip_upgraded")]
    #[Apidoc\Returned(name: "id", type: "string", desc: "Webhook 订阅ID")]
    #[Apidoc\Returned(name: "url", type: "string", desc: "回调地址")]
    #[Apidoc\Returned(name: "events", type: "array", desc: "实际生效的订阅事件（已过滤非法事件）")]
    public function register(Request $request): Response
    {
        $url = $request->input('url', '');
        $events = $request->input('events', []);
        if (!self::isSafeWebhookUrl($url)) return $this->fail(trans('Invalid URL: only public https addresses are supported'), 422);
        if (empty($events) || !is_array($events)) return $this->fail(trans('Events required'), 422);

        $allowedEvents = ['deposit.completed', 'withdraw.completed', 'exchange.completed', 'game.played', 'user.registered', 'risk.alert', 'user.vip_upgraded'];
        $filtered = array_intersect($events, $allowedEvents);
        if (empty($filtered)) return $this->fail(trans('No valid events'), 422);

        $hookId = bin2hex(random_bytes(16));
        $config = ['id' => $hookId, 'url' => $url, 'events' => $filtered, 'created_at' => date('Y-m-d H:i:s')];

        $key = $request->userId . '_' . $hookId;
        PlatformConfig::set($this->configGroup, $key, json_encode($config));

        return $this->success(['id' => $hookId, 'url' => $url, 'events' => $filtered], 'Webhook registered');
    }

    #[Apidoc\Title("删除 Webhook 订阅")]
    #[Apidoc\Url("/api/v1/webhook/delete")]
    #[Apidoc\Method("POST")]
    #[Apidoc\Param(name: "id", type: "string", require: true, desc: "Webhook 订阅ID")]
    public function delete(Request $request): Response
    {
        $hookId = $request->input('id', '');
        if (empty($hookId)) return $this->fail(trans('id required'), 422);

        $key = $request->userId . '_' . $hookId;
        $config = PlatformConfig::where('group', $this->configGroup)->where('key', $key)->first();
        if (!$config) return $this->fail(trans('Webhook not found'), 404);
        $config->delete();

        return $this->success([], trans('Webhook deleted'));
    }

    #[Apidoc\Title("测试 Webhook 投递")]
    #[Apidoc\Url("/api/v1/webhook/test")]
    #[Apidoc\Method("POST")]
    #[Apidoc\Param(name: "id", type: "string", require: true, desc: "Webhook 订阅ID")]
    #[Apidoc\Returned(name: "delivered", type: "boolean", desc: "测试事件是否投递成功")]
    public function test(Request $request): Response
    {
        $hookId = $request->input('id', '');
        if (empty($hookId)) return $this->fail(trans('id required'), 422);
        $key = $request->userId . '_' . $hookId;
        $config = PlatformConfig::where('group', $this->configGroup)->where('key', $key)->first();
        if (!$config) return $this->fail(trans('Webhook not found'), 404);

        $data = json_decode($config->value, true);
        $result = $this->deliver($data['url'], ['event' => 'test', 'timestamp' => time()]);

        return $this->success(['delivered' => $result]);
    }

    #[Apidoc\NotParse()]
    public static function dispatch(string $event, array $payload, ?string $eventId = null): void
    {
        // 幂等去重：Outbox 中已消费（status=1）的事件不重复投递，防止重放/崩溃窗口重复消费
        if ($eventId !== null
            && EventOutbox::where('event_id', $eventId)->where('status', EventOutbox::STATUS_SENT)->exists()
        ) {
            return;
        }

        // 订阅者归属：订阅键为 "{userId}_{hookId}"（register 时按 $request->userId 落键），
        // 事件载荷自带 user_id（RELIABLE_EVENTS 六种与 game.played 全带），只投给属主本人。
        // 载荷缺 user_id 或订阅键无归属段 ⇒ 不投（fail-closed）：原先不按归属过滤，
        // 任何人注册一个 https 回调即可持续收到**全站**充值/兑换/风控载荷（含订单号与金额）。
        $ownerId = (string) ($payload['user_id'] ?? '');

        $failed = [];
        try {
            $configs = PlatformConfig::where('group', 'webhook')->get();
            foreach ($configs as $c) {
                $data = json_decode($c->value, true);
                if (!$data || !in_array($event, $data['events'] ?? [], true)) continue;
                $subscriberId = strstr((string) $c->key, '_', true);
                if ($ownerId === '' || $subscriberId === false || $subscriberId !== $ownerId) continue;
                $url = (string) ($data['url'] ?? '');
                $subKey = mb_substr((string) $c->key, 0, 100);
                $storedEventId = $eventId !== null && $eventId !== '' ? mb_substr($eventId, 0, 100) : '';

                // 同订阅同事件已在重试队列中：本次不再直投，避免 Outbox 重放时重复投递
                if ($storedEventId !== ''
                    && WebhookDelivery::where('subscription_key', $subKey)
                        ->where('event_id', $storedEventId)
                        ->exists()
                ) {
                    continue;
                }

                $body = [
                    'event' => $event,
                    'event_id' => $eventId,
                    'payload' => $payload,
                    'timestamp' => time(),
                ];
                $error = null;
                $ok = self::deliverBody($url, $body, $error);
                if (!$ok) {
                    $failed[] = $url;
                    // 按订阅者落重试队列，由 WebhookRetryWorker 独立重投；
                    // 不抛异常让 Outbox 重投整个事件（那会重复投递给已成功的其它订阅者）
                    if ($storedEventId !== '') {
                        self::enqueueRetry($subKey, (int) $ownerId, $url, $event, $storedEventId, $body, (string) $error);
                    }
                }
            }
        } catch (\Throwable $e) {
            Log::warning('Webhook dispatch failed: ' . $e->getMessage(), [
                'event' => $event,
            ]);
            if (in_array($event, EventBus::RELIABLE_EVENTS, true)) {
                throw $e;
            }
        }

        if ($failed !== []) {
            Log::warning('Webhook deliver failed for subscribers', [
                'event'  => $event,
                'failed' => $failed,
            ]);
        }
    }

    /** 失败订阅者入队：唯一键 (subscription_key, event_id) 保证同一事件重试只入队一次 */
    private static function enqueueRetry(
        string $subscriptionKey,
        int $userId,
        string $url,
        string $event,
        string $eventId,
        array $body,
        string $error
    ): void {
        try {
            $row = new WebhookDelivery();
            $row->id = SnowflakeService::generate();
            $row->subscription_key = $subscriptionKey;
            $row->user_id = $userId;
            $row->url = mb_substr($url, 0, 500);
            $row->event = mb_substr($event, 0, 100);
            $row->event_id = $eventId;
            $row->body = json_encode($body, JSON_UNESCAPED_UNICODE);
            $row->attempts = 1; // 首次直投已失败一次
            $row->next_attempt_at = date('Y-m-d H:i:s', time() + self::RETRY_BASE);
            $row->status = WebhookDelivery::STATUS_PENDING;
            $row->last_error = mb_substr($error, 0, 500);
            $row->save();
        } catch (\Throwable $e) {
            // 撞唯一键 = 已入队；其它写失败也只能留日志，不能反过来中断事件消费
            Log::warning('Webhook retry enqueue failed: ' . $e->getMessage(), [
                'event'    => $event,
                'event_id' => $eventId,
            ]);
        }
    }

    protected function deliver(string $url, array $data): bool
    {
        return self::deliverBody($url, $data);
    }

    /** 单次投递（dispatch / 重试 worker / test 端点共用）；失败原因通过 $error 带出 */
    public static function deliverBody(string $url, array $data, ?string &$error = null): bool
    {
        if (!self::isSafeWebhookUrl($url)) {
            $error = 'unsafe webhook url';
            return false;
        }
        try {
            // 禁重定向：isSafeWebhookUrl 只校验首跳，跟随 302 可被重定向到内网
            (new \GuzzleHttp\Client(['timeout' => 5, 'allow_redirects' => false]))->post($url, ['json' => $data]);
            return true;
        } catch (\Throwable $e) {
            $error = mb_substr($e->getMessage(), 0, 500);
            Log::warning('Webhook deliver failed: ' . $e->getMessage(), [
                'url' => $url,
                'event' => $data['event'] ?? '',
            ]);
            return false;
        }
    }

    /**
     * SSRF 防护: 仅允许 https 公网地址, 拒绝内网/环回/保留 IP 段
     */
    #[Apidoc\NotParse()]
    public static function isSafeWebhookUrl(string $url): bool
    {
        if (!filter_var($url, FILTER_VALIDATE_URL)) return false;
        if (strtolower((string) parse_url($url, PHP_URL_SCHEME)) !== 'https') return false;
        $host = (string) parse_url($url, PHP_URL_HOST);
        if ($host === '') return false;
        $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : (gethostbynamel($host) ?: []);
        if (empty($ips)) return false;
        foreach ($ips as $ip) {
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                return false;
            }
        }
        return true;
    }
}
