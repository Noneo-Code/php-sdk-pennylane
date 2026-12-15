<?php

declare(strict_types=1);

namespace Noneo\Sdk\Pennylane\Tests;

use Noneo\Sdk\Pennylane\CompanyScope;
use Noneo\Sdk\Pennylane\Pennylane;
use Noneo\Sdk\Pennylane\PennylaneFirm;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Une documentation qui ment coûte plus cher qu'une documentation absente :
 * le lecteur copie, colle, et découvre l'erreur en production. Les blocs PHP
 * du README et des guides de `docs/` sont donc confrontés aux signatures
 * réelles : appels de ressource, `use` du SDK, constructeurs, constantes, cas
 * d'enum et méthodes statiques.
 */
final class DocumentationExamplesTest extends TestCase
{
    /**
     * Les arguments d'un appel, parenthèses comprises et imbrications
     * équilibrées : `list(filters: FilterSet::make()->in('id', [1]))` est lu
     * en entier, et `paginate() as $invoice)` s'arrête bien au premier `)`.
     */
    private const ARGUMENTS = '(?<arguments>\((?:[^()]++|(?&arguments))*\))';

    /**
     * Les accès à une ressource, sans les arguments de l'appel final : ce que
     * la documentation montre, que l'extraction complète doit toujours lire.
     */
    private const RESOURCE_ACCESS = [
        Pennylane::class => '\$pennylane->(\w+)\(\)\s*->\s*(\w+)\s*',
        PennylaneFirm::class => '\$firm->(\w+)\(\)\s*->\s*(\w+)\s*',
        CompanyScope::class => '\$firm->company\([^()]*(?:\([^()]*\)[^()]*)*\)\s*->\s*(\w+)\(\)\s*->\s*(\w+)\s*',
    ];

    /**
     * Le README et les guides en montrent une trentaine : en deçà, une page a
     * été vidée ou l'extraction ne lit plus rien.
     */
    private const MINIMUM_DOCUMENTED_CALLS = 20;

    private const SDK_NAMESPACE = 'Noneo\Sdk\Pennylane\\';

    /**
     * @param class-string $connector
     * @param list<string> $namedArguments
     */
    #[DataProvider('documentedCalls')]
    public function testEveryDocumentedResourceCallMatchesTheRealSignature(
        string $connector,
        string $resource,
        string $method,
        array $namedArguments,
    ): void {
        self::assertTrue(
            method_exists($connector, $resource),
            sprintf('La documentation appelle %s::%s(), qui n\'existe pas.', $connector, $resource),
        );

        $returnType = (new \ReflectionMethod($connector, $resource))->getReturnType();

        self::assertInstanceOf(\ReflectionNamedType::class, $returnType);

        $resourceClass = $returnType->getName();

        self::assertTrue(
            method_exists($resourceClass, $method),
            sprintf('La documentation appelle %s::%s(), qui n\'existe pas.', $resourceClass, $method),
        );

        self::assertAcceptsNamedArguments(new \ReflectionMethod($resourceClass, $method), $namedArguments);
    }

    /**
     * Extrait des blocs PHP les appels `$pennylane->ressource()->methode(…)`,
     * `$firm->ressource()->methode(…)` et
     * `$firm->company(…)->ressource()->methode(…)`.
     *
     * @return iterable<string, array{class-string, string, string, list<string>}>
     */
    public static function documentedCalls(): iterable
    {
        $seen = 0;

        foreach (self::phpBlocks() as $file => $code) {
            foreach (self::RESOURCE_ACCESS as $connector => $access) {
                preg_match_all('/'.$access.self::ARGUMENTS.'/', $code, $matches, PREG_SET_ORDER);

                foreach ($matches as $match) {
                    $label = sprintf('%s : %s()->%s() #%d', $file, $match[1], $match[2], ++$seen);

                    yield $label => [$connector, $match[1], $match[2], self::namedArguments($match['arguments'])];
                }
            }
        }
    }

    /**
     * Un `use` du SDK qui ne mène nulle part fait échouer l'exemple dès sa
     * première ligne.
     */
    #[DataProvider('documentedImports')]
    public function testEveryDocumentedImportNamesARealSymbol(string $symbol): void
    {
        self::assertTrue(
            class_exists($symbol) || interface_exists($symbol) || enum_exists($symbol),
            sprintf('La documentation importe %s, qui n\'existe pas.', $symbol),
        );
    }

    /** @return iterable<string, array{string}> */
    public static function documentedImports(): iterable
    {
        foreach (self::phpBlocks() as $file => $code) {
            foreach (self::imports($code) as $symbol) {
                yield sprintf('%s : %s', $file, $symbol) => [$symbol];
            }
        }
    }

