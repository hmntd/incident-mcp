<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class IncidentEpisode extends Model
{
    use HasUuids;

    public const STATUS_OPEN = 'open';

    public const STATUS_TRIAGING = 'triaging';

    public const STATUS_MITIGATED = 'mitigated';

    public const STATUS_RESOLVED = 'resolved';

    public const ACTIVE_STATUSES = [
        self::STATUS_OPEN,
        self::STATUS_TRIAGING,
    ];

    protected $table = 'incident_episodes';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'service_name',
        'fingerprint',
        'status',
        'title',
        'occurrence_count',
        'first_seen_at',
        'last_seen_at',
        'suspected_commit',
        'root_cause_report',
        'mitigation_pr_url',
        'tokens_consumed',
    ];

    protected function casts(): array
    {
        return [
            'occurrence_count' => 'integer',
            'tokens_consumed' => 'integer',
            'first_seen_at' => 'datetime',
            'last_seen_at' => 'datetime',
        ];
    }

    public function postmortems(): HasMany
    {
        return $this->hasMany(Postmortem::class, 'episode_id');
    }

    public function suspectedCommitRecord(): BelongsTo
    {
        return $this->belongsTo(CommitDiff::class, 'suspected_commit', 'sha');
    }

    public function decodedReport(): ?array
    {
        if (! is_string($this->root_cause_report) || trim($this->root_cause_report) === '') {
            return null;
        }

        $decoded = json_decode($this->root_cause_report, true);

        return is_array($decoded) ? $decoded : null;
    }
}
