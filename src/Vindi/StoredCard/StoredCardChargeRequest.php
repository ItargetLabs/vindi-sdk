<?php

declare(strict_types=1);

namespace VindiSdk\StoredCard;

use DomainException;
use VindiSdk\BillAffiliate;

final class StoredCardChargeRequest
{
    /**
     * @param string $reference nosso número da venda, único por tentativa; é por ele que a cobrança é achada depois
     * @param array<int, BillAffiliate> $affiliates
     * @param string|null $brandTid identificador da primeira cobrança do ciclo (Visa e Elo)
     * @param string|null $transactionLinkId identificador da primeira cobrança do ciclo (Mastercard)
     */
    public function __construct(
        public readonly int $customerId,
        public readonly int $paymentProfileId,
        public readonly float $amount,
        public readonly string $reference,
        public readonly string $description,
        public readonly int $installments = 1,
        public readonly array $affiliates = [],
        public readonly ?string $brandTid = null,
        public readonly ?string $transactionLinkId = null
    ) {
        if (round($amount, 2) <= 0) {
            throw new DomainException('O valor da cobrança precisa ser de pelo menos um centavo');
        }
        if ($installments < 1) {
            throw new DomainException('A cobrança precisa de pelo menos uma parcela');
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function toBillPayload(int $productId): array
    {
        $optional = [
            'installments' => $this->installments > 1 ? $this->installments : null,
            'bill_affiliates' => array_map(
                static fn (BillAffiliate $affiliate): array => $affiliate->toArray(),
                $this->affiliates
            ),
            'brand_tid' => $this->brandTid,
            'transaction_link_id' => $this->transactionLinkId,
        ];

        return [
            'customer_id' => $this->customerId,
            'code' => $this->reference,
            'payment_method_code' => 'credit_card',
            'payment_profile' => ['id' => $this->paymentProfileId],
            'bill_items' => [
                [
                    'product_id' => $productId,
                    'description' => $this->description,
                    'amount' => round($this->amount, 2),
                ],
            ],
            ...array_filter($optional),
        ];
    }
}
