<?php

namespace justinholtweb\dovetail\tests\unit;

use justinholtweb\dovetail\contract\Change;
use justinholtweb\dovetail\contract\Contract;
use justinholtweb\dovetail\contract\ContractDiffer;
use PHPUnit\Framework\TestCase;

class ContractDifferTest extends TestCase
{
    private function fixture(): Contract
    {
        return require __DIR__ . '/../fixtures/contract.php';
    }

    /** @param callable(array): array $edit */
    private function edited(callable $edit): Contract
    {
        return Contract::fromArray($edit($this->fixture()->toArray()));
    }

    private function typeIndex(array $data, string $key): int
    {
        foreach ($data['types'] as $i => $type) {
            if ($type['key'] === $key) {
                return $i;
            }
        }
        $this->fail("no type {$key}");
    }

    public function testIdenticalContractsHaveNoChanges(): void
    {
        $this->assertSame([], ContractDiffer::compare($this->fixture(), $this->fixture()));
        $this->assertSame([], ContractDiffer::tablesToRebuild($this->fixture(), $this->fixture()));
        $this->assertSame([], ContractDiffer::tablesToDrop($this->fixture(), $this->fixture()));
    }

    public function testFirstPublishIsAllAdditive(): void
    {
        $changes = ContractDiffer::compare(Contract::empty('craft_'), $this->fixture());
        $tally = ContractDiffer::tally($changes);

        $this->assertSame(0, $tally['breaking']);
        $this->assertSame(5, $tally['additive']);
        $this->assertSame(['assets', 'blog.article', 'pages.page'], ContractDiffer::tablesToRebuild(Contract::empty('craft_'), $this->fixture()));
    }

    public function testAddedFieldIsAdditiveAndRebuildsOnlyItsTable(): void
    {
        $new = $this->edited(function(array $d) {
            $i = $this->typeIndex($d, 'pages.page');
            $d['types'][$i]['fields'][] = ['handle' => 'intro', 'column' => 'intro', 'kind' => 'text'];
            return $d;
        });

        $changes = ContractDiffer::compare($this->fixture(), $new);
        $this->assertCount(1, $changes);
        $this->assertSame(Change::ADDITIVE, $changes[0]->severity);
        $this->assertSame('intro', $changes[0]->field);
        $this->assertTrue($changes[0]->rebuildsTable);
        $this->assertSame(['pages.page'], ContractDiffer::tablesToRebuild($this->fixture(), $new));
    }

    public function testRemovedFieldAndKindChangeAreBreaking(): void
    {
        $new = $this->edited(function(array $d) {
            $i = $this->typeIndex($d, 'blog.article');
            $d['types'][$i]['fields'] = array_values(array_filter($d['types'][$i]['fields'], fn($f) => $f['handle'] !== 'summary'));
            foreach ($d['types'][$i]['fields'] as &$f) {
                if ($f['handle'] === 'rating') {
                    $f['kind'] = 'integer';
                }
            }
            return $d;
        });

        $changes = ContractDiffer::compare($this->fixture(), $new);
        $byField = [];
        foreach ($changes as $c) {
            $byField[$c->field] = $c->severity;
        }

        $this->assertSame(Change::BREAKING, $byField['summary']);
        $this->assertSame(Change::BREAKING, $byField['rating']);
    }

    public function testLabelChangesAreCosmeticAndRebuildNothing(): void
    {
        $new = $this->edited(function(array $d) {
            $i = $this->typeIndex($d, 'blog.article');
            $d['types'][$i]['fields'][0]['label'] = 'Teaser';
            return $d;
        });

        $changes = ContractDiffer::compare($this->fixture(), $new);
        $this->assertCount(1, $changes);
        $this->assertSame(Change::COSMETIC, $changes[0]->severity);
        $this->assertSame([], ContractDiffer::tablesToRebuild($this->fixture(), $new));
    }

    public function testBlockTypesAddedAndRemoved(): void
    {
        $new = $this->edited(function(array $d) {
            $i = $this->typeIndex($d, 'blog.article');
            foreach ($d['types'][$i]['fields'] as &$f) {
                if ($f['handle'] === 'body') {
                    $f['blocks'] = ['block:text'];
                }
            }
            return $d;
        });

        $changes = ContractDiffer::compare($this->fixture(), $new);
        $this->assertSame(Change::BREAKING, $changes[0]->severity);
        $this->assertStringContainsString('block:gallery', $changes[0]->message);
        $this->assertSame([], ContractDiffer::tablesToRebuild($this->fixture(), $new), 'block lists live inside JSON');
    }

    public function testRemovedTypeDropsItsTable(): void
    {
        $new = $this->edited(function(array $d) {
            array_splice($d['types'], $this->typeIndex($d, 'pages.page'), 1);
            return $d;
        });

        $this->assertSame(['craft_dovetail_pages'], ContractDiffer::tablesToDrop($this->fixture(), $new));
        $tally = ContractDiffer::tally(ContractDiffer::compare($this->fixture(), $new));
        $this->assertSame(1, $tally['breaking']);
    }

    public function testPrefixChangeRebuildsEverything(): void
    {
        $new = $this->edited(function(array $d) {
            $d['tablePrefix'] = 'cms_';
            return $d;
        });

        $this->assertCount(3, ContractDiffer::tablesToRebuild($this->fixture(), $new));
        $this->assertCount(3, ContractDiffer::tablesToDrop($this->fixture(), $new));
    }
}
