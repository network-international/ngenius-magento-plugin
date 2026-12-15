<?php

namespace NetworkInternational\NGenius\Observer;

use Magento\Checkout\Model\Session;
use Magento\Framework\Event\ObserverInterface;

/**
 * NGenius checkout info observer implementation
 *
 * Class Standard
 */
class Standard implements ObserverInterface
{
    protected Session $checkoutSession;

    protected \Magento\Framework\Message\ManagerInterface $messageManager;

    /**
     * Standard constructor.
     */
    public function __construct(
        Session $checkoutSession,
        \Magento\Framework\Message\ManagerInterface $messageManager
    ) {
        $this->checkoutSession = $checkoutSession;
        $this->messageManager  = $messageManager;
    }

    /**
     * Execute.
     */
    public function execute(\Magento\Framework\Event\Observer $observer): void
    {
        $redirectionUrl = $this->checkoutSession->getPaymentURL();
        if ($redirectionUrl) {
            $message = 'Go to <a href="' . $redirectionUrl . '" target="_blank">payment page</a> to do the transaction';
            $this->messageManager->addNoticeMessage(__($message));
        }
    }
}
