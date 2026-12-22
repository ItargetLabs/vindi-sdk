<?php

declare(strict_types=1);

namespace VindiSdk\StoredCard;

use VindiSdk\Customer;
use VindiSdk\Exception\VindiApiException;
use VindiSdk\VindiBaseClient;

/**
 * Chamadas à Vindi usadas pelo StoredCardClient. Não use direto: aqui a cobrança não tem a proteção contra repetição.
 *
 * @internal
 */
final class StoredCardApi extends VindiBaseClient
{
    /**
     * @throws VindiApiException
     */
    public function findCustomerId(string $code): ?int
    {
        $customer = $this->findCustomerByCode($code);

        return $customer === null ? null : (int) $customer['id'];
    }

    /**
     * Torna público o cadastro do cliente base, para o StoredCardClient usar.
     *
     * @throws VindiApiException
     */
    public function createCustomer(Customer $customer): int
    {
        return parent::createCustomer($customer);
    }

    /**
     * @return array<string, mixed>
     * @throws VindiApiException
     */
    public function createPaymentProfile(int $customerId, string $gatewayToken): array
    {
        $response = $this->postPaymentProfiles([
            'customer_id' => $customerId,
            'gateway_token' => $gatewayToken,
            'payment_method_code' => 'credit_card',
        ]);

        return (array) ($response['payment_profile'] ?? []);
    }

    /**
     * @return list<array<string, mixed>>
     * @throws VindiApiException
     */
    public function findActiveCreditCards(int $customerId): array
    {
        return $this->search(
            'payment_profiles',
            "customer_id={$customerId} status=active type=PaymentProfile_CreditCard",
            '&sort_by=created_at&sort_order=desc'
        );
    }

    /**
     * @throws VindiApiException
     */
    public function deletePaymentProfile(int $paymentProfileId): void
    {
        $this->requestJson('DELETE', "payment_profiles/{$paymentProfileId}?remove_permanently=true", [], true);
    }

    /**
     * @return list<array<string, mixed>>
     * @throws VindiApiException
     */
    public function findBillsByCode(string $code): array
    {
        return $this->searchByCode('bills', $code);
    }

    /**
     * @return array<string, mixed>
     * @throws VindiApiException
     */
    public function cancelBill(string $billId): array
    {
        return (array) ($this->requestJson('DELETE', 'bills/' . urlencode($billId), [], true)['bill'] ?? []);
    }
}
