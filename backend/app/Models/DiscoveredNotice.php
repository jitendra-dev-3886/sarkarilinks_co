<?php

namespace App\Models;

use App\Domain\Content\Content;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DiscoveredNotice extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'verification_evidence' => 'array',
            'missing_fields' => 'array',
            'application_start_date' => 'immutable_date',
            'application_closing_date' => 'immutable_date',
            'exam_date' => 'immutable_date',
            'result_date' => 'immutable_date',
            'admit_card_date' => 'immutable_date',
            'verified_at' => 'immutable_datetime',
            'discovered_at' => 'immutable_datetime',
        ];
    }

    public function source(): BelongsTo
    {
        return $this->belongsTo(NoticeSource::class, 'notice_source_id');
    }

    public function content(): BelongsTo
    {
        return $this->belongsTo(Content::class, 'content_id');
    }

    public function verifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }

    public function isOfficiallyVerified(): bool
    {
        return $this->verification_status === 'verified'
            && ! empty($this->official_url)
            && $this->verified_at !== null;
    }
}
