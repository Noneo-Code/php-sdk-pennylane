<?php

declare(strict_types=1);

namespace Noneo\Sdk\Pennylane\Tests\Support;

/**
 * Un objet Saloon retenu par une exception est une porte d'entrée vers la
 * requête : ses en-têtes (`Authorization`) et son corps (`client_secret`).
 */
trait FindsSaloonObjects
{
    /**
     * Parcourt tout ce qu'une valeur retient — propriétés héritées et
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
