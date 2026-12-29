<?php

declare(strict_types=1);

namespace VindiSdk\Exception;

use Exception;

/**
 * Não dá para saber se o cartão foi guardado. Quem chama deve conferir a lista de cartões do cliente.
 */
final class UnknownStoredCardResultException extends Exception
{
    public function __construct(public readonly int $customerId, string $reason)
    {
        parent::__construct(
            sprintf('Resultado desconhecido ao guardar cartão do cliente %d: %s', $customerId, $reason)
        );
    }
}
