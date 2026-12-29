<?php

declare(strict_types=1);

namespace VindiSdk;

use VindiSdk\Customer\CallbackVindiCustomerGateway;
use VindiSdk\Customer\VindiCustomerGateway;
use VindiSdk\Customer\VindiCustomerPhoneNormalizer;
use VindiSdk\Customer\VindiCustomerPhoneSlotSynchronizer;
use VindiSdk\Exception\VindiApiException;
use DateTime;
use DomainException;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\RequestException;

class VindiBaseClient
{
    private Client $httpClient;
    private Store $store;
    private ?VindiCustomerGateway $cachedCustomerGateway = null;
    private ?VindiCustomerPhoneSlotSynchronizer $cachedPhoneSlotSynchronizer = null;

    public function __construct(Store $store, ?Client $httpClient = null)
    {
        $this->store = $store;
        $this->httpClient = $httpClient ?? new Client([
            'base_uri' => $this->store->getEnvironment()->getApiUrl(),
            'timeout' => 30,
        ]);
    }

    protected function requestJson(
        string $method,
        string $path,
        #[\SensitiveParameter]
        array $payload,
        bool $usePrivate
    ): array {
        try {
            $key = $usePrivate ? $this->store->getPrivateKey() : $this->store->getPublicKey();
            $auth = 'Basic ' . base64_encode($key . ':');
            $options = [
                'headers' => [
                    'Authorization' => $auth,
                    'Accept' => 'application/json',
                    'Content-Type' => 'application/json',
                ],
            ];
            if (in_array($method, ['POST', 'PUT', 'PATCH'], true)) {
                $options['json'] = $payload;
            }
            $response = $this->httpClient->request($method, $path, $options);
            $contents = (string) $response->getBody();
            $decoded = json_decode($contents, true);
            return is_array($decoded) ? $decoded : [];
        } catch (RequestException $e) {
            $statusCode = $e->getResponse()?->getStatusCode();
            $responseBody = $e->getResponse()?->getBody()?->getContents();
            if (!empty($responseBody)) {
                throw new VindiApiException(
                    $e->getMessage() . ' | response: ' . $responseBody,
                    $statusCode,
                    self::refusedParameters($responseBody)
                );
            }
            throw new VindiApiException($e->getMessage(), $statusCode);
        } catch (GuzzleException $e) {
            throw new VindiApiException($e->getMessage());
        }
    }

    /**
     * @return list<string>
     */
    private static function refusedParameters(string $responseBody): array
    {
        $errors = ((array) json_decode($responseBody, true))['errors'] ?? [];

        return array_map('strval', array_column((array) $errors, 'parameter'));
    }

    public function getBill(string $id): array
    {
        $response = $this->requestJson('GET', 'bills/' . urlencode($id), [], true);
        return (array) ($response['bill'] ?? []);
    }

    public static function parseSettlementWebhook(array $payload): array
    {
        $event = (array) ($payload['event'] ?? []);
        $bill = (array) (($event['data']['bill'] ?? []) ?: []);
        $charges = (array) ($bill['charges'] ?? []);
        $charge = (array) ($charges[0] ?? []);
        $lastTransaction = (array) ($charge['last_transaction'] ?? []);

        $paidAt = (string) ($charge['paid_at'] ?? ($event['created_at'] ?? date('Y-m-d')));
        $occAt = (string) (
            $charge['created_at'] ?? ($bill['created_at'] ?? $event['created_at'] ?? date('Y-m-d'))
        );
        $lowDate = new DateTime(current(explode('T', $paidAt)));
        $occurrenceDate = new DateTime(current(explode('T', $occAt)));

        $paymentMethodRaw = (string) ($charge['payment_method']['code'] ?? '');
        $statusRaw = (string) ($charge['status'] ?? ($bill['status'] ?? ''));
        $normalizedStatus = self::normalizeStatus($statusRaw);
        $normalizedMethod = self::normalizePaymentMethod($paymentMethodRaw);

        $tokenTransaction = (string) ($lastTransaction['payment_profile']['gateway_token'] ?? '');
        $authorizationCode = (string) ($lastTransaction['gateway_authorization'] ?? '');
        $nsu = (string) ($lastTransaction['gateway_transaction_id'] ?? '');
        $installments = (int) (
            ($charge['installments'] ?? ($bill['installments'] ?? 1))
        );
        $gwTxId = (string) ($lastTransaction['gateway_response_fields']['transaction_id'] ?? '');

        return [
            'tid' => (string) ($bill['id'] ?? ''),
            'transactionId' => $gwTxId,
            'tokenTransaction' => $tokenTransaction,
            'paymentMethodCode' => $normalizedMethod,
            'statusCode' => $normalizedStatus,
            'lowDate' => $lowDate,
            'occurrenceDate' => $occurrenceDate,
            'authorizationCode' => $authorizationCode,
            'nsu' => $nsu,
            'installments' => $installments,
            'rawPayload' => $payload,
        ];
    }

