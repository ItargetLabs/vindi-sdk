<?php

declare(strict_types=1);

namespace VindiSdk;

use InvalidArgumentException;

/**
 * Código nosso gravado na Vindi, de cliente ou de venda. Outros caracteres mudariam o filtro da busca.
 */
final class SearchableCode
{
    private const PATTERN = '/^[A-Za-z0-9_-]+\z/';

    public static function assertValid(string $code): void
    {
        if (preg_match(self::PATTERN, $code) !== 1) {
            throw new InvalidArgumentException('O código só aceita letras, números, - e _');
        }
    }
}
