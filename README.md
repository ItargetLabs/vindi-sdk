# SDK PHP Vindi

SDK de integração com Vindi (Bills, Pix, Cartão de Crédito e Boleto) seguindo padrão do pacote eRede OAuth.

## Funcionalidades

Este SDK possui as seguintes funcionalidades:

- Criação de faturas (Bills) com item de produto
- Pix: geração de cobrança, renderização de QR Code, consulta de status
- Cartão de crédito: tokenização (public API), criação de perfil e cobrança
- Cartão salvo: guardar, cobrar sem digitar de novo, consultar pela nossa referência, cancelar e remover
- Boleto: emissão, extração de linha digitável/código de barras e consulta
- Mapeamento de status de pagamento e parser de webhook de liquidação

## Requisitos

- PHP >= 8.1
- Guzzle HTTP

## Instalação

### Via Composer

O pacote será publicado no Packagist. Por enquanto, utilize o repositório local ou Git.

```bash
composer require devsitarget/sdk-vindi-php
```

## Configuração

### Credenciais e Ambiente

Configure a loja com chave pública/privada da Vindi e ambiente:

```php
<?php
use VindiSdk\Environment;
use VindiSdk\Store;
use VindiSdk\Vindi;

$env = Environment::sandbox(); // ou Environment::production()
$store = new Store('PUBLIC_KEY', 'PRIVATE_KEY', $env);

// ID do produto configurado no painel Vindi
$productId = 363801;

$vindi = new Vindi($store, $productId);
```

## Uso Básico

### Pix: gerar cobrança

```php
<?php
use VindiSdk\Customer;
use VindiSdk\Address;
use VindiSdk\Pix\PixRequest;

$customer = new Customer(
  id: '123', name: 'Cliente', email: 'cliente@ex.com',
  document: '12345678900', phone: '11999999999',
  address: new Address('Rua A', '100', '01234-567', 'Centro', 'São Paulo', 'SP')
);

$req = new PixRequest(amount: 100.0, currency: 'BRL', customer: $customer, description: 'PIX Pedido 123');
$res = $vindi->createPixCharge($req);

// $res->qrCode contém SVG, $res->pixCopyPaste contém payload COPIA E COLA
```

### Cartão de Crédito

```php
<?php
use VindiSdk\CreditCard\CreditCard;
use VindiSdk\CreditCard\CreditCardRequest;

$card = new CreditCard(
  number: '4111111111111111', holderName: 'Cliente', expirationMonth: '12', expirationYear: '2028', securityCode: '123', brand: 'visa'
);

$ccReq = new CreditCardRequest(
  amount: 150.0,
  currency: 'BRL',
  customer: $customer,
  creditCard: $card,
  installments: 1,
  description: 'Pedido 456'
);

$ccRes = $vindi->createCreditCardPayment($ccReq);
```

### Cartão salvo

O número do cartão nunca volta do SDK. Guarde só o que `StoredCard` devolve.

```php
<?php
use VindiSdk\CreditCard\CreditCardClient;
use VindiSdk\Exception\UnknownChargeResultException;
use VindiSdk\StoredCard\StoredCardChargeRequest;
use VindiSdk\StoredCard\StoredCardChargeStatus;
use VindiSdk\StoredCard\StoredCardClient;

$storedCards = new StoredCardClient($store, $productId);

// 1. Guardar: o token vale poucos minutos e pode vir do navegador ou de tokenizeCard()
$token = (new CreditCardClient($store, $productId))->tokenizeCard([
    'holder_name' => 'Cliente',
    'card_expiration' => '12/2028',
    'card_number' => '4111111111111111',
    'card_cvv' => '123',
    'payment_method_code' => 'credit_card',
    'payment_company_code' => 'visa',
]);
$storedCard = $storedCards->storeCard($customer, $token);

// 2. Cobrar: a referência é o nosso número da venda, um por tentativa
try {
    $charge = $storedCards->chargeStoredCard(new StoredCardChargeRequest(
        customerId: $storedCard->customerId,
        paymentProfileId: $storedCard->paymentProfileId,
        amount: 150.0,
        reference: '2212202610153012345',
        description: 'Anuidade 2027'
    ));
} catch (UnknownChargeResultException $e) {
    // 3. Sem resposta: consultar, nunca cobrar de novo
    $charge = $storedCards->findChargeByReference($e->reference);
}

// 4. Recusada: cancelar, senão a Vindi tenta de novo sozinha. Só CANCELLED libera nova tentativa
if ($charge?->status === StoredCardChargeStatus::REJECTED) {
    $charge = $storedCards->cancelCharge($charge->billId);
}

// 5. Remover de forma definitiva
$storedCards->removeStoredCard($storedCard->paymentProfileId);
```

