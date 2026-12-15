<?php

namespace App\Services;

use App\Contracts\PaymentGatewayInterface;
use App\Gateways\BictorysGateway;
use App\Gateways\PayDunyaGateway;
use App\Models\PlatformSetting;
use InvalidArgumentException;

class GatewayResolver
{
    /**
     * Get the currently active gateway for new operations.
     */
    public function getActiveGateway(): PaymentGatewayInterface
    {
        $gatewayKey = PlatformSetting::getValue('active_payment_gateway') ?? 'paydunya';

        return $this->resolve($gatewayKey);
    }

    /**
     * Resolve a gateway implementation by its key.
     * This is used for existing operations where the gateway used is stored.
     *
     * @param  string  $gatewayKey  Gateway key such as 'paydunya' or 'bictorys'
     *
     * @throws InvalidArgumentException if the gateway key is unknown
     */
    public function resolve(string $gatewayKey): PaymentGatewayInterface
    {
        return match ($gatewayKey) {
            'paydunya' => app(PayDunyaGateway::class),
            'bictorys' => app(BictorysGateway::class),
            default => throw new InvalidArgumentException("Gateway inconnu: {$gatewayKey}")
        };
    }
}
