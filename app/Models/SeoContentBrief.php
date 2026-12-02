<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class SeoContentBrief extends Model
{
    protected $guarded = [];

    protected static function booted()
    {
        static::creating(function ($brief) {
            if (! $brief->user_id) {
                $brief->user_id = $brief->keyword_group_id
                    ? SeoKeywordGroup::whereKey($brief->keyword_group_id)->value('user_id')
                    : auth()->id();
            }
        });
    }

    public function group()
    {
        return $this->belongsTo(SeoKeywordGroup::class, 'keyword_group_id');
    }

    public function draft()
    {
        return $this->hasOne(SeoContentDraft::class, 'brief_id');
    }

    public function scopeAwaitingGeneration(Builder $query, GscSite $site): Builder
    {
        return $query->where('user_id', $site->user_id)->whereHas('group', fn (Builder $group) => $group
            ->where('site_id', $site->id)->whereIn('status', ['new', 'brief_generated']))
            ->where('status', 'draft')->whereDoesntHave('draft');
    }
}
