<?php

namespace Tests\Unit\Upnp;

use App\Domain\DlnaServer\SearchCriteria;
use App\Domain\DlnaServer\SearchSyntax;
use App\Domain\DlnaServer\SortCriteria;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class SearchCriteriaTest extends TestCase
{
    public function test_star_and_empty_match_everything(): void
    {
        $this->assertSame(['all'], SearchCriteria::parse('*'));
        $this->assertSame(['all'], SearchCriteria::parse('  '));
    }

    public function test_a_class_and_a_group_of_alternatives(): void
    {
        $tree = SearchCriteria::parse('upnp:class derivedfrom "object.item.audioItem" and (dc:title contains "yel" or upnp:artist contains "yel")');

        $this->assertSame('and', $tree[0]);
        $this->assertSame(['rel', 'upnp:class', 'derivedfrom', 'object.item.audioItem'], $tree[1]);
        $this->assertSame('or', $tree[2][0]);
        $this->assertSame(['rel', 'dc:title', 'contains', 'yel'], $tree[2][1]);
        $this->assertSame('object.item.audioItem', SearchCriteria::classOf($tree));
    }

    public function test_and_binds_left_to_right_and_strings_unescape(): void
    {
        $tree = SearchCriteria::parse('dc:title = "a \"quoted\" word" and upnp:album != "x" or upnp:genre exists true');

        $this->assertSame('or', $tree[0]);
        $this->assertSame('and', $tree[1][0]);
        $this->assertSame('a "quoted" word', $tree[1][1][3]);
        $this->assertSame(['rel', 'upnp:genre', 'exists', 'true'], $tree[2]);
    }

    #[DataProvider('broken')]
    public function test_what_it_cannot_read_is_a_syntax_error(string $criteria): void
    {
        $this->expectException(SearchSyntax::class);

        SearchCriteria::parse($criteria);
    }

    public static function broken(): array
    {
        return [['dc:title contains'], ['dc:title contains x'], ['dc:title matches "x"'], ['(dc:title = "x"'], ['dc:title = "x" and'], ['dc:title = "x'], ['dc:title = "x" )']];
    }

    public function test_sort_criteria(): void
    {
        $this->assertSame([['dc:title', 'asc'], ['upnp:artist', 'desc']], SortCriteria::parse('+dc:title,-upnp:artist'));
        $this->assertSame([], SortCriteria::parse(''));

        $this->expectException(SearchSyntax::class);
        SortCriteria::parse('+dc:size');
    }
}
