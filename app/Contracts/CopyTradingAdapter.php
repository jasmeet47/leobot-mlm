<?php

namespace App\Contracts;

interface CopyTradingAdapter
{
    public function ready(): bool;

    public function connect(object $account, object $broker): array;

    public function reconcile(object $operation): ?array;

    public function execute(object $operation, array $order): array;
}
