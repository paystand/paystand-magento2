<?php

namespace PayStand\PayStandMagento\Model\Config\Source;

use PayStand\PayStandMagento\Plugin\CapturedQuoteSubmit;

class CapturedCartGuard implements \Magento\Framework\Option\ArrayInterface
{
    /**
     * @return array
     */
    public function toOptionArray()
    {
        // Literal __() calls so i18n:collect-phrases still finds these strings.
        return [
            [
                'value' => CapturedQuoteSubmit::MODE_OFF,
                'label' => __('Place the order at the current cart prices'),
            ],
            [
                'value' => CapturedQuoteSubmit::MODE_LOG_ONLY,
                'label' => __('Place the order and record the difference'),
            ],
            [
                'value' => CapturedQuoteSubmit::MODE_REFUSE,
                'label' => __('Do not place the order'),
            ],
        ];
    }
}
