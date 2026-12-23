<?php

namespace KimaiPlugin\MileageBundle\Service;

/**
 * A hit of the address search.
 */
final class AddressMatch
{
    public function __construct(
        public readonly string $label,
        public readonly float $latitude,
        public readonly float $longitude,
    ) {
    }
}
