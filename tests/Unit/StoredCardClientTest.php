<?php

declare(strict_types=1);

namespace VindiSdk\Tests\Unit;

use DomainException;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Throwable;
use VindiSdk\BillAffiliate;
use VindiSdk\Customer;
use VindiSdk\Environment;
use VindiSdk\Exception\UnknownChargeResultException;
use VindiSdk\Exception\VindiApiException;
use VindiSdk\Store;
use VindiSdk\StoredCard\StoredCardChargeRequest;
use VindiSdk\StoredCard\StoredCardChargeStatus;
use VindiSdk\StoredCard\StoredCardClient;

class StoredCardClientTest extends TestCase
{
    private const PRODUCT_ID = 363801;
    private const REFERENCE = '2212202610153012345';

    /** @var array<int, array{request: RequestInterface}> */
    private array $history = [];

    public function testStoreCardReturnsOnlyWhatCanBeShown(): void
    {
        $client = $this->clientReturning(
            $this->json(['customers' => []]),
            $this->json(['customer' => ['id' => 10]]),
            $this->json(['payment_profile' => $this->paymentProfile()], 201),
        );

        $storedCard = $client->storeCard($this->customer(), 'tok_123');

        $this->assertSame(77, $storedCard->paymentProfileId);
        $this->assertSame(10, $storedCard->customerId);
        $this->assertSame('visa', $storedCard->brand);
        $this->assertSame('9267', $storedCard->lastFourDigits);
        $this->assertSame('JOAO SILVA', $storedCard->holderName);
        $this->assertSame(1, $storedCard->expiration->month);
        $this->assertSame(2029, $storedCard->expiration->year);
        $this->assertSame(
            ['customer_id' => 10, 'gateway_token' => 'tok_123', 'payment_method_code' => 'credit_card'],
            $this->lastPayload()
        );
    }

    public function testStoreCardFailsWhenVindiDoesNotReturnTheProfile(): void
    {
        $client = $this->clientReturning(
            $this->json(['customers' => []]),
            $this->json(['customer' => ['id' => 10]]),
            $this->json([], 201),
        );

        $this->expectException(DomainException::class);

        $client->storeCard($this->customer(), 'tok_123');
    }

    public function testChargeSendsReferenceCustomerAndProfile(): void
    {
        $client = $this->clientReturning($this->json(['bill' => $this->paidBill()], 201));

        $client->chargeStoredCard($this->chargeRequest());

        $this->assertSame('POST', $this->lastRequest()->getMethod());
        $this->assertStringEndsWith('/bills', $this->lastRequest()->getUri()->getPath());
        $this->assertEquals(
            [
                'customer_id' => 10,
                'code' => self::REFERENCE,
                'payment_method_code' => 'credit_card',
                'payment_profile' => ['id' => 77],
                'bill_items' => [
                    ['product_id' => self::PRODUCT_ID, 'description' => 'Anuidade 2027', 'amount' => 150.5],
                ],
            ],
            $this->lastPayload()
        );
    }

    public function testChargeSendsInstallmentsSplitAndBrandIdentifiers(): void
    {
        $client = $this->clientReturning($this->json(['bill' => $this->paidBill()], 201));

        $client->chargeStoredCard(new StoredCardChargeRequest(
            customerId: 10,
            paymentProfileId: 77,
            amount: 300.0,
            reference: self::REFERENCE,
            description: 'Anuidade 2027',
            installments: 3,
            affiliates: [new BillAffiliate(2425, 50.0, 2)],
            brandTid: 'YTV0I6',
            transactionLinkId: 'KHI3FCRFQ9aVIR6LPbyGFT'
        ));

        $payload = $this->lastPayload();
        $this->assertSame(3, $payload['installments']);
        $this->assertEquals(
            [['affiliate_id' => 2425, 'amount' => 50.0, 'amount_type' => 2]],
            $payload['bill_affiliates']
        );
        $this->assertSame('YTV0I6', $payload['brand_tid']);
        $this->assertSame('KHI3FCRFQ9aVIR6LPbyGFT', $payload['transaction_link_id']);
    }

