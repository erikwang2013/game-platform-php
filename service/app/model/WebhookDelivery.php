<?php
/*
 * Copyright (c) 2026 erik <erik@erik.xyz> — https://erik.xyz
 */

declare(strict_types=1);

namespace app\model;

use support\Model;

/**
 * Webhook 按订阅者重试队列 —— (subscription_key, event_id) 唯一防同一事件重复入队。
 * 投递成功即删行；失败按退避重试，超过上限置 status=dead 留痕。
 */
class WebhookDelivery extends Model
{
    protected $table = 'webhook_delivery';

    public $incrementing = false;
    protected $keyType = 'int';
    public $timestamps = false;

    public const STATUS_PENDING = 0;
    public const STATUS_DEAD = 1;

    protected $fillable = [
        'id',
        'subscription_key',
        'user_id',
        'url',
        'event',
        'event_id',
        'body',
        'attempts',
        'next_attempt_at',
        'status',
        'last_error',
    ];

    protected $casts = [
        'user_id'  => 'int',
        'attempts' => 'int',
        'status'   => 'int',
    ];
}
