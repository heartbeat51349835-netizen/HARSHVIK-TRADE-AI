<?php
/**
 * HARSHVIK GROUP - Internal Virtual Demo Broker Adapter
 * Routes Demo Account orders cleanly through DemoTradingService.
 */

declare(strict_types=1);

class InternalDemoBrokerAdapter implements BrokerAdapterInterface
{
    public function getProviderCode(): string
    {
        return 'demo_internal';
    }

    public function getCapabilities(): array
    {
        return [
            'mode' => 'demo',
            'real_funds' => false,
            'market_orders' => true,
            'pending_orders' => true,
            'sl_tp_modification' => true,
            'supported_markets' => ['FOREX', 'COMMODITIES', 'CRYPTO', 'US_EQUITIES', 'INDIAN'],
        ];
    }

    public function placeOrder(array $account, array $orderRequest): array
    {
        return DemoTradingService::placeOrder($account, $orderRequest);
    }

    public function modifyPosition(array $account, string $positionUuid, ?float $stopLoss, ?float $takeProfit): array
    {
        return DemoTradingService::modifyPosition($account, $positionUuid, $stopLoss, $takeProfit);
    }

    public function closePosition(array $account, string $positionUuid, string $reason = 'MANUAL'): array
    {
        return DemoTradingService::closePosition($account, $positionUuid, $reason);
    }

    public function cancelOrder(array $account, string $orderUuid): array
    {
        return DemoTradingService::cancelOrder($account, $orderUuid);
    }
}
