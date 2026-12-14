<?php

namespace Tests\Unit;

use App\Casts\PgTextArray;
use App\Casts\PgVector;
use App\Models\CommitDiff;
use Tests\TestCase;

class PgCastsTest extends TestCase
{
    public function test_pg_vector_cast_serializes_and_parses_vectors(): void
    {
        $cast = new PgVector;
        $model = new CommitDiff;

        $this->assertNull($cast->set($model, 'embedding', null, []));
        $this->assertNull($cast->get($model, 'embedding', null, []));

        $encoded = $cast->set($model, 'embedding', [0.1, 0.25, -0.5], []);
        $this->assertSame('[0.1,0.25,-0.5]', $encoded);

        $decoded = $cast->get($model, 'embedding', $encoded, []);
        $this->assertSame([0.1, 0.25, -0.5], $decoded);
    }

    public function test_pg_text_array_cast_handles_pgsql_and_json_formats(): void
    {
        $cast = new PgTextArray;
        $model = new CommitDiff;

        $this->assertSame(['src/a.php', 'src/b "quoted".php'], $cast->get($model, 'changed_files', '{"src/a.php","src/b \"quoted\".php"}', []));
        $this->assertSame(['a.ts', 'b.ts'], $cast->get($model, 'changed_files', '["a.ts","b.ts"]', []));
        $this->assertSame([], $cast->get($model, 'changed_files', '{}', []));

        config()->set('database.default', 'pgsql');
        $this->assertSame('{"src/db.ts","config/pool.json"}', $cast->set($model, 'changed_files', ['src/db.ts', 'config/pool.json'], []));

        config()->set('database.default', 'sqlite');
        $this->assertSame('["src\\/db.ts"]', $cast->set($model, 'changed_files', ['src/db.ts'], []));
    }
}
