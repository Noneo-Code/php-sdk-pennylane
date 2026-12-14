<?php

declare(strict_types=1);

namespace Noneo\Sdk\Pennylane\Tests\Exception;

use Noneo\Sdk\Pennylane\Auth\OAuthClient;
use Noneo\Sdk\Pennylane\Exception\ConnectionException;
use Noneo\Sdk\Pennylane\Filter\FilterSet;
use Noneo\Sdk\Pennylane\Pennylane;
use Noneo\Sdk\Pennylane\PennylaneFirm;
use Noneo\Sdk\Pennylane\Tests\Support\FindsSaloonObjects;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Saloon\Exceptions\Request\FatalRequestException;
use Saloon\Http\Faking\MockClient;
use Saloon\Http\Faking\MockResponse;
use Saloon\Http\PendingRequest;

/**
 * Sans réponse HTTP — DNS, TLS, délai dépassé —, Saloon lève une
 * `FatalRequestException` qui retient le `PendingRequest`, donc l'en-tête
 * `Authorization` ou le `client_secret` du corps. Chaque connecteur la traduit
 * en `ConnectionException`, qui ne garde qu'un message expurgé.
 */
final class ConnectionExceptionTest extends TestCase
{
    use FindsSaloonObjects;

    private const TOKEN = 'api-token-never-to-be-logged';

    private const CLIENT_SECRET = 'oauth-client-secret-never-to-be-logged';

    /** Une valeur de filtre : de la donnée métier, voire personnelle, à ne pas journaliser. */
    private const FILTER_VALUE = 'jeanne.martin@exemple.fr';

    private string $ignoreArgs;

    protected function setUp(): void
    {
        $this->ignoreArgs = (string) ini_get('zend.exception_ignore_args');
    }

    protected function tearDown(): void
    {
        ini_set('zend.exception_ignore_args', $this->ignoreArgs);
    }

    /**
     * @param \Closure(MockClient): mixed $send
     */
    #[DataProvider('connectors')]
    public function testANetworkFailureBecomesAConnectionException(\Closure $send, string $path): void
    {
        $exception = $this->capture($send);

        self::assertSame(0, $exception->status());
        self::assertNull($exception->getPrevious(), 'L\'exception Saloon ne doit pas être chaînée.');
        self::assertStringContainsString('cURL error 6: Could not resolve host: app.pennylane.com', $exception->getMessage());
        self::assertStringContainsString('for https://app.pennylane.com'.$path, $exception->getMessage());
        self::assertStringNotContainsString(rawurlencode(self::FILTER_VALUE), $exception->getMessage());
    }

    /**
     * Sous `zend.exception_ignore_args=1` — l'invariant d'exploitation
     * documenté —, rien de ce qu'un outil de suivi d'erreurs lit ou sérialise
     * ne porte de secret.
     *
     * @param \Closure(MockClient): mixed $send
     */
    #[DataProvider('sends')]
    public function testNothingReachableFromTheExceptionCarriesASecret(\Closure $send): void
    {
        ini_set('zend.exception_ignore_args', '1');

        $exception = $this->capture($send);

        foreach ([serialize($exception), print_r($exception, true), $exception->getTraceAsString()] as $rendered) {
            self::assertStringNotContainsString(self::TOKEN, $rendered);
            self::assertStringNotContainsString(self::CLIENT_SECRET, $rendered);
            self::assertStringNotContainsString(rawurlencode(self::FILTER_VALUE), $rendered);
        }

        self::assertSame([], self::saloonObjectsReachableFrom($exception));
    }

    /**
     * Quand l'hôte conserve les arguments de trace, les frames de Saloon
     * exposent la requête : c'est la limite documentée. Celles du SDK — dont
     * le `send()` qui traduit l'exception et reçoit la requête OAuth —, non.
     *
     * @param \Closure(MockClient): mixed $send
     */
    #[DataProvider('sends')]
    public function testOurOwnFramesCarryNoSecretEvenWhenTraceArgumentsAreKept(\Closure $send): void
    {
        ini_set('zend.exception_ignore_args', '0');

        $exception = $this->capture($send);
        $ours = array_filter(
            $exception->getTrace(),
            static fn (array $frame): bool => str_starts_with($frame['class'] ?? '', 'Noneo\\Sdk\\Pennylane\\'),
        );

        self::assertNotEmpty($ours, 'La trace devrait traverser au moins une frame du SDK.');

        foreach ($ours as $frame) {
            $arguments = print_r($frame['args'] ?? [], true);
            $label = sprintf('La frame %s%s%s expose un secret.', $frame['class'], $frame['type'] ?? '::', $frame['function']);

            self::assertStringNotContainsString(self::TOKEN, $arguments, $label);
            self::assertStringNotContainsString(self::CLIENT_SECRET, $arguments, $label);
        }
    }

