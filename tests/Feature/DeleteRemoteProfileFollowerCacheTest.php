<?php

use App\Jobs\DeletePipeline\DeleteRemoteProfilePipeline;
use App\Models\Follower;
use App\Models\Profile;
use App\Services\FollowerService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Queue;

uses(LazilyRefreshDatabase::class);

/*
|--------------------------------------------------------------------------
| Deleting a remote profile must evict it from follower/following caches
|--------------------------------------------------------------------------
|
| The delete pipeline removed Follower rows with a bulk query-builder
| ->delete(), which never hydrates models and so skips FollowerObserver,
| meaning FollowerService::remove() never ran. The deleted remote actor
| stayed in every affected local user's Redis follow-graph zsets — the
| zsets backing FollowerService::following()/followers()/follows() that
| have no TTL — leaving ghost entries that inflate counts, render blank
| rows in follower/following lists, and keep follows() answering true
| for the deleted actor indefinitely. Per-row deletes must fire the
| observer and clear the caches, mirroring the UserFilter cleanup in
| this same pipeline and the Follower cleanup in DeleteAccountPipeline.
|
*/

beforeEach(function () {
    Queue::fake();
});

function remoteProfile(): Profile
{
    return Profile::factory()->create([
        'user_id' => null,
        'domain' => 'remote.example',
    ]);
}

// A local user follows the remote profile. Exercises the
// `where following_id = $pid` branch of the pipeline's Follower delete.
function localFollowingRemote(): array
{
    $remote = remoteProfile();
    $local = Profile::factory()->create();

    Follower::create([
        'profile_id' => $local->id,
        'following_id' => $remote->id,
        'local_profile' => true,
    ]);
    // The FollowerObserver warmed both sides on create; re-add explicitly so
    // the "warm cache" pre-condition is self-describing and not implicit.
    FollowerService::add($local->id, $remote->id);

    return [$remote, $local];
}

// The remote profile follows a local user. Exercises the
// `where profile_id = $pid` branch of the pipeline's Follower delete.
function remoteFollowingLocal(): array
{
    $remote = remoteProfile();
    $local = Profile::factory()->create();

    Follower::create([
        'profile_id' => $remote->id,
        'following_id' => $local->id,
        'local_profile' => false,
    ]);
    FollowerService::add($remote->id, $local->id);

    return [$remote, $local];
}

it('evicts a deleted remote profile from a users warm following cache', function () {
    [$remote, $local] = localFollowingRemote();

    // Warm cache: the local user's following list contains the remote id.
    expect(collect(FollowerService::following($local->id))->map(fn ($i) => (string) $i))
        ->toContain((string) $remote->id);
    expect(FollowerService::followingCount($local->id))->toBe(1);

    (new DeleteRemoteProfilePipeline($remote))->handle();

    // The observer fired via per-row delete: the id is gone from the cache
    // and the following count reflects it.
    expect(collect(FollowerService::following($local->id))->map(fn ($i) => (string) $i))
        ->not->toContain((string) $remote->id);
    expect(FollowerService::followingCount($local->id))->toBe(0);
    // follows() — the gate for private-content access — must read false.
    expect(FollowerService::follows($local->id, $remote->id))->toBeFalse();

    // The DB row is gone too.
    expect(Follower::whereProfileId($local->id)->whereFollowingId($remote->id)->exists())->toBeFalse();
});

it('evicts a deleted remote profile from its followers cache', function () {
    [$remote, $local] = localFollowingRemote();

    // Warm cache: the remote's followers list contains the local user.
    expect(collect(FollowerService::followers($remote->id))->map(fn ($i) => (string) $i))
        ->toContain((string) $local->id);
    expect(FollowerService::followerCount($remote->id))->toBe(1);

    (new DeleteRemoteProfilePipeline($remote))->handle();

    expect(collect(FollowerService::followers($remote->id))->map(fn ($i) => (string) $i))
        ->not->toContain((string) $local->id);
    expect(FollowerService::followerCount($remote->id))->toBe(0);
    expect(FollowerService::follows($local->id, $remote->id))->toBeFalse();
});

it('evicts a deleted remote profile that follows a local user', function () {
    [$remote, $local] = remoteFollowingLocal();

    // Warm cache: the remote is in the local user's followers cache.
    expect(collect(FollowerService::followers($local->id))->map(fn ($i) => (string) $i))
        ->toContain((string) $remote->id);
    expect(FollowerService::followerCount($local->id))->toBe(1);
    expect(FollowerService::follows($remote->id, $local->id))->toBeTrue();

    (new DeleteRemoteProfilePipeline($remote))->handle();

    // The remote was removed from the local user's followers cache and the
    // ghost relationship no longer reads as a follow.
    expect(collect(FollowerService::followers($local->id))->map(fn ($i) => (string) $i))
        ->not->toContain((string) $remote->id);
    expect(FollowerService::followerCount($local->id))->toBe(0);
    expect(FollowerService::follows($remote->id, $local->id))->toBeFalse();
    expect(Follower::whereProfileId($remote->id)->whereFollowingId($local->id)->exists())->toBeFalse();
});

it('clears the deleted remote profile own follow-graph caches', function () {
    [$remote, $local] = localFollowingRemote();

    // The remote's own follow-graph caches are populated by the warm step.
    expect(FollowerService::followerCount($remote->id))->toBe(1);

    (new DeleteRemoteProfilePipeline($remote))->handle();

    // delCache() wipes the deleted profile's own zsets and sync markers, so a
    // fresh read rebuilds from an empty DB rather than retaining ghost ids.
    expect(FollowerService::followerCount($remote->id))->toBe(0);
    expect(FollowerService::followingCount($remote->id))->toBe(0);
    expect(FollowerService::followers($remote->id))->toBeEmpty();
    expect(FollowerService::following($remote->id))->toBeEmpty();
});

it('removes every follower when a deleted remote profile has many followers', function () {
    // chunkById must drain the full set (multiple chunks of 100) and fire the
    // observer for each row, exercising the stable keyset paging under delete.
    $remote = remoteProfile();
    $locals = collect(range(1, 175))->map(function () use ($remote) {
        $local = Profile::factory()->create();

        Follower::create([
            'profile_id' => $local->id,
            'following_id' => $remote->id,
            'local_profile' => true,
        ]);
        FollowerService::add($local->id, $remote->id);

        return $local;
    });

    expect(FollowerService::followerCount($remote->id))->toBe(175);

    (new DeleteRemoteProfilePipeline($remote))->handle();

    expect(FollowerService::followerCount($remote->id))->toBe(0);
    expect(Follower::whereFollowingId($remote->id)->count())->toBe(0);
    // Spot-check that no local user's following cache still holds the ghost id.
    $locals->each(function ($local) use ($remote) {
        expect(FollowerService::follows($local->id, $remote->id))->toBeFalse();
    });
});
