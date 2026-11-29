<?php

namespace App\Models;

use App\Enums\TradeDirection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Named TradeRoute (table trade_routes) so it never clashes with the Route facade.
 */
class TradeRoute extends Model
{
    protected $fillable = [
        'origin_iso2',
        'destination_iso2',
        'border_post',
        'supported',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'supported' => 'boolean',
        ];
    }

    public function origin(): BelongsTo
    {
        return $this->belongsTo(Country::class, 'origin_iso2', 'iso2');
    }

    public function destination(): BelongsTo
    {
        return $this->belongsTo(Country::class, 'destination_iso2', 'iso2');
    }

    /** Import if the route ends in the home country, export if it starts there, else null. */
    public function direction(): ?TradeDirection
    {
        return TradeDirection::forRoute($this);
    }

    /**
     * The route as the trader screens and the API show it.
     *
     * @return array<string, mixed>
     */
    public function toPublicArray(): array
    {
        return [
            'id' => $this->id,
            'direction' => $this->direction()?->value,
            'origin' => ['iso2' => $this->origin_iso2, 'name' => $this->origin->name],
            'destination' => ['iso2' => $this->destination_iso2, 'name' => $this->destination->name],
            'border_post' => $this->border_post,
        ];
    }

    public function scopeSupported(Builder $query): Builder
    {
        return $query->where($query->qualifyColumn('supported'), true);
    }
}
