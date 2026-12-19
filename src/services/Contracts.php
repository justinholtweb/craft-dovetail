<?php

namespace justinholtweb\dovetail\services;

use Craft;
use craft\db\Query;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use DateTimeImmutable;
use DateTimeZone;
use justinholtweb\dovetail\contract\Change;
use justinholtweb\dovetail\contract\Contract;
use justinholtweb\dovetail\contract\ContractDiffer;
use justinholtweb\dovetail\Plugin;
use Throwable;
use yii\base\Component;

/**
 * The published contract, its history, and the draft built from the live content model.
 */
class Contracts extends Component
{
    public const TABLE = '{{%dovetail_contracts}}';

    private ?Contract $published = null;
    private bool $publishedLoaded = false;
    private ?Contract $draft = null;

    /** The contract currently published, or null before the first publish. */
    public function published(): ?Contract
    {
        if (!$this->publishedLoaded) {
            $this->publishedLoaded = true;
            $json = (new Query())
                ->select('contract')
                ->from(self::TABLE)
                ->orderBy(['id' => SORT_DESC])
                ->limit(1)
                ->scalar();

            if (is_string($json) && $json !== '') {
                try {
                    $this->published = Contract::fromJson($json);
                } catch (Throwable $e) {
                    Craft::error('Dovetail couldn’t read the published contract: ' . $e->getMessage(), Plugin::LOG_CATEGORY);
                }
            }
        }

        return $this->published;
    }

    /** The contract the live content model would publish, given the current settings. */
    public function draft(bool $refresh = false): Contract
    {
        if ($this->draft === null || $refresh) {
            $settings = Plugin::getInstance()->getSettings();
            $this->draft = Plugin::getInstance()->builder->build(
                ContractBuilder::configuredSections(),
                $settings->publishAssets,
            );
        }

        return $this->draft;
    }

    /**
     * What publishing the draft would change, graded.
     *
     * @param bool $refresh Rebuild the draft rather than reuse this request's.
     * @return list<Change>
     */
    public function pendingChanges(bool $refresh = false): array
    {
        $draft = $this->draft($refresh);

        return ContractDiffer::compare($this->published() ?? Contract::empty($draft->tablePrefix), $draft);
    }

    /**
     * Whether the live model has moved on from the published contract. The draft is built once
     * per request; pass `$refresh` in a long-running process that changes the model as it goes.
     */
    public function isDrifted(bool $refresh = false): bool
    {
        return $this->published() === null || $this->pendingChanges($refresh) !== [];
    }

    /**
     * Records a newly published contract.
     */
    public function record(Contract $contract, ?string $note = null): int
    {
        $user = Craft::$app->has('user', true) ? Craft::$app->getUser()->getIdentity() : null;

        Craft::$app->getDb()->createCommand()->insert(self::TABLE, [
            'hash' => $contract->hash(),
            'contract' => $contract->toJson(),
            'note' => $note,
            'publishedById' => $user?->id,
            'dateCreated' => Db::prepareDateForDb(new DateTimeImmutable()),
            'dateUpdated' => Db::prepareDateForDb(new DateTimeImmutable()),
            'uid' => StringHelper::UUID(),
        ])->execute();

        $this->published = $contract;
        $this->publishedLoaded = true;

        return (int)Craft::$app->getDb()->getLastInsertID();
    }

    /**
     * @return list<array{id: int, hash: string, note: ?string, publishedById: ?int, dateCreated: string}>
     */
    public function history(int $limit = 50): array
    {
        return array_map(static fn(array $row) => [
            'id' => (int)$row['id'],
            'hash' => (string)$row['hash'],
            'note' => $row['note'],
            'publishedById' => $row['publishedById'] !== null ? (int)$row['publishedById'] : null,
            'dateCreated' => (string)$row['dateCreated'],
        ], (new Query())
            ->select(['id', 'hash', 'note', 'publishedById', 'dateCreated'])
            ->from(self::TABLE)
            ->orderBy(['id' => SORT_DESC])
            ->limit($limit)
            ->all());
    }

    public function byId(int $id): ?Contract
    {
        $json = (new Query())->select('contract')->from(self::TABLE)->where(['id' => $id])->scalar();

        return is_string($json) ? Contract::fromJson($json) : null;
    }

    public static function now(): string
    {
        return (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format(DATE_ATOM);
    }
}
