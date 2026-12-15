<?php

namespace NetworkInternational\NGenius\Model\Aft;

/**
 * Parses billing name components and sanitises strings for AFT token payload.
 */
class NameParser
{
    /**
     * Parses billing name into First, Middle, and Last name components.
     *
     * @param string $firstname
     * @param string $middlename
     * @param string $lastname
     * @return array{first: string, mid: string, last: string}
     */
    public function parseBillingName(string $firstname, string $middlename, string $lastname): array
    {
        $first = $this->cleanAndTruncate($firstname, 35);
        $mid   = $this->cleanAndTruncate($middlename, 35);
        $last  = $this->cleanAndTruncate($lastname, 35);

        // Fallback: If middle name is empty, attempt split on composite first name
        if (empty($mid) && strpos($first, ' ') !== false) {
            $parts = explode(' ', $first, 2);
            $first = $parts[0];
            $mid   = $parts[1];
        }

        return [
            'first' => $first,
            'mid'   => $mid,
            'last'  => $last,
        ];
    }

    /**
     * Sanitises a value by removing non-alphanumeric characters (except spaces)
     * and truncates to the given maximum byte length.
     *
     * @param string|null $val
     * @param int         $maxLength
     * @return string
     */
    public function cleanAndTruncate(?string $val, int $maxLength): string
    {
        if (empty($val)) {
            return '';
        }

        // Remove non-alphanumeric chars (excluding spaces)
        $clean = preg_replace('/[^a-zA-Z0-9 ]/', '', $val);

        return trim(substr((string)$clean, 0, $maxLength));
    }
}

