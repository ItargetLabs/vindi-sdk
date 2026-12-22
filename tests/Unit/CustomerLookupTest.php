<?php

declare(strict_types=1);

namespace VindiSdk\Tests\Unit;

use Closure;
use DateTime;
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
use ReflectionMethod;
use Throwable;
use VindiSdk\Bank\BankClient;
use VindiSdk\Bank\BankRequest;
use VindiSdk\CreditCard\CreditCard;
use VindiSdk\CreditCard\CreditCardClient;
use VindiSdk\CreditCard\CreditCardRequest;
use VindiSdk\Customer;
use VindiSdk\Environment;
use VindiSdk\Exception\VindiApiException;
use VindiSdk\Pix\PixClient;
use VindiSdk\Pix\PixRequest;
use VindiSdk\Store;
use VindiSdk\VindiBaseClient;

class CustomerLookupTest extends TestCase
{
    /** @var array<int, array{request: RequestInterface}> */
    private array $history = [];

    public function testUpdatesTheCustomerWithTheSameCode(): void
    {
        $client = $this->clientReturning(
            $this->json(['customers' => [['id' => 10, 'code' => '12', 'status' => 'active']]]),
            $this->json(['customer' => ['id' => 10, 'code' => '12']]),
            $this->json(['customer' => ['id' => 10]]),
        );

        $this->assertSame(10, $client->insureCustomer($this->customer()));
        $this->assertSame('query=' . urlencode('code=12'), $this->history[0]['request']->getUri()->getQuery());
        $this->assertSame(['GET', 'GET', 'PUT'], $this->methods());
        $this->assertStringEndsWith('/customers/10', $this->history[2]['request']->getUri()->getPath());
    }

    public function testRegistersTheCustomerWhenTheCodeDoesNotExist(): void
    {
        $client = $this->clientReturning(
            $this->json(['customers' => []]),
            $this->json(['customer' => ['id' => 11]], 201),
        );

        $this->assertSame(11, $client->insureCustomer($this->customer()));
        $this->assertSame(['GET', 'POST'], $this->methods());
    }

    public function testPrefersTheActiveCustomerWhenTheCodeIsRepeated(): void
    {
        $client = $this->clientReturning(
            $this->json(['customers' => [
                ['id' => 9, 'code' => '12', 'status' => 'archived'],
                ['id' => 10, 'code' => '12', 'status' => 'active'],
            ]]),
            $this->json(['customer' => ['id' => 10]]),
            $this->json(['customer' => ['id' => 10]]),
        );

        $this->assertSame(10, $client->insureCustomer($this->customer()));
    }

    public function testReactivatesTheCustomerWhenOnlyAnArchivedOneExists(): void
    {
        $client = $this->clientReturning(
            $this->json(['customers' => [['id' => 9, 'code' => '12', 'status' => 'archived']]]),
            $this->json(['customer' => ['id' => 9]]),
            $this->json(['customer' => ['id' => 9]]),
        );

        $this->assertSame(9, $client->insureCustomer($this->customer()));
        $this->assertStringContainsString('"status":"active"', (string) $this->history[2]['request']->getBody());
    }

    /**
     * @return array<string, array{Response}>
     */
    public static function answersThatAreNotThePerson(): array
    {
        return [
            'código parecido' => [new Response(200, [], '{"customers":[{"id":99,"code":"123"}]}')],
            'sem código' => [new Response(200, [], '{"customers":[{"id":99}]}')],
            'sem id' => [new Response(200, [], '{"customers":[{"code":"12"}]}')],
            'resposta sem a lista' => [new Response(200, [], '{}')],
        ];
    }

    #[DataProvider('answersThatAreNotThePerson')]
    public function testNeverChangesAnotherCustomer(Response $answer): void
    {
        $client = $this->clientReturning($answer);

        try {
            $client->insureCustomer($this->customer());
            $this->fail('A busca não confiável precisa parar antes de gravar');
        } catch (DomainException) {
            $this->assertSame(['GET'], $this->methods());
        }
    }

