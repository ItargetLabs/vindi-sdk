<?php

declare(strict_types=1);

namespace VindiSdk\Tests\Unit;

use DomainException;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Throwable;
use VindiSdk\Environment;
use VindiSdk\Exception\VindiApiException;
use VindiSdk\PaymentStatus;
use VindiSdk\Store;
use VindiSdk\VindiBaseClient;

class CheckPaymentStatusTest extends TestCase
{
    public function testReturnsTheBillStatus(): void
    {
        $client = $this->clientReturning(new Response(200, [], '{"bill":{"id":1,"status":"paid"}}'));

        $this->assertSame(PaymentStatus::APPROVED, $client->checkPaymentStatus('1'));
    }

    #[DataProvider('failedQueries')]
    public function testFailedQueryIsNotAFailedPayment(Response|Throwable $result, ?int $statusCode): void
    {
        try {
            $this->clientReturning($result)->checkPaymentStatus('1');
            $this->fail('A consulta que falhou devolveu um status');
        } catch (VindiApiException $e) {
            $this->assertSame($statusCode, $e->statusCode);
        }
    }

    /** @return iterable<string, array{Response|Throwable, ?int}> */
    public static function failedQueries(): iterable
    {
        yield 'timeout' => [new ConnectException('timeout', new Request('GET', 'bills/1')), null];
        yield 'credencial recusada' => [new Response(401, [], '{"errors":[]}'), 401];
        yield 'fatura não encontrada' => [new Response(404, [], '{"errors":[]}'), 404];
        yield 'limite de requisições' => [new Response(429), 429];
        yield 'Vindi fora do ar' => [new Response(503), 503];
    }

    #[DataProvider('responsesWithoutStatus')]
    public function testResponseWithoutStatusIsRefused(string $body): void
    {
        $this->expectException(DomainException::class);

        $this->clientReturning(new Response(200, [], $body))->checkPaymentStatus('1');
    }

    /** @return iterable<string, array{string}> */
    public static function responsesWithoutStatus(): iterable
    {
        yield 'sem fatura' => ['{}'];
        yield 'sem status' => ['{"bill":{"id":1}}'];
        yield 'não é JSON' => ['<html></html>'];
    }

    private function clientReturning(Response|Throwable $result): VindiBaseClient
    {
        return new VindiBaseClient(
            new Store('pub', 'priv', Environment::sandbox()),
            new Client(['handler' => HandlerStack::create(new MockHandler([$result]))])
        );
    }
}
