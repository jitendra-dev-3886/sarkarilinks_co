<?php

namespace App\Services\Notices;

use App\Models\DiscoveredNotice;

class NoticeDeduplicationService
{
    public function normalizeTitle(string $title): string
    {
        $clean = strtolower(trim($title));
        $clean = (string) preg_replace('/[^a-z0-9\s]+/i', ' ', $clean);

        return trim((string) preg_replace('/\s+/', ' ', $clean));
    }

    public function hash(string $normalizedUrl, ?string $advertisementNumber, string $normalizedTitle): string
    {
        $key = $advertisementNumber
            ? 'adv:'.strtolower(trim($advertisementNumber))
            : 'url:'.$normalizedUrl.'|'.$normalizedTitle;

        return hash('sha256', $key);
    }

    public function findPossibleDuplicate(string $normalizedTitle, ?string $organization, string $category, ?string $excludeHash = null): ?DiscoveredNotice
    {
        $query = DiscoveredNotice::query()
            ->where('category', $category)
            ->where('normalized_title', $normalizedTitle);
        if ($organization) {
            $query->where('organization', $organization);
        }
        if ($excludeHash) {
            $query->where('dedupe_hash', '!=', $excludeHash);
        }

        return $query->first();
    }
}
