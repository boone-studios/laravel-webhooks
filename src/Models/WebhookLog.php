<?php

namespace BooneStudios\Webhooks\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WebhookLog extends Model
{
    use HasUlids, MassPrunable;

    public const STATUS_FAILED = 'failed';

    public const STATUS_PENDING = 'pending';

    public const STATUS_PERMANENT_FAILURE = 'permanent_failure';

    public const STATUS_SUCCESS = 'success';

    /**
     * @var array<string>|bool
     */
    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'delivered_at' => 'datetime',
            'retried_at' => 'datetime',
        ];
    }

    public function prunable(): Builder
    {
        return static::query()
            ->whereIn('status', ['success', 'failed', 'permanent_failure'])
            ->where(function ($query) {
                $query->where(function ($q) {
                    $q->where('status', 'success')->where('created_at', '<=', now()->subDays(30));
                })->orWhere(function ($q) {
                    $q->whereIn('status', ['failed', 'permanent_failure'])->where('created_at', '<=', now()->subDays(90));
                });
            });
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopePermanentFailures(Builder $query): Builder
    {
        return $query->where('status', 'permanent_failure');
    }

    public function webhookEndpoint(): BelongsTo
    {
        return $this->belongsTo(WebhookEndpoint::class);
    }
}
