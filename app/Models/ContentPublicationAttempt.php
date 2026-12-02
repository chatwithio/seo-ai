<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class ContentPublicationAttempt extends Model
{
    protected $guarded = [];

    protected $casts = [
        'content_version' => 'integer',
        'attempted_at' => 'datetime',
        'succeeded_at' => 'datetime',
    ];

    public function scopeBlockingCustomerRecovery(Builder $query, bool $allowSuccessfulChannels = false): Builder
    {
        return $query->where(fn (Builder $attempt) => $attempt->whereIn('status', $allowSuccessfulChannels ? ['processing'] : ['processing', 'succeeded'])
            ->orWhere(fn (Builder $failure) => $failure->where('status', 'failed')->whereNull('customer_action_reason')));
    }

    public function draft()
    {
        return $this->belongsTo(SeoContentDraft::class, 'seo_content_draft_id');
    }

    public function site()
    {
        return $this->belongsTo(GscSite::class, 'site_id');
    }
}
