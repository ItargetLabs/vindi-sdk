<?php

declare(strict_types=1);

namespace VindiSdk\StoredCard;

use DomainException;

final class CardExpiration
{
    private const ISO_DATE = '/^(?<year>\d{4})-(?<month>0[1-9]|1[0-2])-/';
    private const MONTH_AND_YEAR = '/^(?<month>0[1-9]|1[0-2])\/(?<year>\d{4}|\d{2})$/';
    private const CENTURY = 2000;

    private function __construct(public readonly int $month, public readonly int $year)
    {
    }

    /**
     * A Vindi recebe a validade como MM/AAAA e devolve como data completa.
     */
    public static function fromVindi(string $value): self
    {
        $matches = [];
        $isKnownFormat = preg_match(self::ISO_DATE, $value, $matches) === 1
            || preg_match(self::MONTH_AND_YEAR, $value, $matches) === 1;
        if (!$isKnownFormat) {
            throw new DomainException('Validade do cartão em formato inesperado na resposta da Vindi');
        }
        $year = (int) $matches['year'];

        return new self((int) $matches['month'], $year < self::CENTURY ? $year + self::CENTURY : $year);
    }
}
