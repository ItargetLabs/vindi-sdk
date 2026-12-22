<?php

declare(strict_types=1);

namespace VindiSdk\Tests\Unit;

use DomainException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use VindiSdk\StoredCard\CardExpiration;

class CardExpirationTest extends TestCase
{
    /**
     * @return array<string, array{string, int, int}>
     */
    public static function acceptedFormats(): array
    {
        return [
            'data completa' => ['2029-01-31T23:59:59.000-03:00', 1, 2029],
            'mês e ano com quatro dígitos' => ['12/2028', 12, 2028],
            'mês e ano com dois dígitos' => ['07/30', 7, 2030],
        ];
    }

    #[DataProvider('acceptedFormats')]
    public function testReadsMonthAndYear(string $value, int $month, int $year): void
    {
        $expiration = CardExpiration::fromVindi($value);

        $this->assertSame($month, $expiration->month);
        $this->assertSame($year, $expiration->year);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function refusedFormats(): array
    {
        return [
            'vazio' => [''],
            'texto' => ['sem validade'],
            'mês inexistente' => ['13/2028'],
        ];
    }

    #[DataProvider('refusedFormats')]
    public function testRefusesUnexpectedFormat(string $value): void
    {
        $this->expectException(DomainException::class);

        CardExpiration::fromVindi($value);
    }
}
