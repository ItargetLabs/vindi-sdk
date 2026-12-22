<?php

declare(strict_types=1);

namespace VindiSdk\Exception;

use Exception;

/**
 * Erro numa chamada à API da Vindi. Sem resposta (timeout, conexão), statusCode é null.
 * Não leva a exceção do Guzzle em previous: ela carrega o corpo da requisição, com os dados do cartão.
 */
final class VindiApiException extends Exception
{
    public function __construct(string $message, public readonly ?int $statusCode = null)
    {
        parent::__construct($message);
    }

    /**
     * A Vindi respondeu que não aceitou a requisição, então nada foi processado.
     */
    public function wasRefusedByApi(): bool
    {
        return $this->statusCode !== null && $this->statusCode >= 400 && $this->statusCode < 500;
    }

    public function isNotFound(): bool
    {
        return $this->statusCode === 404;
    }
}