    public function testSearchWithoutAnswerDoesNotRegisterADuplicate(): void
    {
        $client = $this->clientReturning(
            new ConnectException('cURL error 28: timed out', new Request('GET', 'customers'))
        );

        try {
            $client->insureCustomer($this->customer());
            $this->fail('Sem resposta não dá para dizer que o cliente não existe');
        } catch (VindiApiException) {
            $this->assertSame(['GET'], $this->methods());
        }
    }

    public function testRefusesCodeThatWouldChangeTheSearch(): void
    {
        $client = $this->clientReturning();

        $this->expectException(InvalidArgumentException::class);

        $client->insureCustomer(new Customer(id: '1 OR status=active', name: 'João', email: 'joao@example.com'));
    }

    /**
     * @return array<string, array{class-string<VindiBaseClient>, Closure(mixed, Customer): mixed}>
     */
    public static function currentCheckouts(): array
    {
        $card = new CreditCard('4111111111111111', 'JOAO SILVA', '12', '2028', '123', 'visa');

        return [
            'cartão' => [
                CreditCardClient::class,
                static fn (CreditCardClient $client, Customer $customer) => $client->processPayment(
                    new CreditCardRequest(amount: 150.0, currency: 'BRL', customer: $customer, creditCard: $card)
                ),
            ],
            'pix' => [
                PixClient::class,
                static fn (PixClient $client, Customer $customer) => $client->generatePixCharge(
                    new PixRequest(amount: 150.0, currency: 'BRL', customer: $customer, description: 'Pedido')
                ),
            ],
            'boleto' => [
                BankClient::class,
                static fn (BankClient $client, Customer $customer) => $client->generateBank(new BankRequest(
                    amount: 150.0,
                    currency: 'BRL',
                    customer: $customer,
                    description: 'Pedido',
                    dueDate: new DateTime('+3 days'),
                    number: '789'
                )),
            ],
        ];
    }

    /**
     * @param class-string<VindiBaseClient> $class
     * @param Closure(mixed, Customer): mixed $pay
     */
    #[DataProvider('currentCheckouts')]
    public function testCheckoutStopsBeforeChargingAnotherCustomer(string $class, Closure $pay): void
    {
        $client = new $class($this->store(), 363801);
        (new ReflectionMethod(VindiBaseClient::class, '__construct'))->invoke(
            $client,
            $this->store(),
            $this->httpClientReturning(new Response(200, [], '{"customers":[{"id":99,"code":"123"}]}'))
        );

        try {
            $pay($client, $this->customer());
            $this->fail('Não pode cobrar no cadastro de outra pessoa');
        } catch (DomainException) {
            $this->assertSame(['GET'], $this->methods());
        }
    }

    private function clientReturning(Response|Throwable ...$answers): VindiBaseClient
    {
        return new VindiBaseClient($this->store(), $this->httpClientReturning(...$answers));
    }

    private function httpClientReturning(Response|Throwable ...$answers): Client
    {
        $stack = HandlerStack::create(new MockHandler(array_values($answers)));
        $stack->push(Middleware::history($this->history));

        return new Client(['handler' => $stack, 'base_uri' => Environment::sandbox()->getApiUrl()]);
    }

    private function store(): Store
    {
        return new Store('pub', 'priv', Environment::sandbox());
    }

    private function customer(): Customer
    {
        return new Customer(id: '12', name: 'João Silva', email: 'joao@example.com', document: '12345678900');
    }

    /**
     * @param array<string, mixed> $body
     */
    private function json(array $body, int $status = 200): Response
    {
        return new Response($status, [], (string) json_encode($body));
    }

    /**
     * @return list<string>
     */
    private function methods(): array
    {
        return array_values(array_map(
            static fn (array $entry): string => $entry['request']->getMethod(),
            $this->history
        ));
    }
}