    /**
     * @param list<string> $namedArguments
     */
    #[DataProvider('documentedConstructions')]
    public function testEveryDocumentedConstructionMatchesTheRealSignature(string $class, array $namedArguments): void
    {
        if (!class_exists($class)) {
            self::fail(sprintf('La documentation instancie %s, qui n\'existe pas.', $class));
        }

        $constructor = (new \ReflectionClass($class))->getConstructor();

        self::assertNotNull($constructor, sprintf('%s n\'a pas de constructeur.', $class));
        self::assertTrue(
            $constructor->isPublic(),
            sprintf('La documentation instancie %s, dont le constructeur n\'est pas public.', $class),
        );

        self::assertAcceptsNamedArguments($constructor, $namedArguments);
    }

    /**
     * Les `new Classe(…)` dont la classe relève du SDK, nommée en entier ou
     * importée dans la même page. Les classes de l'application d'exemple
     * (`Response`, `Psr16Cache`…) sont ignorées.
     *
     * @return iterable<string, array{string, list<string>}>
     */
    public static function documentedConstructions(): iterable
    {
        $seen = 0;

        foreach (self::phpBlocks() as $file => $code) {
            preg_match_all('/\bnew\s+(\\\\?[A-Z][\w\\\\]*)\s*'.self::ARGUMENTS.'/', $code, $matches, PREG_SET_ORDER);

            foreach ($matches as $match) {
                $class = self::resolve($match[1], $code);

                if (null === $class) {
                    continue;
                }

                yield sprintf('%s : new %s() #%d', $file, ltrim($match[1], '\\'), ++$seen) => [$class, self::namedArguments($match['arguments'])];
            }
        }
    }

    /**
     * Un cas d'enum ou une méthode statique qui n'existe pas — un motif de
     * refus inventé, par exemple — ne se voit qu'à l'exécution.
     */
    #[DataProvider('documentedStaticMembers')]
    public function testEveryDocumentedStaticMemberExists(string $class, string $member, bool $called): void
    {
        if (!class_exists($class) && !interface_exists($class)) {
            self::fail(sprintf('La documentation référence %s, qui n\'existe pas.', $class));
        }

        if (!$called) {
            self::assertTrue(
                \defined($class.'::'.$member),
                sprintf('La documentation référence %s::%s, ni constante ni cas d\'enum.', $class, $member),
            );

            return;
        }

        self::assertTrue(
            method_exists($class, $member),
            sprintf('La documentation appelle %s::%s(), qui n\'existe pas.', $class, $member),
        );

        $method = new \ReflectionMethod($class, $member);

        self::assertTrue(
            $method->isStatic() && $method->isPublic(),
            sprintf('La documentation appelle %s::%s() statiquement, sans que la méthode le permette.', $class, $member),
        );
    }

    /**
     * Les `Classe::MEMBRE` et `Classe::methode(…)` dont la classe relève du
     * SDK, nommée en entier ou importée dans la même page.
     *
     * @return iterable<string, array{string, string, bool}>
     */
    public static function documentedStaticMembers(): iterable
    {
        $seen = 0;

        foreach (self::phpBlocks() as $file => $code) {
            preg_match_all('/(?<![\w\\\\$])(\\\\?[A-Z][\w\\\\]*)::(\w+)(\s*\()?/', $code, $matches, PREG_SET_ORDER);

            foreach ($matches as $match) {
                $class = self::resolve($match[1], $code);

                if (null === $class || 'class' === $match[2]) {
                    continue;
                }

                // Un groupe final non capturé est absent du tableau, pas vide.
                $called = isset($match[3]);
                $label = sprintf('%s : %s::%s%s #%d', $file, ltrim($match[1], '\\'), $match[2], $called ? '()' : '', ++$seen);

                yield $label => [$class, $match[2], $called];
            }
        }
    }

    public function testTheDocumentationActuallyContainsDocumentedCalls(): void
    {
        self::assertGreaterThanOrEqual(self::MINIMUM_DOCUMENTED_CALLS, iterator_count(self::documentedCalls()));
    }

    /**
     * Un appel que l'extraction ne sait pas lire — parenthèse déséquilibrée,
     * forme d'appel inattendue — échapperait au contrôle sans bruit. Chaque
     * accès à une ressource montré dans un bloc PHP doit donc avoir été
     * extrait avec ses arguments.
     */
    public function testNoDocumentedResourceCallEscapesTheCheck(): void
    {
        foreach (self::phpBlocks() as $file => $code) {
            foreach (self::RESOURCE_ACCESS as $connector => $access) {
                self::assertSame(
                    preg_match_all('/'.$access.'\(/', $code),
                    preg_match_all('/'.$access.self::ARGUMENTS.'/', $code),
                    sprintf('%s : un appel sur %s n\'a pas pu être lu en entier.', $file, $connector),
                );
            }
        }
    }

