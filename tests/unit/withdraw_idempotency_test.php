<?php
/*
 * Copyright (c) 2026 erik <erik@erik.xyz> — https://erik.xyz
 */

/**
 * 提现幂等重放响应自检（stub 掉框架/DB，无扩展依赖）：
 *   php tests/unit/withdraw_idempotency_test.php
 */

namespace {
    // 精简 bcsub（容器内无 bcmath 扩展时用定点整数实现，仅覆盖本测试的正数用例）
    if (!function_exists('bcsub')) {
        function bcsub(string $left, string $right, int $scale = 0): string
        {
            $toInt = static function (string $v) use ($scale): int {
                $neg = str_starts_with($v, '-');
                if ($neg) {
                    $v = substr($v, 1);
                }
                [$i, $f] = array_pad(explode('.', $v, 2), 2, '');
                $n = (int) ($i ?: '0') * (10 ** $scale) + (int) str_pad(substr($f, 0, $scale), $scale, '0');
                return $neg ? -$n : $n;
            };
            $r = $toInt($left) - $toInt($right);
            $sign = $r < 0 ? '-' : '';
            $r = abs($r);
            $unit = 10 ** $scale;
            return $sign . intdiv($r, $unit) . ($scale > 0 ? '.' . str_pad((string) ($r % $unit), $scale, '0', STR_PAD_LEFT) : '');
        }
    }
}

namespace common\model {
    class WithdrawOrder
    {
        public $id;
        public $order_no;
        public $user_id;
        public $platform_amount;
        public $fiat_amount;
        public $status;
        public $created_at;
    }

    class Transaction
    {
        public static function where($col, $value)
        {
            return new TransactionQuery();
        }
    }

    class TransactionQuery
    {
        public function where($col, $value)
        {
            return $this;
        }

        public function value($col)
        {
            return '37.50000000';
        }
    }

    class UserWallet
    {
        public static function where($col, $value)
        {
            return new UserWalletQuery();
        }
    }

    class UserWalletQuery
    {
        public function first()
        {
            return null;
        }
    }
}

namespace app\api\v1\controller {
    class BaseController
    {
        protected function encodeId(int $id): string
        {
            return 'h' . $id;
        }
    }
}

namespace {
    require __DIR__ . '/../../service/app/api/v1/controller/WithdrawController.php';

    function check(string $name, bool $ok): void
    {
        if (!$ok) {
            fwrite(STDERR, "FAIL $name\n");
            exit(1);
        }
        echo "ok $name\n";
    }

    $order = new \common\model\WithdrawOrder();
    $order->id = 42;
    $order->order_no = 'WTH20261223000000000001';
    $order->user_id = 9;
    $order->platform_amount = '50.0000';
    $order->fiat_amount = '45.0000';
    $order->status = 'approved';
    $order->created_at = '2026-12-23 10:00:00';

    $rc = new ReflectionClass(\app\api\v1\controller\WithdrawController::class);
    $ctrl = $rc->newInstanceWithoutConstructor();
    $method = $rc->getMethod('appliedPayload');
    $method->setAccessible(true);
    $payload = $method->invoke($ctrl, $order);

    check('order_id 重新编码', $payload['order_id'] === 'h42');
    check('order_no 原样返回', $payload['order_no'] === 'WTH20261223000000000001');
    check('fee 由金额反推', $payload['fee'] === '5.0000');
    check('actual_amount 取订单留存值', $payload['actual_amount'] === '45.0000');
    check('balance_after 取扣款流水', $payload['balance_after'] === '37.50000000');
    check('status/created_at 原样返回', $payload['status'] === 'approved' && $payload['created_at'] === '2026-12-23 10:00:00');
}
