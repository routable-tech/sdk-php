<?php

declare(strict_types=1);

namespace Routable\Tests\Support;

use Routable\Internal\Data;

/**
 * Loads `tests/Fixtures/<name>.json`: API objects as the openapi describes them.
 */
final class Fixture
{
    public static function raw(string $name): string
    {
        $path = __DIR__ . '/../Fixtures/' . $name . '.json';
        $contents = file_get_contents($path);
        if ($contents === false) {
            throw new \LogicException('No fixture ' . $path);
        }

        return $contents;
    }

    /**
     * @return array<string, mixed>
     */
    public static function json(string $name): array
    {
        return Data::assertObject(json_decode(self::raw($name), true, 512, \JSON_THROW_ON_ERROR));
    }

    /**
     * A list page (`{"object": "list", "data": [...], "has_more": ...}`).
     *
     * @param list<array<string, mixed>> $items
     *
     * @return array{object: string, data: list<array<string, mixed>>, has_more: bool}
     */
    public static function page(array $items, bool $hasMore): array
    {
        return ['object' => 'list', 'data' => $items, 'has_more' => $hasMore];
    }

    /**
     * A copy of `$data` with the value at a dotted path set, e.g. `cards.0.decline.category`.
     *
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    public static function set(array $data, string $path, mixed $value): array
    {
        return Data::assertObject(self::setIn($data, explode('.', $path), $value));
    }

    /**
     * @param array<array-key, mixed> $data
     * @param list<string>            $keys
     *
     * @return array<array-key, mixed>
     */
    private static function setIn(array $data, array $keys, mixed $value): array
    {
        $key = array_shift($keys);
        if ($key === null) {
            throw new \LogicException('Empty path.');
        }
        if ($keys === []) {
            $data[$key] = $value;

            return $data;
        }
        $child = $data[$key] ?? null;
        if (!\is_array($child)) {
            throw new \LogicException('No array at ' . $key);
        }
        $data[$key] = self::setIn($child, $keys, $value);

        return $data;
    }

    /**
     * A fixture object with some top-level fields replaced, and those named in `$unset` removed.
     *
     * @param array<string, mixed> $overrides
     * @param list<string>         $unset
     *
     * @return array<string, mixed>
     */
    public static function with(string $name, array $overrides = [], array $unset = []): array
    {
        $data = array_replace(self::json($name), $overrides);
        foreach ($unset as $key) {
            unset($data[$key]);
        }

        return $data;
    }
}
