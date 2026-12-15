<?php

namespace NetworkInternational\NGenius\Block;

use Magento\Framework\Phrase;
use Magento\Payment\Block\ConfigurableInfo;

/**
 * Class Info
 *
 * Info Driver for Block
 */
class Info extends ConfigurableInfo
{
    /**
     * Returns label
     *
     * @param string $field
     */
    protected function getLabel($field): Phrase
    {
        return __($field);
    }
}
