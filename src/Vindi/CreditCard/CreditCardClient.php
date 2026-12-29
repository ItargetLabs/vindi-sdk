<?php

declare(strict_types=1);

namespace VindiSdk\CreditCard;

use Exception;
use GuzzleHttp\Client;
use VindiSdk\PaymentStatus;
use VindiSdk\VindiBaseClient;

class CreditCardClient extends VindiBaseClient
{
    public function __construct(\VindiSdk\Store $store, private int $productId, ?Client $httpClient = null)
    {
        parent::__construct($store, $httpClient);
    }

    public function processPayment(#[\SensitiveParameter] CreditCardRequest $request): CreditCardResponse
    {
        return $this->processCreditCardPayment($request);
    }

    public function processCreditCardPayment(
        #[\SensitiveParameter]
        CreditCardRequest $request
    ): CreditCardResponse {
        try {
            $customerId = $this->insureCustomer($request->customer);
            $expiration = sprintf('%s/%s', $request->creditCard->expirationMonth, $request->creditCard->expirationYear);
            $brandCode = $this->mapBrandToVindiCode((string) ($request->creditCard->toArray()['brand'] ?? ''));
            $existingProfile = $this->findExistingPaymentProfile(
                $customerId,
                $request->creditCard->number,
                $expiration,
                $brandCode
            );

            $profile = $existingProfile && isset($existingProfile['id']) ? $existingProfile : null;
            if (!$profile) {
                $token = $this->tokenizeCard([
                    'holder_name' => $request->creditCard->holderName,
                    'card_expiration' => $expiration,
                    'card_number' => $request->creditCard->number,
                    'card_cvv' => $request->creditCard->securityCode,
                    'payment_method_code' => 'credit_card',
                    'payment_company_code' => $brandCode,
                ]);
                $profile = $this->createPaymentProfile([
                    'customer_id' => $customerId,
                    'gateway_token' => $token,
                    'payment_method_code' => 'credit_card',
                ]);
            }

            $billPayload = [
                'customer_id' => $customerId,
                'payment_method_code' => 'credit_card',
                'payment_profile' => [
                    'id' => $profile['id']
                ],
                'bill_items' => [
                    [
                        'product_id' => $this->productId,
                        'description' => $request->description ?? 'Pagamento',
                        'amount' => (float) $request->amount,
                    ],
                ],
            ];
            if ($request->installments && $request->installments > 1) {
                $billPayload['installments'] = $request->installments;
            }
            if (!empty($request->affiliates)) {
                $billPayload['bill_affiliates'] = array_map(
                    static fn(\VindiSdk\BillAffiliate $a) => $a->toArray(),
                    $request->affiliates
                );
            }
            $bill = $this->createBill($billPayload);
            if (!isset($bill['status'])) {
                throw new \DomainException('Falha na criação da fatura');
            }
            $status = $this->mapVindiStatus((string) $bill['status']);
            $installmentAmount = $request->installments && $request->installments > 1
                ? $request->amount / $request->installments
                : null;

            return new CreditCardResponse(
                tid: (string) $bill['id'],
                status: $status,
                amount: $request->amount,
                currency: $request->currency,
                nsu: null,
                installments: $request->installments && $request->installments > 1 ? $request->installments : null,
                installmentAmount: $installmentAmount,
                authorizationCode: null,
                gatewayResponse: $bill
            );
        } catch (Exception $e) {
            throw $e;
        }
    }

    public function processInstallmentPayment(
        #[\SensitiveParameter]
        CreditCardRequest $request,
        int $installments
    ): CreditCardResponse {
        $modified = new CreditCardRequest(
            amount: $request->amount,
            currency: $request->currency,
            customer: $request->customer,
            creditCard: $request->creditCard,
            installments: $installments,
            description: $request->description,
            metadata: $request->metadata,
            affiliates: $request->affiliates
        );
        return $this->processCreditCardPayment($modified);
    }

    public function tokenizeCard(#[\SensitiveParameter] array $cardData): string
    {
        $result = $this->postPublicPaymentProfiles($cardData);
        $token = isset($result['payment_profile']['gateway_token'])
            ? trim((string) $result['payment_profile']['gateway_token'])
            : '';
        if (empty($token)) {
            throw new Exception('Falha na tokenização do cartão');
        }
        return $token;
    }

    public function processTokenPayment(
        string $token,
        float $amount,
        ?int $installments = null,
        array $affiliates = [],
        ?string $description = 'Pagamento'
    ): CreditCardResponse {
        try {
            $profile = $this->createPaymentProfile([
                'gateway_token' => $token,
                'payment_method_code' => 'credit_card',
            ]);
            $billPayload = [
                'payment_method_code' => 'credit_card',
                'payment_profile' => ['id' => $profile['id'] ?? null],
                'bill_items' => [
                    [
                        'description' => $description ?? 'Pagamento',
                        'amount' => (float) $amount,
                    ],
                ],
            ];
            if ($installments && $installments > 1) {
                $billPayload['installments'] = $installments;
            }
            if (!empty($affiliates)) {
                $billPayload['bill_affiliates'] = array_map(
                    static fn(\VindiSdk\BillAffiliate $a) => $a->toArray(),
                    $affiliates
                );
            }
            $bill = $this->createBill($billPayload);
            return new CreditCardResponse(
                tid: (string) ($bill['id'] ?? uniqid()),
                status: $this->mapVindiStatus((string) ($bill['status'] ?? 'pending')),
                amount: $amount,
                currency: 'BRL',
                installments: $installments && $installments > 1 ? $installments : null,
                installmentAmount: $installments && $installments > 1 ? ($amount / $installments) : null,
                gatewayResponse: $bill
            );
        } catch (Exception $e) {
            return new CreditCardResponse(
                tid: 'failed_' . uniqid(),
                status: PaymentStatus::FAILED,
                amount: $amount,
                currency: 'BRL',
                errorMessage: $e->getMessage()
            );
        }
    }

    public function mapBrandToVindiCode(string $brand): string
    {
        $normalized = strtolower($brand);
        if ($normalized === 'master') {
            return 'mastercard';
        }
        return $normalized;
    }

    private function createPaymentProfile(array $payload): array
    {
        $return = $this->postPaymentProfiles($payload);
        return $return['payment_profile'] ?? [];
    }
}
