<?php

declare(strict_types=1);

namespace Waffy\Payment\Model;

use Magento\Framework\App\DeploymentConfig;
use Waffy\Ecommerce\Webhook\CallbackToken;

/** The SDK's callback tokens, keyed by this installation's crypt key. */
class CallbackTokens
{
    public function __construct(
        private readonly DeploymentConfig $deploymentConfig,
    ) {}

    public function webhook(): string
    {
        return CallbackToken::for($this->key(), 'webhook');
    }

    public function isWebhook(string $token): bool
    {
        return CallbackToken::matches($this->key(), 'webhook', $token);
    }

    public function returnFor(string $incrementId): string
    {
        return CallbackToken::for($this->key(), 'return:' . $incrementId);
    }

    public function isReturnFor(string $incrementId, string $token): bool
    {
        return CallbackToken::matches($this->key(), 'return:' . $incrementId, $token);
    }

    private function key(): string
    {
        return (string) $this->deploymentConfig->get('crypt/key');
    }
}