    private static function normalizePaymentMethod(string $code): string
    {
        $normalized = strtolower(trim($code));
        return match ($normalized) {
            'boleto' => 'bank_slip',
            default => $normalized
        };
    }

    private static function normalizeStatus(string $status): string
    {
        $normalized = strtolower(trim($status));
        return match ($normalized) {
            'paid' => PaymentStatus::APPROVED->value,
            'pending', 'open' => PaymentStatus::PENDING->value,
            'canceled', 'cancelled' => PaymentStatus::CANCELLED->value,
            default => PaymentStatus::PENDING->value
        };
    }

    /**
     * @throws VindiApiException
     * @throws DomainException a busca não foi confiável e nenhum cadastro foi alterado
     */
    public function insureCustomer(Customer $customer): int
    {
        $found = $this->findCustomerByCode($customer->id);
        if ($found === null) {
            return $this->createCustomer($customer);
        }
        $id = (int) $found['id'];
        $vindiCustomer = $this->fetchCustomer($id);
        $parsed = VindiCustomerPhoneNormalizer::parse($customer->phone);
        if ($parsed !== null) {
            $vindiCustomer = $this->phoneSlotSynchronizer()->ensureSlots($id, $parsed, $vindiCustomer);
        }
        $this->requestJson('PUT', 'customers/' . $id, $this->buildCustomerPayload($customer, $vindiCustomer), true);

        return $id;
    }

    /**
     * Com o código repetido, prefere o cliente ativo: o arquivado pode não aceitar cobrança nem cartão.
     *
     * @return array<string, mixed>|null
     * @throws VindiApiException
     */
    protected function findCustomerByCode(string $code): ?array
    {
        $customers = $this->searchByCode('customers', $code);
        $active = array_filter(
            $customers,
            static fn (array $customer): bool => ($customer['status'] ?? '') === 'active'
        );

        return [...$active, ...$customers][0] ?? null;
    }

    /**
     * @throws VindiApiException
     */
    protected function createCustomer(Customer $customer): int
    {
        $response = $this->requestJson('POST', 'customers', $this->buildCustomerPayload($customer), true);
        $id = (int) ($response['customer']['id'] ?? 0);
        if ($id <= 0) {
            throw new DomainException('Customer ID not found in Vindi response');
        }

        return $id;
    }

    /**
     * Só aceita registro com o código idêntico, para nunca usar o cadastro ou a fatura de outra pessoa.
     *
     * @return list<array<string, mixed>>
     * @throws VindiApiException
     */
    protected function searchByCode(string $resource, string $code): array
    {
        SearchableCode::assertValid($code);
        $rows = $this->search($resource, 'code=' . $code);
        foreach ($rows as $row) {
            if ((string) ($row['code'] ?? '') !== $code) {
                throw new DomainException("A Vindi devolveu {$resource} com outro código");
            }
        }

        return $rows;
    }

    /**
     * Sem a lista na resposta não dá para dizer que nada foi encontrado, por isso é erro e não lista vazia.
     *
     * @return list<array<string, mixed>>
     * @throws VindiApiException
     */
    protected function search(string $resource, string $query, string $sort = ''): array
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

    private function customerGateway(): VindiCustomerGateway
    {
        return $this->cachedCustomerGateway ??= new CallbackVindiCustomerGateway(
            fn (string $m, string $p, array $pl, bool $pr): array => $this->requestJson($m, $p, $pl, $pr)
        );
    }

    private function phoneSlotSynchronizer(): VindiCustomerPhoneSlotSynchronizer
    {
        return $this->cachedPhoneSlotSynchronizer ??= new VindiCustomerPhoneSlotSynchronizer(
            $this->customerGateway()
        );
    }

    private function fetchCustomer(int $id): array
    {
        return $this->customerGateway()->fetchById($id);
    }

