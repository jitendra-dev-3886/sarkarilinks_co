<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class NoticeSource extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'configuration' => 'array',
            'last_fetched_at' => 'immutable_datetime',
            'last_success_at' => 'immutable_datetime',
        ];
    }

    public function discoveredNotices(): HasMany
    {
        return $this->hasMany(DiscoveredNotice::class);
    }

    public function fetchLogs(): HasMany
    {
        return $this->hasMany(NoticeFetchLog::class);
    }

    public function isPermittedForFetch(): bool
    {
        return $this->is_active
            && $this->permission_status === 'approved'
            && $this->robots_status === 'allowed';
    }

    public function ineligibilityReason(): ?string
    {
        if (! $this->is_active) {
            return 'Source is inactive';
        }
        if ($this->permission_status !== 'approved') {
            return 'Permission status is '.$this->permission_status;
        }
        if ($this->robots_status !== 'allowed') {
            return 'Robots status is '.$this->robots_status;
        }

        return null;
    }
}
