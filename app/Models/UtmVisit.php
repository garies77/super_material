<?php

namespace App\Models;

use Database\Factories\UtmVisitFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Kunjungan halaman ber-utm_source (tanpa IP; bot tidak dicatat). Lihat UtmTracker. */
class UtmVisit extends Model
{
    /** @use HasFactory<UtmVisitFactory> */
    use HasFactory;

    public const UPDATED_AT = null;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
