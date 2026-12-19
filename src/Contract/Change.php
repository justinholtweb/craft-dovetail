<?php

namespace JustinHoltWeb\Dovetail\Contract;

/**
 * One difference between two contracts, graded by what it does to code built on the older one.
 */
final class Change
{
    /** Code built on the old contract stops compiling or reads the wrong data. */
    public const BREAKING = 'breaking';

    /** Something new appears; old code keeps working and simply doesn't see it. */
    public const ADDITIVE = 'additive';

    /** Only labels or instructions moved; generated doc comments change, nothing else does. */
    public const COSMETIC = 'cosmetic';

    public function __construct(
        public readonly string $severity,
        public readonly string $type,
        public readonly ?string $field,
        public readonly string $message,
        public readonly bool $rebuildsTable = false,
    ) {
    }

    public function toArray(): array
    {
        return [
            'severity' => $this->severity,
            'type' => $this->type,
            'field' => $this->field,
            'message' => $this->message,
            'rebuildsTable' => $this->rebuildsTable,
        ];
    }
}
