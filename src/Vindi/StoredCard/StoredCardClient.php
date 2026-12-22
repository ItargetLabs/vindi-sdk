<?php

declare(strict_types=1);

namespace VindiSdk\StoredCard;

use GuzzleHttp\Client;
use InvalidArgumentException;
use VindiSdk\Customer;
use VindiSdk\Exception\UnknownChargeResultException;
use VindiSdk\Exception\VindiApiException;
use VindiSdk\Store;
use VindiSdk\VindiBaseClient;

class StoredCardClient extends VindiBaseClient
{
    private const VALID_REFERENCE = '/^[A-Za-z0-9_-]+$/';

    public function __construct(Store $store, private int $productId, ?Client $httpClient = null)
    {
        parent::__construct($store, $httpClient);
    }

    /**
     * @param string $gatewayToken token de uso único, criado com a chave pública e válido por poucos minutos
     */
    public function storeCard(Customer $customer, string $gatewayToken): StoredCard
    {
        $customerId = $this->insureCustomer($customer);
        $response = $this->postPaymentProfiles([
            'customer_id' => $customerId,
            'gateway_token' => $gatewayToken,
            'payment_method_code' => 'credit_card',
        ]);

        return StoredCard::fromPaymentProfile($customerId, (array) ($response['payment_profile'] ?? []));
    }

    /**
     * @throws VindiApiException a Vindi não aceitou a requisição e nada foi cobrado
     * @throws UnknownChargeResultException não dá para saber se cobrou; consulte com findChargeByReference
     */
    public function chargeStoredCard(StoredCardChargeRequest $request): StoredCardCharge
    {
        $this->assertReference($request->reference);
        try {
            $bill = $this->createBill($request->toBillPayload($this->productId));
        } catch (VindiApiException $e) {
            throw $e->wasRefusedByApi()
                ? $e
                : new UnknownChargeResultException($request->reference, $e->getMessage());
        }
        if (!isset($bill['id'])) {
            throw new UnknownChargeResultException($request->reference, 'a Vindi não devolveu a fatura');
        }

        return StoredCardCharge::fromBill($bill);
    }

    /**
     * Devolve null só quando a Vindi confirma que não há fatura com a referência.
     *
     * @throws UnknownChargeResultException a consulta não foi conclusiva
     */
    public function findChargeByReference(string $reference): ?StoredCardCharge
    {
        $this->assertReference($reference);
        $bills = $this->fetchBillsByReference($reference);
        if (count($bills) > 1) {
            throw new UnknownChargeResultException($reference, 'há mais de uma fatura com a mesma referência');
        }

        return $bills === [] ? null : StoredCardCharge::fromBill($bills[0]);
    }

    /**
     * Uma cobrança recusada continua aberta e a Vindi tenta de novo sozinha até a fatura ser cancelada.
     */
    public function cancelCharge(string $billId): StoredCardCharge
    {
        $response = $this->requestJson('DELETE', 'bills/' . urlencode($billId), [], true);

        return StoredCardCharge::fromBill(['id' => $billId, ...(array) ($response['bill'] ?? [])]);
    }

    /**
     * Remove o cartão de forma definitiva. Se ele já não existe na Vindi, o objetivo está cumprido.
     */
    public function removeStoredCard(int $paymentProfileId): void
    {
        try {
            $this->requestJson('DELETE', "payment_profiles/{$paymentProfileId}?remove_permanently=true", [], true);
        } catch (VindiApiException $e) {
            if (!$e->isNotFound()) {
                throw $e;
            }
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function fetchBillsByReference(string $reference): array
    {
        try {
            $response = $this->requestJson('GET', 'bills?query=' . urlencode('code=' . $reference), [], true);
        } catch (VindiApiException $e) {
            throw new UnknownChargeResultException($reference, $e->getMessage());
        }
        if (!isset($response['bills'])) {
            throw new UnknownChargeResultException($reference, 'a Vindi não devolveu a lista de faturas');
        }
        $bills = array_values((array) $response['bills']);
        if ($this->hasBillFromOtherReference($bills, $reference)) {
            throw new UnknownChargeResultException($reference, 'a Vindi devolveu faturas de outra referência');
        }

        return $bills;
    }

    /**
     * @param array<int, array<string, mixed>> $bills
     */
    private function hasBillFromOtherReference(array $bills, string $reference): bool
    {
        foreach ($bills as $bill) {
            if ((string) ($bill['code'] ?? '') !== $reference) {
                return true;
            }
        }

        return false;
    }

    private function assertReference(string $reference): void
    {
        if (preg_match(self::VALID_REFERENCE, $reference) !== 1) {
            throw new InvalidArgumentException('A referência da cobrança só aceita letras, números, - e _');
        }
    }
}
