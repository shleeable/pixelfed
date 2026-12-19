<?php

use App\Models\Notification;
use App\Models\Profile;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(LazilyRefreshDatabase::class);

/*
|--------------------------------------------------------------------------
| notifications:prune-old command
|--------------------------------------------------------------------------
|
| The command must prune stale notification rows in batches on every
| supported database driver (mysql, mariadb, pgsql, sqlite). It therefore
| must not rely on MySQL-only SQL constructs such as backtick-quoted
| identifiers or `DELETE ... ORDER BY ... LIMIT`, which PostgreSQL rejects.
|
*/

it('deletes notifications older than the retention cutoff and keeps the rest', function () {
    $profile = Profile::factory()->create();

    $old = Notification::factory()->create([
        'profile_id' => $profile->id,
        'actor_id' => $profile->id,
        'created_at' => now()->subMonths(20),
    ]);
    $older = Notification::factory()->create([
        'profile_id' => $profile->id,
        'actor_id' => $profile->id,
        'created_at' => now()->subMonths(30),
    ]);
    $recent = Notification::factory()->create([
        'profile_id' => $profile->id,
        'actor_id' => $profile->id,
        'created_at' => now()->subMonths(2),
    ]);

    $this->artisan('notifications:prune-old')
        ->expectsOutputToContain('Finished. Deleted 2 notifications.')
        ->assertExitCode(0);

    // Rows are hard-deleted (gone even with soft-delete scope disabled).
    expect(Notification::withTrashed()->find($old->id))->toBeNull()
        ->and(Notification::withTrashed()->find($older->id))->toBeNull()
        ->and(Notification::withTrashed()->find($recent->id))->not->toBeNull();
});

it('processes more rows than the batch size across multiple iterations', function () {
    $profile = Profile::factory()->create();

    // Default batch floor is 100; create 250 stale rows so the loop must run
    // at least three iterations (100 + 100 + 50) and then terminate cleanly.
    Notification::factory()->count(250)->create([
        'profile_id' => $profile->id,
        'actor_id' => $profile->id,
        'created_at' => now()->subMonths(20),
    ]);

    $this->artisan('notifications:prune-old')
        ->expectsOutputToContain('Finished. Deleted 250 notifications.')
        ->assertExitCode(0);

    expect(Notification::count())->toBe(0);
});

it('issues portable SQL with no MySQL-only constructs', function () {
    $profile = Profile::factory()->create();
    Notification::factory()->create([
        'profile_id' => $profile->id,
        'actor_id' => $profile->id,
        'created_at' => now()->subMonths(20),
    ]);

    DB::enableQueryLog();
    $this->artisan('notifications:prune-old')->assertExitCode(0);
    $queries = array_column(DB::getQueryLog(), 'query');

    expect($queries)->not->toBeEmpty();

    foreach ($queries as $sql) {
        // Backtick identifier quoting is MySQL/MariaDB-only and rejected by
        // PostgreSQL (the SQL standard / Postgres use double quotes).
        expect($sql)->not->toContain('`');
    }

    foreach ($queries as $sql) {
        if (stripos($sql, 'delete') === false) {
            continue;
        }
        // `DELETE ... ORDER BY ... LIMIT` is not part of PostgreSQL's grammar
        // (nor the SQL standard); only MySQL/MariaDB accept it on a DELETE.
        expect($sql)->not->toContain('order by');
        expect($sql)->not->toContain('limit');
    }
});
