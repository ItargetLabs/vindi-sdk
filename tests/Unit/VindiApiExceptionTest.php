<?php

declare(strict_types=1);

namespace VindiSdk\Tests\Unit;

use Closure;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhp;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use VindiSdk\CreditCard\CreditCard;
use VindiSdk\CreditCard\CreditCardClient;
use VindiSdk\CreditCard\CreditCardRequest;
use VindiSdk\Customer;
use VindiSdk\Environment;
use VindiSdk\Exception\VindiApiException;
use VindiSdk\Store;
use VindiSdk\VindiBaseClient;

class VindiApiExceptionTest extends TestCase
{
    private const CARD_NUMBER = '4111111111111111';

    /** Tamanho em que o PHP corta cada texto em getTraceAsString. */
    private const CARD_NUMBER_IN_TRACE_TEXT = '411111111111111';

    /**
     * @return array<string, array{Closure(CreditCardClient): mixed}>
     */
    public static function callsWithCardData(): array
    {
        $request = new CreditCardRequest(
            amount: 150.0,
            currency: 'BRL',
            customer: new Customer(id: '321', name: 'João Silva', email: 'joao@example.com'),
            creditCard: new CreditCard(self::CARD_NUMBER, 'JOAO SILVA', '12', '2028', '123', 'visa')
        );

        return [
            'gerar o token' => [
                static fn (CreditCardClient $client) => $client->tokenizeCard(['card_number' => self::CARD_NUMBER]),
            ],
            'procurar cartão já cadastrado' => [
                static fn (CreditCardClient $client) => $client->findExistingPaymentProfile(
                    10,
                    self::CARD_NUMBER,
                    '12/2028',
                    'visa'
                ),
            ],
            'pagar' => [static fn (CreditCardClient $client) => $client->processPayment($request)],
            'pagar parcelado' => [
                static fn (CreditCardClient $client) => $client->processInstallmentPayment($request, 3),
            ],
        ];
    }

    /**
     * @param Closure(CreditCardClient): mixed $call
     */
    #[DataProvider('callsWithCardData')]
    public function testDoesNotCarryTheGuzzleExceptionWithTheRequest(Closure $call): void
    {
        $this->assertNull($this->errorOf($call)->getPrevious());
    }

    /**
     * @param Closure(CreditCardClient): mixed $call
     */
    #[RequiresPhp('>= 8.2')]
    #[DataProvider('callsWithCardData')]
    public function testTraceDoesNotShowTheCard(Closure $call): void
    {
        $original = (string) ini_set('zend.exception_ignore_args', '0');
        $error = $this->errorOf($call);
        ini_set('zend.exception_ignore_args', $original);
        $sdkCalls = array_filter(
            $error->getTrace(),
            static fn (array $frame): bool => is_a($frame['class'] ?? '', VindiBaseClient::class, true)
                && !str_contains($frame['function'], '{closure')
        );

        $this->assertNotEmpty($sdkCalls);
        $this->assertStringNotContainsString(self::CARD_NUMBER, print_r(array_column($sdkCalls, 'args'), true));
        $this->assertStringNotContainsString(self::CARD_NUMBER_IN_TRACE_TEXT, $error->getTraceAsString());
    }

    /**
     * @param Closure(CreditCardClient): mixed $call
     */
    private function errorOf(Closure $call): VindiApiException
    {
        try {
            $call($this->clientThatAlwaysFails());
        } catch (VindiApiException $e) {
            return $e;
        }
        $this->fail('A chamada precisa falhar');
    }

    private function clientThatAlwaysFails(): CreditCardClient
    {
        $handler = HandlerStack::create(new MockHandler([new Response(422, [], '{"errors":[]}')]));
        $environment = Environment::sandbox();
        $store = new Store('pub', 'priv', $environment);
        $client = new CreditCardClient($store, 363801);
        (new ReflectionMethod(VindiBaseClient::class, '__construct'))->invoke(
            $client,
            $store,
            new Client(['handler' => $handler, 'base_uri' => $environment->getApiUrl()])
        );

        return $client;
    }
}
