<?php

namespace NetworkInternational\NGenius\Model\Checkout;

use Magento\Checkout\Model\ConfigProviderInterface;
use Magento\Framework\View\Asset\Repository;
use NetworkInternational\NGenius\Gateway\Config\Config;

class ConfigProvider implements ConfigProviderInterface
{
    private Repository $assetRepo;

    private Config $config;

    /**
     * ConfigProvider constructor.
     */
    public function __construct(
        Repository $assetRepo,
        Config $config
    ) {
        $this->assetRepo = $assetRepo;
        $this->config    = $config;
    }

    /**
     * Retrieve configuration array.
     */
    public function getConfig(): array
    {
        $logoUrl = $this->assetRepo->getUrl('NetworkInternational_NGenius::images/ngenius_logo.png');

        return [
            'payment' => [
                'ngeniusonline' => [
                    'logoSrc'    => $logoUrl,
                    'isAftEnabled' => $this->config->isAftEnabled(),
                ]
            ]
        ];
    }
}
