<?php

declare(strict_types=1);

namespace VindiSdk\StoredCard;

use DomainException;
use GuzzleHttp\Client;
use VindiSdk\Customer;
use VindiSdk\Exception\UnknownChargeResultException;
use VindiSdk\Exception\UnknownStoredCardResultException;
use VindiSdk\Exception\VindiApiException;
use VindiSdk\SearchableCode;
use VindiSdk\Store;

final class StoredCardClient
{
    private readonly StoredCardApi $api;

    public function __construct(Store $store, private readonly int $productId, ?Client $httpClient = null)
    {
        $this->api = new StoredCardApi($store, $httpClient);
    }

    /**
     * Cliente já cadastrado na Vindi é usado como está; os dados dele não são alterados.
     *
     * @param string $gatewayToken token de uso único, criado com a chave pública e válido por poucos minutos
     * @throws VindiApiException a Vindi não aceitou a requisição e nada foi guardado
     * @throws UnknownStoredCardResultException não dá para saber se guardou; confira com findStoredCards
     * @throws DomainException a busca do cliente não foi confiável e nada foi guardado
     */
    public function storeCard(Customer $customer, #[\SensitiveParameter] string $gatewayToken): StoredCard
    {
        $customerId = $this->api->findCustomerId($customer->id) ?? $this->api->createCustomer($customer);
        try {
            $profile = $this->api->createPaymentProfile($customerId, $gatewayToken);
        } catch (VindiApiException $e) {
            throw $e->wasRefusedByApi() ? $e : new UnknownStoredCardResultException($customerId, $e->getMessage());
        }
        if (!isset($profile['id'])) {
            throw new UnknownStoredCardResultException($customerId, 'a Vindi não devolveu o cartão');
        }

        return StoredCard::fromPaymentProfile($customerId, $profile);
    }

    /**
     * Os 25 cartões de crédito ativos mais recentes do cliente, inclusive os que o checkout comum guardou.
     *
     * @return list<StoredCard>
     * @throws VindiApiException
     * @throws DomainException a Vindi devolveu cartão de outro cliente ou uma resposta incompleta
     */
    public function findStoredCards(int $customerId): array
    {
        $storedCards = [];
        foreach ($this->api->findActiveCreditCards($customerId) as $profile) {
            if ((int) ($profile['customer']['id'] ?? 0) !== $customerId) {
                throw new DomainException('A Vindi devolveu cartão de outro cliente');
            }
            $storedCards[] = StoredCard::fromPaymentProfile($customerId, $profile);
        }

        return $storedCards;
    }

    /**
     * @throws VindiApiException a Vindi não aceitou a requisição e nada foi cobrado
     * @throws UnknownChargeResultException não dá para saber se cobrou; consulte com findChargeByReference
     */
    public function chargeStoredCard(StoredCardChargeRequest $request): StoredCardCharge
    {
        SearchableCode::assertValid($request->reference);
        try {
            $bill = $this->api->createBill($request->toBillPayload($this->productId));
        } catch (VindiApiException $e) {
            throw $e->wasRefusedByApi() && !$e->refusedParameter('code')
                ? $e
                : new UnknownChargeResultException($request->reference, $e->getMessage());
        }
        if (!isset($bill['id'])) {
            throw new UnknownChargeResultException($request->reference, 'a Vindi não devolveu a fatura');
        }

        return StoredCardCharge::fromBill($bill);
    }

    /**
     * Devolve null só quando a Vindi confirma que não há fatura com a referência. Logo depois de um timeout, null
     * ainda não prova que não cobrou: a fatura pode estar sendo criada. Espere e consulte de novo.
     *
     * @throws UnknownChargeResultException a consulta não foi conclusiva
     */
    public function findChargeByReference(string $reference): ?StoredCardCharge
    {
        try {
            $bills = $this->api->findBillsByCode($reference);
        } catch (VindiApiException | DomainException $e) {
            throw new UnknownChargeResultException($reference, $e->getMessage());
        }
        if (count($bills) > 1) {
            throw new UnknownChargeResultException($reference, 'há mais de uma fatura com a mesma referência');
        }

        return $bills === [] ? null : StoredCardCharge::fromBill($bills[0]);
    }

    /**
     * Uma cobrança recusada continua aberta e a Vindi tenta de novo sozinha até a fatura ser cancelada.
     * Confira o status devolvido: só CANCELLED libera uma nova tentativa, porque a Vindi pode ter cobrado antes.
     *
     * @throws VindiApiException não dá para dizer que cancelou; consulte com findChargeByReference
     */
    public function cancelCharge(string $billId): StoredCardCharge
    {
        return StoredCardCharge::fromBill(['id' => $billId, ...$this->api->cancelBill($billId)]);
    }

    /**
     * Remove o cartão de forma definitiva. Cópias criadas pelo checkout comum continuam na Vindi.
     *
     * @return bool false quando não há o que remover: a conta não tem esse cartão (404) ou ele já foi removido (a
     *              Vindi responde 422 no campo status)
     * @throws VindiApiException
     */
    public function removeStoredCard(int $paymentProfileId): bool
    {
        try {
            $this->api->deletePaymentProfile($paymentProfileId);
        } catch (VindiApiException $e) {
            return $e->isNotFound() || $e->refusedParameter('status') ? false : throw $e;
        }

        return true;
    }
}
