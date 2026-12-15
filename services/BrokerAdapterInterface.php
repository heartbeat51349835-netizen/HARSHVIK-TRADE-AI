<?php
/**
 * HARSHVIK GROUP - Broker Execution Abstraction Interface
 * Implemented by InternalDemoBrokerAdapter today and extensible to external live brokers
 * (MetaTrader 5 Bridge, cTrader Open API, OANDA v20, Indian Broker APIs) without changing terminal UI.
 */

declare(strict_types=1);

interface BrokerAdapterInterface
{
    public function getProviderCode(): string;

    public function getCapabilities(): array;

    public function placeOrder(array $account, array $orderRequest): array;

    public function modifyPosition(array $account, string $positionUuid, ?float $stopLoss, ?float $takeProfit): array;

    public function closePosition(array $account, string $positionUuid, string $reason = 'MANUAL'): array;

    public function cancelOrder(array $account, string $orderUuid): array;
}
