<?php

declare(strict_types=1);

namespace Montelibero\BSN;

final class CouncilSnapshot
{
    public const TTL = 259200;

    public static function withAge(array $snapshot): array
    {
        $fetched_at = (int) ($snapshot['fetched_at'] ?? 0);
        $age = $fetched_at > 0 ? max(0, time() - $fetched_at) : null;
        $snapshot['age_seconds'] = $age;
        $snapshot['is_fresh'] = $age !== null && $age < 60;
        $snapshot['is_stale_cache'] = $age !== null && $age >= 86400;

        return $snapshot;
    }
}