| Situação | O que o SDK faz |
|---|---|
| Aprovada, recusada, pendente ou cancelada | Devolve `StoredCardCharge` com o `status` |
| A Vindi não aceitou a requisição | Lança `VindiApiException`; nada foi cobrado. Com `wasRateLimited()`, repita depois com a mesma referência |
| Timeout, erro 5xx, resposta incompleta ou referência já usada | Lança `UnknownChargeResultException`; consulte pela referência |
| Sem resposta ao guardar o cartão | Lança `UnknownStoredCardResultException`; confira com `findStoredCards($e->customerId)` |

Observações:
- `PENDING` não encerra a tentativa: a cobrança ainda pode ser aprovada. Consulte de novo e não cobre com outra referência.
- `cancelCharge` pode devolver `APPROVED`, se a Vindi cobrou antes do cancelamento, ou lançar `VindiApiException`, sem resposta. Nos dois casos não faça nova tentativa: consulte pela referência.
- `storeCard` procura o cliente pelo código exato e não altera os dados dele. Se a Vindi devolver outro cliente, lança `DomainException` e nada é guardado. Cartão, Pix e boleto usam a mesma busca, atualizam os dados do cliente e, no mesmo caso, param antes de cobrar.
- O checkout comum só reaproveita cartão de crédito ativo do próprio cliente. Cartão de outro cliente é ignorado e o SDK cadastra o que a pessoa digitou.
- Depois de `UnknownStoredCardResultException`, só considere guardado o cartão de `findStoredCards` com o mesmo final, a mesma bandeira e `createdAt` posterior ao início da tentativa. Os outros são cópias antigas, como as do checkout comum.
- `removeStoredCard` devolve `false` quando a conta não tem o cartão. As cópias que o checkout comum cria na Vindi não são removidas; veja em `findStoredCards`.
- Não mostre na tela a mensagem de `VindiApiException`, `UnknownChargeResultException` ou `UnknownStoredCardResultException` nem grave `gatewayResponse` sem filtrar: levam a resposta da Vindi, com dados do cliente.
- `findChargeByReference` devolve `null` só quando a Vindi confirma que não há fatura. Logo depois de um timeout a fatura ainda pode estar sendo criada: espere e consulte de novo antes de concluir que não cobrou.
- Cobrança recorrente: guarde `brandTid` e `transactionLinkId` da resposta e envie nas próximas. Mastercard usa `transactionLinkId`; Visa e Elo usam `brandTid`. Podem vir nulos: na Cielo, a Vindi só os devolve a partir da segunda cobrança. Mudança de valor, de periodicidade ou de cartão inicia um novo ciclo ([regras da Vindi](https://developers.vindi.com.br/docs/brandtid)).
- Pré-requisitos da Vindi para recorrência com motor próprio: gateway em uma etapa, flag de recorrência habilitada e uma parcela por fatura.

### Boleto

```php
<?php
use DateTime;
use VindiSdk\Bank\BankRequest;

$due = new DateTime('+3 days');
$bankReq = new BankRequest(
  amount: 200.0,
  currency: 'BRL',
  customer: $customer,
  description: 'Pedido 789',
  dueDate: $due,
  number: 'BOL789'
);

$bankRes = $vindi->generateBank($bankReq);
// $bankRes->digitableLine, $bankRes->barCode, $bankRes->url
```

### Consultar Status

```php
<?php
$status = $vindi->checkPaymentStatus($res->tid);
```

Se a consulta falhar (timeout, erro da API, fatura não encontrada), o método lança `VindiApiException`; se a resposta vier sem status, lança `DomainException`. Nesses casos o status é desconhecido: não trate como pagamento recusado.

### Webhook de Liquidação

```php
<?php
$parsed = Vindi::parseSettlementWebhook($payload);
// ['tid', 'transactionId', 'paymentMethodCode', 'statusCode', 'lowDate', 'occurrenceDate']
```

## Split de Pagamento (bill_affiliates)

Para dividir o valor da fatura entre afiliados, adicione `bill_affiliates` ao payload automaticamente via objetos `BillAffiliate` nas requisições.

- `amount_type`: 2 = porcentagem, 1 = valor fixo

```php
<?php
use VindiSdk\BillAffiliate;

$affiliates = [
    new BillAffiliate(affiliateId: 2425, amount: 50.0, amountType: 2), // 50%
    new BillAffiliate(affiliateId: 3000, amount: 10.0, amountType: 1), // R$ 10,00
];

// PIX
$pixReq = new \VindiSdk\Pix\PixRequest(
    amount: 100.0,
    currency: 'BRL',
    customer: $customer,
    description: 'PIX com split',
    affiliates: $affiliates
);
$pixRes = $vindi->createPixCharge($pixReq);

// Cartão
$ccReq = new \VindiSdk\CreditCard\CreditCardRequest(
    amount: 150.0,
    currency: 'BRL',
    customer: $customer,
    creditCard: $card,
    installments: 1,
    description: 'Cartão com split',
    affiliates: $affiliates
);
$ccRes = $vindi->createCreditCardPayment($ccReq);

// Boleto
$bankReq = new \VindiSdk\Bank\BankRequest(
    amount: 200.0,
    currency: 'BRL',
    customer: $customer,
    description: 'Boleto com split',
    dueDate: new DateTime('+3 days'),
    number: 'BOL123',
    affiliates: $affiliates
);
$bankRes = $vindi->generateBank($bankReq);
```

Observações:
- O SDK não valida somatórios; garanta que percentuais/valores respeitam as regras do seu negócio.
- `processInstallmentPayment` preserva `affiliates` do pedido original.
- `processTokenPayment` também aceita `affiliates` e `description`.

## Testes

1. Crie o arquivo `.env` a partir do exemplo:

```bash
cp env.example .env
```

2. Edite o arquivo `.env` com suas credenciais de sandbox:

```env
VINDI_PUBLIC_KEY=seu_public_key
VINDI_PRIVATE_KEY=seu_private_key
VINDI_ENVIRONMENT=sandbox
VINDI_PRODUCT_ID=363801
```

3. Execute os testes:

```bash
composer install
composer test
```

**Nota:** O arquivo `.env` é utilizado apenas nos testes de integração.

## Comandos Disponíveis

- `composer test` - Executa os testes
- `composer phpstan` - Análise estática
- `composer cs-check` - Verificação PSR-12
- `composer cs-fix` - Correções PSR-12

## Desenvolvimento

### Estrutura do Projeto

```
vindi-sdk/
├── src/
│   └── Vindi/
│       ├── Environment.php
│       ├── Store.php
│       ├── PaymentStatus.php
│       ├── VindiBaseClient.php
│       ├── Vindi.php
│       ├── Pix/
│       ├── CreditCard/
│       ├── StoredCard/
│       ├── Exception/
│       └── Bank/
├── tests/
│   └── Unit/
├── composer.json
├── phpunit.xml
├── env.example
└── README.md
```

### Padrões de Código

- PSR-4 para autoload
- Injeção de dependência (Guzzle Client)
- Testes unitários com mock de HTTP

## Licença

MIT
