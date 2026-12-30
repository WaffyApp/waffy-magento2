<?php

declare(strict_types=1);

namespace Waffy\Payment\Model\Setup;

use Magento\Framework\Notification\MessageInterface;
use Magento\Framework\UrlInterface;
use Waffy\Payment\Model\Config;

/**
 * Admin warning while a connected store's webhook URL is not registered with
 * Waffy (after an update or a domain change): order statuses stop updating
 * until the merchant runs Verify again.
 */
class VerifyRequiredMessage implements MessageInterface
{
    public function __construct(
        private readonly Config $config,
        private readonly SetupService $setup,
        private readonly UrlInterface $url,
    ) {}

    public function getIdentity(): string
    {
        return 'waffy_verify_required';
    }

    public function isDisplayed(): bool
    {
        return $this->config->getClientId() !== ''
            && !$this->setup->isWebhookRegistered($this->config->getEnvironmentEnum());
    }

    public function getText(): string
    {
        return (string) __(
            'Waffy: order statuses are not updating. <a href="%1">Open the Waffy setup</a> and run Verify to register this store\'s webhook.',
            $this->url->getUrl('waffy/setup/index'),
        );
    }

    public function getSeverity(): int
    {
        return self::SEVERITY_CRITICAL;
    }
}
