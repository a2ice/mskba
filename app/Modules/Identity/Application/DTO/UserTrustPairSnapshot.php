<?php

namespace App\Modules\Identity\Application\DTO;

/** Internal storage facts, not an authorization decision. */
final readonly class UserTrustPairSnapshot
{
    public function __construct(
        public int $ownerId,
        public int $trustedId,
        public bool $hasRecordedConnection,
        public bool $hasRemoval,
        public bool $hasBlock,
    ) {}
}
