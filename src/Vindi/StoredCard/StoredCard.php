<?php

declare(strict_types=1);

namespace VindiSdk\StoredCard;

use DomainException;

/**
 * Cartão guardado na Vindi: a referência para cobrar e o que pode aparecer na tela.
 */
final class StoredCard
{
    private function __construct(
        public readonly int $paymentProfileId,
        public readonly int $customerId,
        public readonly string $brand,
        public readonly string $lastFourDigits,
        public readonly string $holderName,
        public readonly CardExpiration $expiration
    ) {
    }

    /**
     * @param array<string, mixed> $profile payment_profile devolvido pela Vindi
     */
    public static function fromPaymentProfile(int $customerId, array $profile): self
    {
        if (!isset($profile['id'])) {
            throw new DomainException('A Vindi não devolveu o cartão salvo');
        }

        return new self(
            paymentProfileId: (int) $profile['id'],
            customerId: $customerId,
            brand: (string) ($profile['payment_company']['code'] ?? ''),
            lastFourDigits: (string) ($profile['card_number_last_four'] ?? ''),
            holderName: (string) ($profile['holder_name'] ?? ''),
            expiration: CardExpiration::fromVindi((string) ($profile['card_expiration'] ?? ''))
        );
    }
}
