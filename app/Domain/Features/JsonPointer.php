<?php

namespace App\Domain\Features;

/** Reads one value out of a decoded JSON document by an RFC 6901 pointer (`/a/b/0`); an empty pointer is the whole document. */
final class JsonPointer
{
    public static function get(mixed $document, ?string $pointer): mixed
    {
        if ($pointer === null || $pointer === '' || $pointer === '/') {
            return $document;
        }

        foreach (explode('/', ltrim($pointer, '/')) as $part) {
            $part = str_replace(['~1', '~0'], ['/', '~'], $part);
            if (is_array($document) && array_key_exists($part, $document)) {
                $document = $document[$part];
            } else {
                return null;
            }
        }

        return $document;
    }
}