    /**
     * @return iterable<string, array{\Closure(MockClient): mixed, string}>
     */
    public static function connectors(): iterable
    {
        $filters = FilterSet::make()->eq('email', self::FILTER_VALUE);

        yield 'company' => [
            static function (MockClient $mockClient) use ($filters): mixed {
                $pennylane = new Pennylane(self::TOKEN);
                $pennylane->connector()->withMockClient($mockClient);

                return $pennylane->customers()->list(filters: $filters);
            },
            '/api/external/v2/customers',
        ];

        yield 'company, envoi de fichier' => [
            static function (MockClient $mockClient): mixed {
                $pennylane = new Pennylane(self::TOKEN);
                $pennylane->connector()->withMockClient($mockClient);

                return $pennylane->fileAttachments()->upload('%PDF-1.4', filename: 'facture.pdf');
            },
            '/api/external/v2/file_attachments',
        ];

        yield 'firm' => [
            static function (MockClient $mockClient) use ($filters): mixed {
                $firm = new PennylaneFirm(self::TOKEN);
                $firm->connector()->withMockClient($mockClient);

                return $firm->companies()->list(filters: $filters);
            },
            '/api/external/firm/v1/companies',
        ];

        yield 'company scope' => [
            static function (MockClient $mockClient) use ($filters): mixed {
                $firm = new PennylaneFirm(self::TOKEN);
                $firm->connector()->withMockClient($mockClient);

                return $firm->company(12)->ledgerEntries()->list(filters: $filters);
            },
            '/api/external/firm/v1/companies/12/ledger_entries',
        ];

        yield 'oauth' => [
            static function (MockClient $mockClient): mixed {
                $oauth = new OAuthClient('client-id', self::CLIENT_SECRET, 'https://app.example.com/callback');
                $oauth->connector()->withMockClient($mockClient);

                return $oauth->getAccessToken('the-code');
            },
            '/oauth/oauth/token',
        ];
    }

    /**
     * @return iterable<string, array{\Closure(MockClient): mixed}>
     */
    public static function sends(): iterable
    {
        foreach (self::connectors() as $name => [$send]) {
            yield $name => [$send];
        }
    }

    /**
     * Le message de Guzzle cite l'URL complète de la requête, query comprise
     * — filtres, curseurs — et, le cas échéant, l'identifiant de l'URL.
     */
    public function testTheMessageKeepsTheDiagnosticButDropsQueryFragmentAndUserInfo(): void
    {
        $exception = ConnectionException::fromMessage(
            'cURL error 28: Operation timed out after 10001 milliseconds (see https://curl.haxx.se/libcurl/c/libcurl-errors.html)'
            .' for https://user:***@app.pennylane.com/api/external/v2/customers?filter=%5B%7B%22value%22%3A%22jeanne%22%7D%5D&cursor=abc#top',
        );

        self::assertSame(
            'cURL error 28: Operation timed out after 10001 milliseconds (see https://curl.haxx.se/libcurl/c/libcurl-errors.html)'
            .' for https://app.pennylane.com/api/external/v2/customers?…',
            $exception->getMessage(),
        );
        self::assertSame(0, $exception->status());
        self::assertSame(0, $exception->getCode());
    }

    public function testTheMessageIsTruncatedLikeAnyOtherErrorMessage(): void
    {
        $exception = ConnectionException::fromMessage(str_repeat('é', 400));

        self::assertLessThanOrEqual(500, \strlen($exception->getMessage()));
        self::assertTrue(mb_check_encoding($exception->getMessage(), 'UTF-8'));
    }

    /**
     * @param \Closure(MockClient): mixed $send
     */
    private function capture(\Closure $send): ConnectionException
    {
        $mockClient = new MockClient([
            MockResponse::make()->throw(static fn (PendingRequest $pendingRequest): FatalRequestException => new FatalRequestException(
                new \RuntimeException(sprintf(
                    'cURL error 6: Could not resolve host: app.pennylane.com (see https://curl.haxx.se/libcurl/c/libcurl-errors.html) for %s',
                    (string) $pendingRequest->getUri(),
                )),
                $pendingRequest,
            )),
        ]);

        try {
            $send($mockClient);
        } catch (ConnectionException $exception) {
            return $exception;
        }

        self::fail('Une panne réseau doit lever une ConnectionException.');
    }
}
