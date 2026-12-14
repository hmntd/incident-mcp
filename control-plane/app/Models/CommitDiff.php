<?php

namespace App\Models;

use App\Casts\PgTextArray;
use App\Casts\PgVector;
use Illuminate\Database\Eloquent\Model;

class CommitDiff extends Model
{
    protected $table = 'commit_diffs';

    protected $primaryKey = 'sha';

    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = false;

    protected $fillable = [
        'sha',
        'repo',
        'author',
        'message',
        'changed_files',
        'diff_summary',
        'committed_at',
        'embedding',
    ];

    protected function casts(): array
    {
        return [
            'changed_files' => PgTextArray::class,
            'committed_at' => 'datetime',
            'embedding' => PgVector::class,
        ];
    }
}
