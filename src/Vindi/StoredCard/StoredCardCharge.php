<?php

declare(strict_types=1);

namespace VindiSdk\StoredCard;

final class StoredCardCharge
{
    /**
     * @param string|null $reference nosso número da venda; confira com o que foi pedido, assim como o valor
     * @param string|null $nextAttemptAt quando a Vindi vai tentar cobrar de novo sozinha; cancelCharge impede
     * @param array<string, mixed> $gatewayResponse fatura inteira, com dados do cliente; filtre antes de gravar
     */
    private function __construct(
        public readonly string $billId,
        public readonly ?string $reference,
        public readonly ?float $amount,
        public readonly StoredCardChargeStatus $status,
        public readonly ?string $nsu,
        public readonly ?string $authorizationCode,
        public readonly ?string $responseCode,
        public readonly ?string $message,
        public readonly ?string $brandTid,
        public readonly ?string $transactionLinkId,
        public readonly ?string $nextAttemptAt,
        public readonly array $gatewayResponse
    ) {
    }

    /**
     * @param array<string, mixed> $bill fatura devolvida pela Vindi
     */
    public static function fromBill(array $bill): self
    {
        $charge = (array) ($bill['charges'][0] ?? []);
        $transaction = (array) ($charge['last_transaction'] ?? []);
        $acquirerFields = (array) ($transaction['gateway_response_fields'] ?? []);

        return new self(
            billId: (string) $bill['id'],
            reference: self::text($bill, 'code'),
            amount: isset($bill['amount']) ? (float) $bill['amount'] : null,
            status: StoredCardChargeStatus::fromVindi(
                (string) ($bill['status'] ?? ''),
                (string) ($transaction['status'] ?? '')
            ),
            nsu: self::text($transaction, 'gateway_transaction_id'),
            authorizationCode: self::text($transaction, 'gateway_authorization'),
            responseCode: self::text($transaction, 'gateway_response_code'),
            message: self::text($transaction, 'gateway_message'),
            brandTid: self::text($acquirerFields, 'brand_tid'),
            transactionLinkId: self::text($acquirerFields, 'transaction_link_id')
                ?? self::text($acquirerFields, 'transaction_link_identifier'),
            nextAttemptAt: self::text($charge, 'next_attempt'),
            gatewayResponse: $bill
        );
    }

    /**
     * @param array<string, mixed> $fields
     */
    private static function text(array $fields, string $name): ?string
    {
        $value = $fields[$name] ?? null;

        return is_scalar($value) && (string) $value !== '' ? (string) $value : null;
    }
}