    public function testApprovedChargeBringsDataForSettlementAndNextCharges(): void
    {
        $client = $this->clientReturning($this->json(['bill' => $this->paidBill()], 201));

        $charge = $client->chargeStoredCard($this->chargeRequest());

        $this->assertSame(StoredCardChargeStatus::APPROVED, $charge->status);
        $this->assertSame('16019804', $charge->billId);
        $this->assertSame('19c7dd53', $charge->nsu);
        $this->assertSame('437213', $charge->authorizationCode);
        $this->assertSame('YTV0I6', $charge->brandTid);
        $this->assertSame('KHI3FCRFQ9aVIR6LPbyGFT', $charge->transactionLinkId);
        $this->assertNull($charge->nextAttemptAt);
    }

    public function testGetnetTransactionLinkIdentifierIsRead(): void
    {
        $bill = $this->paidBill();
        $bill['charges'][0]['last_transaction']['gateway_response_fields'] = [
            'transaction_link_identifier' => '22NkhB1MvzTN',
        ];
        $client = $this->clientReturning($this->json(['bill' => $bill], 201));

        $charge = $client->chargeStoredCard($this->chargeRequest());

        $this->assertSame('22NkhB1MvzTN', $charge->transactionLinkId);
        $this->assertNull($charge->brandTid);
    }

