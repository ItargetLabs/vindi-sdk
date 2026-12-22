<?php

declare(strict_types=1);

namespace VindiSdk\StoredCard;

use DomainException;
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
     * @return list<array<string, mixed>>
     * @throws VindiApiException
     */
    public function findCustomersByCode(string $code): array
    {
        return $this->search('customers', 'code=' . $code);
    }

    /**
     * @throws VindiApiException
     */
    public function createCustomer(Customer $customer): int
    {
        $response = $this->requestJson('POST', 'customers', $this->buildCustomerPayload($customer), true);
        if (!isset($response['customer']['id'])) {
            throw new DomainException('A Vindi não devolveu o cliente cadastrado');
        }

        return (int) $response['customer']['id'];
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
        return $this->search('bills', 'code=' . $code);
    }

    /**
     * @return array<string, mixed>
     * @throws VindiApiException
     */
    public function cancelBill(string $billId): array
    {
        return (array) ($this->requestJson('DELETE', 'bills/' . urlencode($billId), [], true)['bill'] ?? []);
    }

    /**
     * Sem a lista na resposta não dá para dizer que nada foi encontrado, por isso é erro e não lista vazia.
     *
     * @return list<array<string, mixed>>
     * @throws VindiApiException
     * @throws DomainException a resposta veio incompleta
     */
    private function search(string $resource, string $query, string $sort = ''): array
    {
        $response = $this->requestJson('GET', $resource . '?query=' . urlencode($query) . $sort, [], true);
        if (!is_array($response[$resource] ?? null)) {
            throw new DomainException("A Vindi não devolveu a lista de {$resource}");
        }

        $rows = array_values($response[$resource]);
        if (count(array_filter(array_column($rows, 'id'))) !== count($rows)) {
            throw new DomainException("A Vindi devolveu {$resource} sem id");
        }

        return $rows;
    }
}