    /**
     * @param list<string> $namedArguments
     */
    private static function assertAcceptsNamedArguments(\ReflectionFunctionAbstract $function, array $namedArguments): void
    {
        $accepted = array_map(
            static fn (\ReflectionParameter $parameter): string => $parameter->getName(),
            $function->getParameters(),
        );

        $callee = $function instanceof \ReflectionMethod
            ? sprintf('%s::%s()', $function->getDeclaringClass()->getName(), $function->getName())
            : $function->getName().'()';

        foreach ($namedArguments as $argument) {
            self::assertContains(
                $argument,
                $accepted,
                sprintf('La documentation passe « %s: » à %s, qui ne l\'accepte pas.', $argument, $callee),
            );
        }
    }

    /**
     * Le code des blocs ```php du README et des guides, un bloc concaténé par
     * fichier : un `use` posé dans un premier bloc vaut pour les suivants.
     *
     * @return array<string, string> code PHP, indexé par chemin relatif
     */
    private static function phpBlocks(): array
    {
        $root = \dirname(__DIR__);
        $guides = glob($root.'/docs/*.md') ?: [];
        sort($guides);

        $blocks = [];

        foreach (['README.md', ...array_map(static fn (string $path): string => 'docs/'.basename($path), $guides)] as $file) {
            preg_match_all('/^```php\n(.*?)^```$/ms', (string) file_get_contents($root.'/'.$file), $matches);

            if ([] !== $matches[1]) {
                $blocks[$file] = implode("\n", $matches[1]);
            }
        }

        return $blocks;
    }

    /**
     * Le nom complet d'une classe du SDK, qu'elle soit nommée en entier ou
     * importée par un `use` du même fichier ; `null` pour une classe étrangère
     * au SDK (`Response`, `Psr16Cache`…), que ce test n'a pas à juger.
     */
    private static function resolve(string $name, string $code): ?string
    {
        $name = ltrim($name, '\\');

        if (str_starts_with($name, self::SDK_NAMESPACE)) {
            return $name;
        }

        foreach (self::imports($code) as $symbol) {
            if (str_ends_with('\\'.$symbol, '\\'.$name)) {
                return $symbol;
            }
        }

        return null;
    }

    /**
     * @return list<string> les symboles du SDK importés par `use`
     */
    private static function imports(string $code): array
    {
        preg_match_all('/^use\s+(Noneo\\\\Sdk\\\\Pennylane\\\\[\w\\\\]+);$/m', $code, $matches);

        return array_values(array_unique($matches[1]));
    }

    /**
     * @param string $arguments la liste d'arguments, parenthèses comprises
     *
     * @return list<string>
     */
    private static function namedArguments(string $arguments): array
    {
        // Un nom d'argument est un identifiant collé à « : », suivi d'une
        // espace — ce qui écarte les « https:// » des URL et les « :: ».
        preg_match_all('/(?:^|[,\s])(\w+):\s/', self::onlyTopLevel(substr($arguments, 1, -1)), $named);

        return $named[1];
    }

    /**
     * Neutralise, en les remplaçant par des espaces, les caractères imbriqués
     * dans un appel, une chaîne littérale ou un commentaire : sans quoi le
     * `customerId:` d'un `new EInvoiceImportOptions(customerId: 42)` passé en
     * argument serait pris pour un argument de la méthode appelante, et
     * l'apostrophe d'un `// l'IBAN est conservé` ouvrirait une chaîne.
     */
    private static function onlyTopLevel(string $arguments): string
    {
        $depth = 0;
        $quote = null;
        $comment = false;
        $result = '';

        foreach (str_split($arguments) as $index => $character) {
            if ($comment) {
                $comment = "\n" !== $character;
                $result .= $comment ? ' ' : $character;

                continue;
            }

            if (null !== $quote) {
                $result .= ' ';

                if ($character === $quote && '\\' !== ($arguments[$index - 1] ?? '')) {
                    $quote = null;
                }

                continue;
            }

            if ('/' === $character && '/' === ($arguments[$index + 1] ?? '')) {
                $comment = true;
                $result .= ' ';

                continue;
            }

            if ("'" === $character || '"' === $character) {
                $quote = $character;
                $result .= ' ';

                continue;
            }

            if ('(' === $character || '[' === $character) {
                ++$depth;
                $result .= ' ';

                continue;
            }

            if (')' === $character || ']' === $character) {
                --$depth;
                $result .= ' ';

                continue;
            }

            $result .= $depth > 0 ? ' ' : $character;
        }

        return $result;
    }
}
