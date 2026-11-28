<?php

namespace App\Domain\DlnaServer;

/** The UPnP `SortCriteria` string (`+dc:title,-upnp:artist`) as [property, 'asc'|'desc'] pairs. */
final class SortCriteria
{
    /** What `GetSortCapabilities` announces and `parse` accepts. */
    public const PROPERTIES = ['dc:title', 'upnp:artist', 'upnp:album', 'dc:date'];

    /**
     * @return list<array{0: string, 1: string}>
     *
     * @throws SearchSyntax a property that cannot be sorted on (SOAP error 709)
     */
    public static function parse(string $criteria): array
    {
        $sort = [];
        foreach (array_filter(array_map('trim', explode(',', $criteria))) as $part) {
            $direction = $part[0] === '-' ? 'desc' : 'asc';
            $property = ltrim($part, '+-');
            if (!in_array($property, self::PROPERTIES, true)) {
                throw new SearchSyntax('Cannot sort on '.$property);
            }
            $sort[] = [$property, $direction];
        }

        return $sort;
    }
}
