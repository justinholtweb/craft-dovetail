<?php

declare(strict_types=1);

namespace JustinHoltWeb\Dovetail\Services;

use CraftCms\Cms\Support\Str;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use JustinHoltWeb\Dovetail\Contract\Change;
use JustinHoltWeb\Dovetail\Contract\Contract;
use JustinHoltWeb\Dovetail\Contract\ContractDiffer;
use JustinHoltWeb\Dovetail\Plugin;
use Throwable;

use function CraftCms\Cms\currentUser;

/**
 * The published contract, its history, and the draft built from the live content model.
 *
 * Bound as a scoped service, so the draft and published contract are read once per request (or
 * queue job) unless a caller asks for a fresh build.
 */
class Contracts
{
    public const string TABLE = 'dovetail_contracts';

    private ?Contract $published = null;

    private bool $publishedLoaded = false;

    private ?Contract $draft = null;

    public function __construct(
        private readonly ContractBuilder $builder,
    ) {}

    /** The contract currently published, or null before the first publish. */
    public function published(bool $refresh = false): ?Contract
    {
        if (! $this->publishedLoaded || $refresh) {
            $this->publishedLoaded = true;
            $this->published = null;
            $json = DB::table(self::TABLE)->orderByDesc('id')->limit(1)->value('contract');

            if (is_string($json) && $json !== '') {
                try {
                    $this->published = Contract::fromJson($json);
                } catch (Throwable $e) {
                    Log::error('Dovetail couldn’t read the published contract: '.$e->getMessage());
                }
            }
        }

        return $this->published;
    }

    /** The contract the live content model would publish, given the current settings. */
    public function draft(bool $refresh = false): Contract
    {
        if ($this->draft === null || $refresh) {
            $settings = Plugin::settings();
            $this->draft = $this->builder->build($settings->sectionHandles(), $settings->publishAssets);
        }

        return $this->draft;
    }

    /**
     * What publishing the draft would change, graded.
     *
     * @param  bool  $refresh  Rebuild the draft rather than reuse this request's.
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
        $now = now()->utc()->format('Y-m-d H:i:s');

        $id = DB::table(self::TABLE)->insertGetId([
            'hash' => $contract->hash(),
            'contract' => $contract->toJson(),
            'note' => $note,
            'publishedById' => currentUser()?->getAuthIdentifier(),
            'dateCreated' => $now,
            'dateUpdated' => $now,
            'uid' => Str::uuid()->toString(),
        ]);

        $this->published = $contract;
        $this->publishedLoaded = true;

        return (int) $id;
    }

    /**
     * @return list<array{id: int, hash: string, note: ?string, publishedById: ?int, dateCreated: string}>
     */
    public function history(int $limit = 50): array
    {
        return DB::table(self::TABLE)
            ->select(['id', 'hash', 'note', 'publishedById', 'dateCreated'])
            ->orderByDesc('id')
            ->limit($limit)
            ->get()
            ->map(static fn (object $row) => [
                'id' => (int) $row->id,
                'hash' => (string) $row->hash,
                'note' => $row->note !== null ? (string) $row->note : null,
                'publishedById' => $row->publishedById !== null ? (int) $row->publishedById : null,
                'dateCreated' => (string) $row->dateCreated,
            ])
            ->values()
            ->all();
    }

    public function byId(int $id): ?Contract
    {
        $json = DB::table(self::TABLE)->where('id', $id)->value('contract');

        return is_string($json) ? Contract::fromJson($json) : null;
    }

    public static function now(): string
    {
        return new DateTimeImmutable('now', new DateTimeZone('UTC'))->format(DATE_ATOM);
    }
}
