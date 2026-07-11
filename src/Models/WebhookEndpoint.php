<?php

namespace BooneStudios\Webhooks\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class WebhookEndpoint extends Model
{
    use HasUlids;

    /**
     * The attributes that aren't mass assignable.
     *
     * @var array<string>|bool
     */
    protected $guarded = [];

    /**
     * Get the attribute casts that should be applied.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'events' => 'array',
            'is_enabled' => 'boolean',
        ];
    }

    /**
     * Generate and persist a fresh signing secret for this endpoint.
     *
     * @return void
     */
    public function generateSecret(): void
    {
        $this->secret = Str::random(64);
        $this->save();
    }

    /**
     * Get the delivery logs recorded against this endpoint.
     *
     * @return \Illuminate\Database\Eloquent\Relations\HasMany<WebhookLog, $this>
     */
    public function logs(): HasMany
    {
        return $this->hasMany(WebhookLog::class);
    }

    /**
     * Scope a query to only include enabled endpoints.
     *
     * @param  \Illuminate\Database\Eloquent\Builder<self>  $query
     * @return \Illuminate\Database\Eloquent\Builder<self>
     */
    public function scopeEnabled(Builder $query): Builder
    {
        return $query->where('is_enabled', true);
    }

    /**
     * Determine whether this endpoint is subscribed to the given event.
     *
     * @param  string  $event  The event name to check.
     * @return bool
     */
    public function subscribesTo(string $event): bool
    {
        return in_array($event, $this->events ?? [], true);
    }
}
