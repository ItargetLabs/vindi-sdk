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
use VindiSdk\Exception\UnknownStoredCardResultException;
use VindiSdk\Exception\VindiApiException;
use VindiSdk\Store;
use VindiSdk\StoredCard\StoredCard;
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
        $this->assertSame(1, $storedCard->expiration?->month);
        $this->assertSame(2029, $storedCard->expiration?->year);
        $this->assertSame(
            ['customer_id' => 10, 'gateway_token' => 'tok_123', 'payment_method_code' => 'credit_card'],
            $this->lastPayload()
        );
    }

    public function testStoreCardUsesTheRegisteredCustomerWithoutChangingIt(): void
    {
        $client = $this->clientReturning(
            $this->json(['customers' => [['id' => 10, 'code' => '321']]]),
            $this->json(['payment_profile' => $this->paymentProfile()], 201),
        );

        $storedCard = $client->storeCard($this->customer(), 'tok_123');

        $this->assertSame(10, $storedCard->customerId);
        $this->assertSame(['GET', 'POST'], $this->methods());
        $this->assertSame('query=' . urlencode('code=321'), $this->history[0]['request']->getUri()->getQuery());
    }

    public function testStoreCardPrefersTheActiveCustomerWhenTheCodeIsRepeated(): void
    {
        $client = $this->clientReturning(
            $this->json(['customers' => [
                ['id' => 9, 'code' => '321', 'status' => 'archived'],
                ['id' => 10, 'code' => '321', 'status' => 'active'],
            ]]),
            $this->json(['payment_profile' => $this->paymentProfile()], 201),
        );

        $this->assertSame(10, $client->storeCard($this->customer(), 'tok_123')->customerId);
        $this->assertSame(10, $this->lastPayload()['customer_id']);
    }

    /**
     * @return array<string, array{float, int}>
     */
    public static function invalidCharges(): array
    {
        return [
            'zero' => [0.0, 1],
            'negativo' => [-5.0, 1],
            'menos de um centavo' => [0.001, 1],
            'sem parcela' => [10.0, 0],
        ];
    }

    #[DataProvider('invalidCharges')]
    public function testInvalidChargeIsNeverSent(float $amount, int $installments): void
    {
        $this->expectException(DomainException::class);

        new StoredCardChargeRequest(
            customerId: 10,
            paymentProfileId: 77,
            amount: $amount,
            reference: '1',
            description: 'Compra',
            installments: $installments
        );
    }

    /**
     * @return array<string, array{Response}>
     */
    public static function customersThatAreNotThePerson(): array
    {
        return [
            'outro código' => [new Response(200, [], '{"customers":[{"id":99,"code":"3210"}]}')],
            'sem código' => [new Response(200, [], '{"customers":[{"id":99}]}')],
            'sem id' => [new Response(200, [], '{"customers":[{"code":"321"}]}')],
            'resposta sem a lista' => [new Response(200, [], '{}')],
        ];
    }

    #[DataProvider('customersThatAreNotThePerson')]
    public function testCardIsNeverStoredInAnotherCustomer(Response $answer): void
    {
        $client = $this->clientReturning($answer);

        try {
            $client->storeCard($this->customer(), 'tok_123');
            $this->fail('O cartão não pode ir para outro cliente');
        } catch (DomainException) {
            $this->assertSame(['GET'], $this->methods());
        }
    }

    public function testRefusesCustomerCodeThatWouldChangeTheSearch(): void
    {
        $client = $this->clientReturning();

        $this->expectException(InvalidArgumentException::class);

        $client->storeCard(new Customer(id: '1 OR status=active', name: 'João', email: 'joao@example.com'), 'tok_123');
    }

    public function testStoredCardWithUnknownExpirationKeepsTheId(): void
    {
        $client = $this->clientReturning(
            $this->json(['customers' => [['id' => 10, 'code' => '321']]]),
            $this->json(['payment_profile' => ['card_expiration' => 'jan/29'] + $this->paymentProfile()], 201),
        );

        $storedCard = $client->storeCard($this->customer(), 'tok_123');

        $this->assertSame(77, $storedCard->paymentProfileId);
        $this->assertNull($storedCard->expiration);
    }

    #[DataProvider('answersWithoutResult')]
    public function testStoreCardWithoutAnswerTellsWhichCustomerToCheck(Response|Throwable $answer): void
    {
        $client = $this->clientReturning($this->json(['customers' => [['id' => 10, 'code' => '321']]]), $answer);

        try {
            $client->storeCard($this->customer(), 'tok_123');
            $this->fail('O cartão pode ter sido guardado e isso precisa ser sinalizado');
        } catch (UnknownStoredCardResultException $e) {
            $this->assertSame(10, $e->customerId);
        }
    }

    public function testStoreCardRefusedByVindiIsNotTreatedAsUnknown(): void
    {
        $client = $this->clientReturning(
            $this->json(['customers' => [['id' => 10, 'code' => '321']]]),
            $this->error(422, 'gateway_token'),
        );

        $this->expectException(VindiApiException::class);

        $client->storeCard($this->customer(), 'tok_123');
    }

    public function testListsOnlyCardsThatCanBeChargedNewestFirst(): void
    {
        $client = $this->clientReturning($this->json([
            'payment_profiles' => [$this->paymentProfile(), ['id' => 76] + $this->paymentProfile()],
        ]));

        $storedCards = $client->findStoredCards(10);

        $this->assertSame(
            [77, 76],
            array_map(static fn (StoredCard $card): int => $card->paymentProfileId, $storedCards)
        );
        $this->assertSame('2026-12-22T16:30:00.000-03:00', $storedCards[0]->createdAt);
        $this->assertSame(
            'query=' . urlencode('customer_id=10 status=active type=PaymentProfile::CreditCard')
            . '&sort_by=created_at&sort_order=desc',
            $this->lastRequest()->getUri()->getQuery()
        );
    }

    /**
     * @return array<string, array{Response}>
     */
    public static function listsThatAreNotFromTheCustomer(): array
    {
        return [
            'outro cliente' => [new Response(200, [], '{"payment_profiles":[{"id":1,"customer":{"id":11}}]}')],
            'cartão sem id' => [new Response(200, [], '{"payment_profiles":[{"customer":{"id":10}}]}')],
            'resposta sem a lista' => [new Response(200, [], '{}')],
        ];
    }

    #[DataProvider('listsThatAreNotFromTheCustomer')]
    public function testNeverListsCardsOfAnotherCustomer(Response $answer): void
    {
        $client = $this->clientReturning($answer);

        $this->expectException(DomainException::class);

        $client->findStoredCards(10);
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
        $this->assertSame(self::REFERENCE, $charge->reference);
        $this->assertSame(150.5, $charge->amount);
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
            'erro 408' => [new Response(408, [], '')],
            'erro 409' => [new Response(409, [], '')],
        ];
    }

    public function testRepeatedReferenceIsUnknownBecauseThereIsAlreadyACharge(): void
    {
        $client = $this->clientReturning($this->error(422, 'code'));

        $this->expectException(UnknownChargeResultException::class);

        $client->chargeStoredCard($this->chargeRequest());
    }

    public function testTooManyRequestsCanBeRepeatedWithTheSameReference(): void
    {
        $client = $this->clientReturning(new Response(429, [], ''));

        try {
            $client->chargeStoredCard($this->chargeRequest());
            $this->fail('O limite de requisições precisa chegar a quem chamou');
        } catch (VindiApiException $e) {
            $this->assertTrue($e->wasRefusedByApi());
            $this->assertTrue($e->wasRateLimited());
        }
    }

    public function testAmountIsSentWithTwoDecimalPlaces(): void
    {
        $client = $this->clientReturning($this->json(['bill' => $this->paidBill()], 201));

        $client->chargeStoredCard($this->chargeRequest(amount: 0.1 + 0.2));

        $this->assertStringContainsString('"amount":0.3}', (string) $this->lastRequest()->getBody());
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
            $this->error(422, 'payment_profile')
        );

        try {
            $client->chargeStoredCard($this->chargeRequest());
            $this->fail('O erro de validação precisa chegar a quem chamou');
        } catch (VindiApiException $e) {
            $this->assertSame(422, $e->statusCode);
            $this->assertStringContainsString('invalid_parameter', $e->getMessage());
            $this->assertFalse($e->wasRateLimited());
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
            'fatura sem id' => [new Response(200, [], '{"bills":[{"code":"' . self::REFERENCE . '"}]}')],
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
            'com quebra de linha no fim' => ["123\n"],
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

    /**
     * @return array<string, array{string, StoredCardChargeStatus}>
     */
    public static function cancellationsThatDoNotReleaseANewAttempt(): array
    {
        return [
            'cobrada antes do cancelamento' => [
                '{"bill":{"id":16019804,"status":"paid"}}',
                StoredCardChargeStatus::APPROVED,
            ],
            'corpo vazio' => ['', StoredCardChargeStatus::PENDING],
        ];
    }

    #[DataProvider('cancellationsThatDoNotReleaseANewAttempt')]
    public function testCancelChargeTellsWhenItWasNotCancelled(string $body, StoredCardChargeStatus $expected): void
    {
        $client = $this->clientReturning(new Response(200, [], $body));

        $this->assertSame($expected, $client->cancelCharge('16019804')->status);
    }

    public function testCancelChargeWithoutAnswerIsAnError(): void
    {
        $client = $this->clientReturning(
            new ConnectException('cURL error 28: timed out', new Request('DELETE', 'bills/16019804'))
        );

        try {
            $client->cancelCharge('16019804');
            $this->fail('Sem resposta não dá para dizer que cancelou');
        } catch (VindiApiException $e) {
            $this->assertFalse($e->wasRefusedByApi());
        }
    }

    public function testRemoveStoredCardDeletesPermanently(): void
    {
        $client = $this->clientReturning($this->json(['payment_profile' => ['id' => 77, 'status' => 'deleted']]));

        $this->assertTrue($client->removeStoredCard(77));
        $this->assertSame('DELETE', $this->lastRequest()->getMethod());
        $this->assertStringEndsWith('/payment_profiles/77', $this->lastRequest()->getUri()->getPath());
        $this->assertSame('remove_permanently=true', $this->lastRequest()->getUri()->getQuery());
    }

    public function testRemoveStoredCardTellsWhenTheCardWasNotFound(): void
    {
        $client = $this->clientReturning($this->json(['errors' => [['id' => 'not_found']]], 404));

        $this->assertFalse($client->removeStoredCard(77));
    }

    public function testRemoveStoredCardTellsWhenTheCardWasAlreadyRemoved(): void
    {
        $alreadyRemoved = ['errors' => [
            ['id' => 'invalid_parameter', 'parameter' => 'status', 'message' => 'inválido(a)'],
        ]];
        $client = $this->clientReturning($this->json($alreadyRemoved, 422));

        $this->assertFalse($client->removeStoredCard(77));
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

    private function error(int $status, string $parameter): Response
    {
        return $this->json(
            ['errors' => [['id' => 'invalid_parameter', 'parameter' => $parameter, 'message' => 'não é válido']]],
            $status
        );
    }

    /**
     * @return list<string>
     */
    private function methods(): array
    {
        return array_map(static fn (array $entry): string => $entry['request']->getMethod(), $this->history);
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

    private function chargeRequest(float $amount = 150.5): StoredCardChargeRequest
    {
        return new StoredCardChargeRequest(
            customerId: 10,
            paymentProfileId: 77,
            amount: $amount,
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
            'customer' => ['id' => 10, 'code' => '321'],
            'created_at' => '2026-12-22T16:30:00.000-03:00',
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
