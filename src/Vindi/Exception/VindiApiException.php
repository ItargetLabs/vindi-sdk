<?php

declare(strict_types=1);

namespace VindiSdk\Exception;

use Exception;

/**
 * Erro numa chamada à API da Vindi. Sem resposta (timeout, conexão), statusCode é null.
 * A mensagem leva a resposta da Vindi: serve para o log interno, não para a tela.
 * Não leva a exceção do Guzzle em previous: ela carrega o corpo da requisição, com os dados do cartão.
 */
final class VindiApiException extends Exception
{
    private const RATE_LIMITED = 429;

    /** Códigos que a Vindi documenta como requisição não processada. Fora da lista, o resultado é desconhecido. */
    private const REFUSED = [400, 401, 402, 403, 404, 406, 422, self::RATE_LIMITED];

    /**
     * @param list<string> $refusedParameters campos que a Vindi apontou como inválidos
     */
    public function __construct(
        string $message,
        public readonly ?int $statusCode = null,
        private readonly array $refusedParameters = []
    ) {
        parent::__construct($message);
    }

    /**
     * A Vindi respondeu que não aceitou a requisição, então nada foi processado.
     */
    public function wasRefusedByApi(): bool
    {
        return in_array($this->statusCode, self::REFUSED, true);
    }

    /**
     * Limite de requisições atingido. Pode repetir depois, com a mesma referência.
     */
    public function wasRateLimited(): bool
    {
        return $this->statusCode === self::RATE_LIMITED;
    }

    public function isNotFound(): bool
    {
        return $this->statusCode === 404;
    }

    public function refusedParameter(string $name): bool
    {
        return in_array($name, $this->refusedParameters, true);
    }
}
