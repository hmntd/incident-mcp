<?php

namespace App\Models;

use App\Casts\PgVector;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Postmortem extends Model
{
    use HasUuids;

    public const UPDATED_AT = null;

    protected $table = 'postmortems';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'episode_id',
        'service_name',
        'title',
        'symptoms',
        'root_cause',
        'resolution',
        'embedding',
    ];

    protected function casts(): array
    {
        return [
            'embedding' => PgVector::class,
            'created_at' => 'datetime',
        ];
    }

    public function episode(): BelongsTo
    {
        return $this->belongsTo(IncidentEpisode::class, 'episode_id');
    }
}
