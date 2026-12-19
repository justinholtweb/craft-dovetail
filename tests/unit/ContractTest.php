<?php

namespace justinholtweb\dovetail\tests\unit;

use InvalidArgumentException;
use justinholtweb\dovetail\contract\Contract;
use justinholtweb\dovetail\contract\FieldDef;
use justinholtweb\dovetail\contract\Kind;
use justinholtweb\dovetail\contract\TableSchema;
use justinholtweb\dovetail\contract\TypeDef;
use PHPUnit\Framework\TestCase;

class ContractTest extends TestCase
{
    private function fixture(): Contract
    {
        return require __DIR__ . '/../fixtures/contract.php';
    }

    public function testJsonRoundTrip(): void
    {
        $contract = $this->fixture();
        $again = Contract::fromJson($contract->toJson());

        $this->assertSame($contract->toArray(), $again->toArray());
        $this->assertSame($contract->hash(), $again->hash());
    }

    public function testHashIgnoresLabelsButNotShape(): void
    {
        $contract = $this->fixture();
        $data = $contract->toArray();

        $relabelled = $data;
        $relabelled['types'][1]['label'] = 'Something else';
        $relabelled['types'][1]['fields'][0]['label'] = 'Renamed';
        $relabelled['types'][1]['fields'][0]['instructions'] = 'New help text';
        // Craft 6 renames every field class; the kind is what generated code depends on.
        $relabelled['types'][1]['fields'][0]['craftType'] = 'CraftCms\\Cms\\Field\\PlainText';
        $this->assertSame($contract->hash(), Contract::fromArray($relabelled)->hash());

        $reshaped = $data;
        $reshaped['types'][1]['fields'][0]['kind'] = Kind::RICH_TEXT;
        $this->assertNotSame($contract->hash(), Contract::fromArray($reshaped)->hash());

        $published = $contract->withPublishedAt('2030-01-01T00:00:00+00:00');
        $this->assertSame($contract->hash(), $published->hash(), 'publishing time is not part of the shape');
    }

    public function testRejectsAnotherFormat(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Contract::fromArray(['dovetail' => 99, 'types' => []]);
    }

    public function testTypeLookups(): void
    {
        $contract = $this->fixture();

        $this->assertSame('BlogArticle', $contract->typeFor('blog', 'article')?->name);
        $this->assertSame('Asset', $contract->assetType()?->name);
        $this->assertCount(3, $contract->tableTypes());
        $this->assertCount(2, $contract->blockTypes());
        $this->assertSame('craft_dovetail_blog_article', $contract->tableName($contract->types['blog.article']));
        $this->assertNull($contract->tableName($contract->types['block:text']));
    }

    public function testBlocksCantOwnTables(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new TypeDef('block:x', TypeDef::ROLE_BLOCK, 'XBlock', 'dovetail_x');
    }

    public function testUnknownKindIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new FieldDef('x', 'x', 'colour');
    }

    public function testTableColumns(): void
    {
        $type = $this->fixture()->types['blog.article'];
        $columns = array_column(TableSchema::columns($type), null, 'name');

        $this->assertSame('pk', $columns['id']['type']);
        $this->assertSame(TableSchema::JSON, $columns['body']['type']);
        $this->assertFalse($columns['body']['nullable'], 'lists are never null');
        $this->assertSame(TableSchema::BOOLEAN, $columns['featured']['type']);
        $this->assertFalse($columns['featured']['nullable']);
        $this->assertSame(TableSchema::DATETIME, $columns['event_date']['type']);
        $this->assertTrue($columns['event_date']['nullable']);
        $this->assertSame(TableSchema::BIGINT, $columns['reading_time']['type']);
        $this->assertSame(TableSchema::DOUBLE, $columns['rating']['type']);
        $this->assertSame(TableSchema::JSON, $columns['price']['type']);
        $this->assertTrue($columns['price']['nullable']);
    }
}
