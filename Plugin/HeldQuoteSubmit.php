<?php
declare(strict_types=1);

namespace PayStand\PayStandMagento\Plugin;

use Magento\Framework\Exception\LocalizedException;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\QuoteManagement;
use PayStand\PayStandMagento\Helper\PreauthStore;

/**
 * Refuses placeOrder when the card was authorized for another cart total. No money has moved,
 * so the payer pays again. Paystand then places a new hold and releases the old one.
 */
class HeldQuoteSubmit
{
    /** @var PreauthStore */
    private $preauthStore;

    public function __construct(PreauthStore $preauthStore)
    {
        $this->preauthStore = $preauthStore;
    }

    /**
     * @param array $orderData
     * @return void
     * @throws LocalizedException
     */
    public function beforeSubmit(QuoteManagement $subject, Quote $quote, $orderData = [])
    {
        $isHeldForAnotherTotal = $this->preauthStore->isHoldOnly($quote)
            && !$this->preauthStore->holdMatchesQuote($quote);
        if ($isHeldForAnotherTotal) {
            throw new LocalizedException(
                __('Your cart changed after your card was authorized. Pay again to place the order.')
            );
        }
    }
}