    protected function buildCustomerPayload(Customer $customer, ?array $existingVindiCustomer = null): array
    {
        $document = $customer->document ? preg_replace('/\D/', '', $customer->document) : null;
        $parsed = VindiCustomerPhoneNormalizer::parse($customer->phone);
        $payload = [
            'name' => $customer->name,
            'email' => $customer->email,
            'code' => (string) $customer->id,
            'status' => 'active',
            'registry_code' => $document,
        ];

        if ($customer->address) {
            $payload['address'] = [
                'street' => $customer->address->street,
                'number' => $customer->address->number,
                'additional_details' => $customer->address->complement ?? '',
                'zipcode' => preg_replace('/\D/', '', $customer->address->zipCode),
                'neighborhood' => $customer->address->neighborhood,
                'city' => $customer->address->city,
                'state' => strtoupper($customer->address->state),
                'country' => 'BR',
            ];
        }

        if ($existingVindiCustomer !== null) {
            if ($parsed !== null) {
                $payload['phones'] = VindiCustomerPhoneNormalizer::buildPutPhonesPayload(
                    $existingVindiCustomer,
                    $parsed
                );
            }
        } elseif ($parsed !== null) {
            $payload['phones'] = [
                VindiCustomerPhoneNormalizer::writeBody($parsed['type'], $parsed['number']),
            ];
        }

        return array_filter($payload, static fn($value) => $value !== null && $value !== '');
    }

    public function createBill(array $payload): array
    {
        return (array) ($this->requestJson('POST', 'bills', $payload, true)['bill'] ?? []);
    }

    public function postPaymentProfiles(#[\SensitiveParameter] array $payload): array
    {
        return $this->requestJson('POST', 'payment_profiles', $payload, true);
    }

    public function postPublicPaymentProfiles(#[\SensitiveParameter] array $payload): array
    {
        return $this->requestJson('POST', 'public/payment_profiles', $payload, false);
    }

    protected static function activeCreditCardsQuery(int $customerId): string
    {
        return "customer_id={$customerId} status=active type=PaymentProfile::CreditCard";
    }

    /**
     * Só cartões de crédito ativos. Descarta cartão de outro cliente em vez de lançar erro: sem cartão para
     * reaproveitar, o checkout cadastra o que a pessoa digitou e o pagamento continua.
     *
     * @return list<array<string, mixed>>
     * @throws VindiApiException
     */
    public function getPaymentProfilesByCustomer(int $customerId): array
    {
        $response = $this->requestJson(
            'GET',
            'payment_profiles?query=' . urlencode(self::activeCreditCardsQuery($customerId)),
            [],
            true
        );

        return array_values(array_filter(
            (array) ($response['payment_profiles'] ?? []),
            static fn (array $profile): bool => (int) ($profile['customer']['id'] ?? 0) === $customerId
        ));
    }

    public function findExistingPaymentProfile(
        int $customerId,
        #[\SensitiveParameter]
        string $cardNumber,
        string $expiration,
        string $brand
    ): ?array {
        $profiles = $this->getPaymentProfilesByCustomer($customerId);
        $digits = preg_replace('/\D/', '', $cardNumber);
        $lastFour = $digits ? substr($digits, -4) : '';
        foreach ($profiles as $profile) {
            if ($this->matchesProfile((array) $profile, $lastFour, $expiration, $brand)) {
                return (array) $profile;
            }
        }
        return null;
    }

    protected function matchesProfile(
        array $profile,
        string $lastFour,
        string $expiration,
        string $brand
    ): bool {
        $profileLastFour = (string) (
            $profile['card_last_four']
            ?? $profile['card_number_last_four']
            ?? $profile['last_four_digits']
            ?? ''
        );
        if ($lastFour && $profileLastFour && $lastFour !== $profileLastFour) {
            return false;
        }
        $profileExpiration = (string) ($profile['card_expiration'] ?? '');
        if ($profileExpiration && $profileExpiration !== $expiration) {
            return false;
        }
        $profileBrand = (string) ($profile['payment_company_code'] ?? ($profile['brand'] ?? ''));
        if ($profileBrand && strtolower($profileBrand) !== strtolower($brand)) {
            return false;
        }
        return true;
    }

    public function mapVindiStatus(string $status): PaymentStatus
    {
        $normalized = strtolower($status);
        return match ($normalized) {
            'paid' => PaymentStatus::APPROVED,
            'pending', 'open' => PaymentStatus::PENDING,
            'canceled', 'cancelled' => PaymentStatus::CANCELLED,
            default => PaymentStatus::PENDING
        };
    }

    /**
     * Falha na consulta sobe como exceção: não saber o status da fatura é diferente de pagamento recusado.
     *
     * @throws VindiApiException
     * @throws DomainException a Vindi respondeu sem o status da fatura
     */
    public function checkPaymentStatus(string $transactionId): PaymentStatus
    {
        $status = (string) ($this->getBill($transactionId)['status'] ?? '');
        if ($status === '') {
            throw new DomainException('A Vindi não devolveu o status da fatura');
        }

        return $this->mapVindiStatus($status);
    }
}
