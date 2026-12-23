<?php
/*
 * Copyright (c) 2026 erik <erik@erik.xyz> — https://erik.xyz
 */

/**
 * 兑换幂等重放响应自检（stub 掉框架/DB，无扩展依赖）：
 *   php tests/unit/exchange_idempotency_test.php
 */

namespace common\model {
    class ExchangeRecord
    {
        public $id;
        public $user_id;
        public $direction;
        public $platform_amount;
        public $game_amount;
        public $spread_fee;
        public $rate;
    }

    class Transaction
    {
        public static $balanceAfter = '37.50000000';

        public static function where($col, $value)
        {
            return new ExchangeTransactionQuery();
        }
    }

    class ExchangeTransactionQuery
    {
        public function where($col, $value)
        {
            return $this;
        }

        public function value($col)
        {
            return Transaction::$balanceAfter;
        }
    }

    class UserWallet
    {
        public static $found = false;
        public static $balance = '0.0000';

        public static function where($col, $value)
        {
            return new ExchangeWalletQuery();
        }
    }

    class ExchangeWalletQuery
    {
        public function first()
        {
            return UserWallet::$found ? (object) ['balance' => UserWallet::$balance] : null;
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
    require __DIR__ . '/../../service/app/api/v1/controller/ExchangeController.php';

    function check(string $name, bool $ok): void
    {
        if (!$ok) {
            fwrite(STDERR, "FAIL $name\n");
            exit(1);
        }
        echo "ok $name\n";
    }

    $record = new \common\model\ExchangeRecord();
    $record->id = 77;
    $record->user_id = 9;
    $record->direction = 'in';
    $record->platform_amount = '50.0000';
    $record->game_amount = '475.0000';
    $record->spread_fee = '25.0000';
    $record->rate = '10.00000000';

    $rc = new ReflectionClass(\app\api\v1\controller\ExchangeController::class);
    $ctrl = $rc->newInstanceWithoutConstructor();
    $method = $rc->getMethod('exchangePayload');
    $method->setAccessible(true);
    $payload = $method->invoke($ctrl, $record);

    check('exchange_id 重新编码', $payload['exchange_id'] === 'h77');
    check('direction 原样返回', $payload['direction'] === 'in');
    check('platform_amount 取记录留存值', $payload['platform_amount'] === '50.0000');
    check('game_amount 取记录留存值', $payload['game_amount'] === '475.0000');
    check('spread_fee/rate 原样返回', $payload['spread_fee'] === '25.0000' && $payload['rate'] === '10.00000000');
    check('balance_after 取平台侧兑换流水', $payload['balance_after'] === '37.50000000');

    \common\model\Transaction::$balanceAfter = null;
    \common\model\UserWallet::$found = true;
    \common\model\UserWallet::$balance = '99.1234';
    $fallback = $method->invoke($ctrl, $record);
    check('流水缺失时回落当前钱包余额', $fallback['balance_after'] === '99.1234');
}
