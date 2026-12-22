<?php

declare(strict_types=1);

namespace VindiSdk\Tests\Unit;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\RequiresPhp;
use PHPUnit\Framework\TestCase;
use VindiSdk\Environment;
use VindiSdk\Exception\VindiApiException;
use VindiSdk\Store;
use VindiSdk\VindiBaseClient;

class VindiApiExceptionTest extends TestCase
{
    private const CARD_NUMBER = '4111111111111111';

    public function testDoesNotCarryTheGuzzleExceptionWithTheRequest(): void
    {
        $this->assertNull($this->errorOnTokenization()->getPrevious());
    }

    #[RequiresPhp('>= 8.2')]
    public function testTraceDoesNotShowTheCard(): void
    {
        $original = (string) ini_set('zend.exception_ignore_args', '0');
        $error = $this->errorOnTokenization();
        ini_set('zend.exception_ignore_args', $original);

        $this->assertStringNotContainsString(self::CARD_NUMBER, print_r(array_slice($error->getTrace(), 0, 2), true));
    }

    private function errorOnTokenization(): VindiApiException
    {
        $handler = HandlerStack::create(new MockHandler([new Response(422, [], '{"errors":[]}')]));
        $environment = Environment::sandbox();
        $client = new VindiBaseClient(
            new Store('pub', 'priv', $environment),
            new Client(['handler' => $handler, 'base_uri' => $environment->getApiUrl()])
        );
        try {
            $client->postPublicPaymentProfiles(['card_number' => self::CARD_NUMBER]);
        } catch (VindiApiException $e) {
            return $e;
        }
        $this->fail('A tokenização precisa falhar');
    }
}
