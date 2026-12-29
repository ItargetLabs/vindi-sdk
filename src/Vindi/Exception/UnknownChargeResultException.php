<?php

declare(strict_types=1);

namespace VindiSdk\Exception;

use Exception;

/**
 * Não dá para saber se a cobrança aconteceu. Quem chama deve consultar pela referência, nunca cobrar de novo.
 */
final class UnknownChargeResultException extends Exception
{
    public function __construct(public readonly string $reference, string $reason)
    {
        parent::__construct(sprintf('Resultado desconhecido da cobrança %s: %s', $reference, $reason));
    }
}
