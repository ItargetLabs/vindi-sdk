<?php

declare(strict_types=1);

namespace VindiSdk\StoredCard;

/**
 * PENDING não encerra a tentativa: a cobrança ainda pode ser aprovada e não libera outra.
 */
enum StoredCardChargeStatus: string
{
    case APPROVED = 'approved';
    case REJECTED = 'rejected';
    case PENDING = 'pending';
    case CANCELLED = 'cancelled';

    /**
     * Na recusa a fatura continua pendente na Vindi; só a última transação diz que o cartão foi recusado.
     */
    public static function fromVindi(string $billStatus, string $transactionStatus): self
    {
        return match (true) {
            $billStatus === 'paid' => self::APPROVED,
            $billStatus === 'canceled' => self::CANCELLED,
            $transactionStatus === 'rejected' => self::REJECTED,
            default => self::PENDING,
        };
    }
}
