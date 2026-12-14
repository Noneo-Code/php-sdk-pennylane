<?php

declare(strict_types=1);

namespace Noneo\Sdk\Pennylane\Tests\Auth;

use Noneo\Sdk\Pennylane\Auth\AccessToken;
use Noneo\Sdk\Pennylane\Auth\OAuthClient;
use Noneo\Sdk\Pennylane\Exception\BadRequestException;
use Noneo\Sdk\Pennylane\Exception\PennylaneException;
use Noneo\Sdk\Pennylane\Exception\RedirectException;
use Noneo\Sdk\Pennylane\Exception\ServerException;
use Noneo\Sdk\Pennylane\Exception\UnauthorizedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Saloon\Http\Faking\MockClient;
use Saloon\Http\Faking\MockResponse;

/**
 * Les deux appels du flux OAuth envoient le `client_secret` dans le corps de
 * la requête. Une exception Saloon retiendrait la `Response`, donc la requête
 * et ce secret : un `Sentry::captureException()` suffirait à le journaliser.
 * Leurs échecs doivent donc lever les exceptions du SDK, qui n'en gardent que
 * des copies inoffensives.
 */
final class OAuthClientErrorsTest extends TestCase
{
    private const CLIENT_SECRET = 'oauth-client-secret-never-to-be-logged';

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
     * @param class-string<PennylaneException> $expected
     */
    #[DataProvider('failures')]
    public function testAFailedTokenRequestRaisesTheSdkException(string $call, MockResponse $response, string $expected): void
    {
        $exception = $this->capture($call, $response);

        self::assertInstanceOf($expected, $exception);
        self::assertSame($response->status(), $exception->status());
    }

    /**
     * @return iterable<string, array{string, MockResponse, class-string<PennylaneException>}>
     */
    public static function failures(): iterable
    {
        foreach (['getAccessToken', 'refresh'] as $call) {
            yield $call.' 400' => [$call, MockResponse::make(['error' => 'invalid_grant'], 400), BadRequestException::class];
            yield $call.' 401' => [$call, MockResponse::make(['error' => 'invalid_client'], 401), UnauthorizedException::class];
            yield $call.' 500' => [$call, MockResponse::make('<html>Bad gateway</html>', 500), ServerException::class];
            yield $call.' 302' => [$call, MockResponse::make('', 302, ['Location' => 'https://ailleurs.example']), RedirectException::class];
        }
    }

    public function testTheOAuthErrorBodyRemainsReadable(): void
    {
        $exception = $this->capture('getAccessToken', MockResponse::make(
            ['error' => 'invalid_grant', 'error_description' => 'Le code a expiré.'],
            400,
        ));

        self::assertStringContainsString('invalid_grant', $exception->responseBody());
    }

    /**
     * Sous `zend.exception_ignore_args=1` — l'invariant d'exploitation
     * documenté —, rien de ce qu'un outil de suivi d'erreurs lit ou sérialise
     * ne porte le secret.
     */
    #[DataProvider('calls')]
    public function testNothingReachableFromTheExceptionCarriesTheClientSecret(string $call): void
    {
        ini_set('zend.exception_ignore_args', '1');

        $exception = $this->capture($call, MockResponse::make(['error' => 'invalid_client'], 401));

        self::assertNull($exception->getPrevious(), 'L\'exception ne doit chaîner aucune exception Saloon.');
        self::assertStringNotContainsString(self::CLIENT_SECRET, serialize($exception));
        self::assertStringNotContainsString(self::CLIENT_SECRET, print_r($exception, true));
        self::assertStringNotContainsString(self::CLIENT_SECRET, $exception->getTraceAsString());
        self::assertSame([], self::saloonObjectsReachableFrom($exception));
    }

    /**
     * Quand l'hôte conserve les arguments de trace, les frames de Saloon
     * exposent la requête : c'est la limite documentée. Les frames du SDK, en
     * revanche, ne doivent rien porter du secret.
     */
    #[DataProvider('calls')]
    public function testOurOwnFramesCarryNoClientSecretEvenWhenTraceArgumentsAreKept(string $call): void
    {
        ini_set('zend.exception_ignore_args', '0');

        $exception = $this->capture($call, MockResponse::make(['error' => 'invalid_client'], 401));
        $ours = array_filter(
            $exception->getTrace(),
            static fn (array $frame): bool => str_starts_with($frame['class'] ?? '', 'Noneo\\Sdk\\Pennylane\\'),
        );

        self::assertNotEmpty($ours, 'La trace devrait traverser au moins une frame du SDK.');

        foreach ($ours as $frame) {
            self::assertStringNotContainsString(
                self::CLIENT_SECRET,
                print_r($frame['args'] ?? [], true),
                sprintf('La frame %s%s%s expose le secret.', $frame['class'], $frame['type'] ?? '::', $frame['function']),
            );
        }
    }

    /** @return iterable<string, array{string}> */
    public static function calls(): iterable
    {
        yield 'getAccessToken' => ['getAccessToken'];
        yield 'refresh' => ['refresh'];
    }

    private function capture(string $call, MockResponse $response): PennylaneException
    {
        $client = new OAuthClient('client-id', self::CLIENT_SECRET, 'https://app.example.com/callback');
        $client->connector()->withMockClient(new MockClient([$response]));

        try {
            match ($call) {
                'getAccessToken' => $client->getAccessToken('the-code'),
                default => $client->refresh(new AccessToken('old-token', 'refresh-token')),
            };
        } catch (PennylaneException $exception) {
            return $exception;
        }

        self::fail('Un échec du flux OAuth doit lever une PennylaneException.');
    }

    /**
     * Parcourt tout ce que l'exception retient — propriétés héritées et
     * privées comprises, `previous` et trace incluses — à la recherche d'un
     * objet Saloon, porte d'entrée vers la requête et son corps.
     *
     * @param array<int, true> $visited
     *
     * @return list<string> le chemin de chaque objet Saloon trouvé
     */
    private static function saloonObjectsReachableFrom(mixed $value, string $path = '$exception', array &$visited = []): array
    {
        if (is_array($value)) {
            $found = [];

            foreach ($value as $key => $item) {
                array_push($found, ...self::saloonObjectsReachableFrom($item, $path.'['.$key.']', $visited));
            }

            return $found;
        }

        if (!is_object($value) || isset($visited[spl_object_id($value)])) {
            return [];
        }

        $visited[spl_object_id($value)] = true;

        if (str_starts_with($value::class, 'Saloon\\')) {
            return [$path.' ('.$value::class.')'];
        }

        $found = [];

        for ($class = new \ReflectionClass($value); false !== $class; $class = $class->getParentClass()) {
            foreach ($class->getProperties() as $property) {
                if ($property->isStatic() || !$property->isInitialized($value)) {
                    continue;
                }

                array_push($found, ...self::saloonObjectsReachableFrom($property->getValue($value), $path.'->'.$property->getName(), $visited));
            }
        }

        return $found;
    }
}