    public function testRejectedChargeTellsReasonAndNextAutomaticAttempt(): void
    {
        $client = $this->clientReturning($this->json(['bill' => $this->rejectedBill()], 201));

        $charge = $client->chargeStoredCard($this->chargeRequest());

        $this->assertSame(StoredCardChargeStatus::REJECTED, $charge->status);
        $this->assertSame('51', $charge->responseCode);
        $this->assertSame('Saldo insuficiente', $charge->message);
        $this->assertSame('2026-12-25T00:00:00.000-03:00', $charge->nextAttemptAt);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unfinishedTransactions(): array
    {
        return [
            'processando' => ['processing'],
            'sem resposta da operadora' => ['timeout'],
            'falha na operadora' => ['failure'],
            'antifraude' => ['fraud_review'],
        ];
    }

    #[DataProvider('unfinishedTransactions')]
    public function testUnfinishedTransactionIsPendingAndNotRejected(string $transactionStatus): void
    {
        $bill = $this->rejectedBill();
        $bill['charges'][0]['last_transaction']['status'] = $transactionStatus;
        $client = $this->clientReturning($this->json(['bill' => $bill], 201));

        $charge = $client->chargeStoredCard($this->chargeRequest());

        $this->assertSame(StoredCardChargeStatus::PENDING, $charge->status);
    }

    /**
     * @return array<string, array{Response|Throwable}>
     */
    public static function answersWithoutResult(): array
    {
        return [
            'timeout' => [new ConnectException('cURL error 28: timed out', new Request('POST', 'bills'))],
            'erro 500' => [new Response(500, [], 'Internal Server Error')],
            'erro 502' => [new Response(502, [], '<html>Bad Gateway</html>')],
            'corpo vazio' => [new Response(201, [], '')],
        ];
    }

    #[DataProvider('answersWithoutResult')]
    public function testChargeWithoutAnswerIsUnknownAndNeverRejected(Response|Throwable $answer): void
    {
        $client = $this->clientReturning($answer);

        try {
            $client->chargeStoredCard($this->chargeRequest());
            $this->fail('A cobrança sem resposta precisa ser sinalizada');
        } catch (UnknownChargeResultException $e) {
            $this->assertSame(self::REFERENCE, $e->reference);
        }
    }

    public function testInvalidRequestIsNotTreatedAsUnknown(): void
    {
        $client = $this->clientReturning(
            $this->json(['errors' => [['id' => 'invalid_parameter', 'message' => 'não é válido']]], 422)
        );

        try {
            $client->chargeStoredCard($this->chargeRequest());
            $this->fail('O erro de validação precisa chegar a quem chamou');
        } catch (VindiApiException $e) {
            $this->assertSame(422, $e->statusCode);
            $this->assertStringContainsString('invalid_parameter', $e->getMessage());
        }
    }

    public function testApiErrorDoesNotCarryTheRequestWithCardData(): void
    {
        $client = $this->clientReturning($this->json(['errors' => []], 422));

        try {
            $client->chargeStoredCard($this->chargeRequest());
            $this->fail('O erro de validação precisa chegar a quem chamou');
        } catch (VindiApiException $e) {
            $this->assertNull($e->getPrevious());
        }
    }

    public function testFindsChargeByOurReference(): void
    {
        $client = $this->clientReturning($this->json(['bills' => [$this->paidBill()]]));

        $charge = $client->findChargeByReference(self::REFERENCE);

        $this->assertSame(StoredCardChargeStatus::APPROVED, $charge?->status);
        $this->assertSame('query=' . urlencode('code=' . self::REFERENCE), $this->lastRequest()->getUri()->getQuery());
    }

    public function testReturnsNullWhenVindiHasNoChargeWithTheReference(): void
    {
        $client = $this->clientReturning($this->json(['bills' => []]));

        $this->assertNull($client->findChargeByReference(self::REFERENCE));
    }

    /**
     * @return array<string, array{Response|Throwable}>
     */
    public static function inconclusiveSearches(): array
    {
        $bill = ['id' => 1, 'status' => 'paid', 'code' => self::REFERENCE];
        $otherBill = ['id' => 9, 'status' => 'paid', 'code' => '1'];

        return [
            'timeout' => [new ConnectException('cURL error 28: timed out', new Request('GET', 'bills'))],
            'resposta sem a lista' => [new Response(200, [], '{}')],
            'filtro ignorado' => [new Response(200, [], (string) json_encode(['bills' => [$otherBill]]))],
            'duas faturas' => [new Response(200, [], (string) json_encode(['bills' => [$bill, $bill]]))],
        ];
    }

    #[DataProvider('inconclusiveSearches')]
    public function testInconclusiveSearchNeverSaysTheChargeDoesNotExist(Response|Throwable $answer): void
    {
        $client = $this->clientReturning($answer);

        $this->expectException(UnknownChargeResultException::class);

        $client->findChargeByReference(self::REFERENCE);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidReferences(): array
    {
        return [
            'vazia' => [''],
            'com espaço' => ['123 456'],
            'com filtro injetado' => ['1 OR status=paid'],
        ];
    }

    #[DataProvider('invalidReferences')]
    public function testRefusesReferenceThatWouldChangeTheSearch(string $reference): void
    {
        $client = $this->clientReturning();

        $this->expectException(InvalidArgumentException::class);

        $client->findChargeByReference($reference);
    }

    public function testRefusesToChargeWithoutReference(): void
    {
        $client = $this->clientReturning();

        $this->expectException(InvalidArgumentException::class);

        $client->chargeStoredCard(new StoredCardChargeRequest(
            customerId: 10,
            paymentProfileId: 77,
            amount: 150.5,
            reference: '',
            description: 'Anuidade 2027'
        ));
    }

    public function testCancelChargeStopsAutomaticAttempts(): void
    {
        $client = $this->clientReturning($this->json(['bill' => ['id' => 16019804, 'status' => 'canceled']]));

        $charge = $client->cancelCharge('16019804');

        $this->assertSame(StoredCardChargeStatus::CANCELLED, $charge->status);
        $this->assertSame('DELETE', $this->lastRequest()->getMethod());
        $this->assertStringEndsWith('/bills/16019804', $this->lastRequest()->getUri()->getPath());
    }

    public function testRemoveStoredCardDeletesPermanently(): void
    {
        $client = $this->clientReturning($this->json(['payment_profile' => ['id' => 77, 'status' => 'deleted']]));

        $client->removeStoredCard(77);

        $this->assertSame('DELETE', $this->lastRequest()->getMethod());
        $this->assertStringEndsWith('/payment_profiles/77', $this->lastRequest()->getUri()->getPath());
        $this->assertSame('remove_permanently=true', $this->lastRequest()->getUri()->getQuery());
    }

    public function testRemoveStoredCardAcceptsCardAlreadyRemoved(): void
    {
        $client = $this->clientReturning($this->json(['errors' => [['id' => 'not_found']]], 404));

        $client->removeStoredCard(77);

        $this->assertCount(1, $this->history);
    }

    public function testRemoveStoredCardReportsFailure(): void
    {
        $client = $this->clientReturning(new Response(500, [], 'Internal Server Error'));

        $this->expectException(VindiApiException::class);

        $client->removeStoredCard(77);
    }

    private function clientReturning(Response|Throwable ...$answers): StoredCardClient
    {
        $stack = HandlerStack::create(new MockHandler(array_values($answers)));
        $stack->push(Middleware::history($this->history));
        $environment = Environment::sandbox();
        $httpClient = new Client(['handler' => $stack, 'base_uri' => $environment->getApiUrl()]);

        return new StoredCardClient(new Store('pub', 'priv', $environment), self::PRODUCT_ID, $httpClient);
    }

    /**
     * @param array<string, mixed> $body
     */
    private function json(array $body, int $status = 200): Response
    {
        return new Response($status, [], (string) json_encode($body));
    }

    private function lastRequest(): RequestInterface
    {
        return $this->history[array_key_last($this->history)]['request'];
    }

    /**
     * @return array<string, mixed>
     */
    private function lastPayload(): array
    {
        return (array) json_decode((string) $this->lastRequest()->getBody(), true);
    }

    private function customer(): Customer
    {
        return new Customer(id: '321', name: 'João Silva', email: 'joao@example.com', document: '12345678900');
    }

    private function chargeRequest(): StoredCardChargeRequest
    {
        return new StoredCardChargeRequest(
            customerId: 10,
            paymentProfileId: 77,
            amount: 150.5,
            reference: self::REFERENCE,
            description: 'Anuidade 2027'
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function paymentProfile(): array
    {
        return [
            'id' => 77,
            'status' => 'active',
            'holder_name' => 'JOAO SILVA',
            'card_expiration' => '2029-01-31T23:59:59.000-03:00',
            'card_number_first_six' => '453213',
            'card_number_last_four' => '9267',
            'payment_company' => ['id' => 13, 'name' => 'Visa', 'code' => 'visa'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function paidBill(): array
    {
        return [
            'id' => 16019804,
            'code' => self::REFERENCE,
            'amount' => '150.5',
            'installments' => 1,
            'status' => 'paid',
            'charges' => [[
                'id' => 15391540,
                'status' => 'paid',
                'next_attempt' => null,
                'last_transaction' => [
                    'status' => 'success',
                    'gateway_message' => 'Transacao capturada com sucesso',
                    'gateway_response_code' => null,
                    'gateway_authorization' => '437213',
                    'gateway_transaction_id' => '19c7dd53',
                    'gateway_response_fields' => [
                        'brand_tid' => 'YTV0I6',
                        'transaction_link_id' => 'KHI3FCRFQ9aVIR6LPbyGFT',
                    ],
                ],
            ]],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function rejectedBill(): array
    {
        return [
            'id' => 16019804,
            'code' => self::REFERENCE,
            'amount' => '150.5',
            'installments' => 1,
            'status' => 'pending',
            'charges' => [[
                'id' => 15391540,
                'status' => 'pending',
                'next_attempt' => '2026-12-25T00:00:00.000-03:00',
                'last_transaction' => [
                    'status' => 'rejected',
                    'gateway_message' => 'Saldo insuficiente',
                    'gateway_response_code' => '51',
                    'gateway_authorization' => '',
                    'gateway_transaction_id' => 'abb5887c',
                    'gateway_response_fields' => ['nsu' => '99AC96CF'],
                ],
            ]],
        ];
    }
}
