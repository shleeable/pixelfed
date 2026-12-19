<?php

use App\Jobs\HomeFeedPipeline\FeedFollowPipeline;
use App\Jobs\HomeFeedPipeline\FeedInsertRemotePipeline;
use App\Jobs\RemoteVideoPipeline\BackfillChannelVideos;
use App\Models\Follower;
use App\Models\Profile;
use App\Models\RemoteVideo;
use App\Models\RemoteVideoChannel;
use App\Models\Status;
use App\Models\User;
use App\Services\FollowerService;
use App\Services\HomeTimelineService;
use App\Util\ActivityPub\Helpers;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;

uses(LazilyRefreshDatabase::class);

/*
|--------------------------------------------------------------------------
| BackfillChannelVideos must deliver the backfilled catalog to followers
|--------------------------------------------------------------------------
|
| FollowerObserver::created dispatches FeedFollowPipeline (the fast `follow`
| queue) and the slow HTTP BackfillChannelVideos (`low` queue) back-to-back
| with no ordering guarantee. On the first-ever follow of a channel the
| follow-side job resolves channel videos from an empty remote_videos table
| and adds nothing, and BackfillChannelVideos itself never fans out the
| stored catalog because RemoteVideoService::store gates the per-video
| FeedInsertRemotePipeline fan-out on a 7-day remote-publish window the
| catalog is almost always older than. The follower's warm home feed key is
| then refreshed indefinitely, hiding the gap. The fix re-dispatches
| FeedFollowPipeline from the end of BackfillChannelVideos::handle() so the
| follow backfill re-runs against the now-populated remote_videos table;
| fresh local snowflake ids keep the backfilled statuses inside
| FeedFollowPipeline's 6-week window regardless of remote publish date.
|
*/

beforeEach(function () {
    Redis::flushdb();

    config(['federation.activitypub.enabled' => true]);

    Cache::put('instances:banned:domains', [], 1209600);

    cbrSeedHostIps(cbrHost());
});

function cbrHost(): string
{
    return 'peertube.example';
}

function cbrSeedHostIps(string $host): void
{
    Cache::put(
        'helpers:url:public-ips:v2:'.hash('xxh128', $host),
        ['state' => 'ok', 'ips' => ['203.0.113.40']],
        3600
    );
}

function cbrSeedFetch(string $url, array $object): void
{
    Cache::put(Helpers::fetchCacheKey($url), $object, 600);
}

function cbrUuid(string $suffix): string
{
    return '11111111-2222-3333-4444-'.str_pad($suffix, 12, '5', STR_PAD_LEFT);
}

function cbrChannel(string $host): Profile
{
    return Profile::factory()->remote()->create([
        'domain' => $host,
        'username' => '@cats@'.$host,
        'remote_url' => "https://{$host}/video-channels/cats",
        'outbox_url' => "https://{$host}/video-channels/cats/outbox",
        'status' => null,
        'last_fetched_at' => now(),
    ]);
}

function cbrAuthor(string $host): Profile
{
    return Profile::factory()->remote()->create([
        'domain' => $host,
        'username' => '@owner@'.$host,
        'remote_url' => "https://{$host}/accounts/owner",
        'status' => null,
        'last_fetched_at' => now(),
    ]);
}

function cbrChannelRow(Profile $channel, Profile $author): RemoteVideoChannel
{
    return RemoteVideoChannel::create([
        'profile_id' => $channel->id,
        'owner_url' => $author->remote_url,
        'owner_profile_id' => $author->id,
        'provider' => RemoteVideo::PROVIDER_PEERTUBE,
    ]);
}

function cbrVideoObject(string $host, string $uuid, string $publishedAt): array
{
    $id = "https://{$host}/videos/watch/{$uuid}";

    return [
        '@context' => ['https://www.w3.org/ns/activitystreams', 'https://joinpeertube.org/ns#'],
        'type' => 'Video',
        'id' => $id,
        'uuid' => $uuid,
        'name' => 'Channel backfill race video '.$uuid,
        'published' => $publishedAt,
        'duration' => 'PT1M30S',
        'commentsPolicy' => '1',
        'attributedTo' => [
            ['type' => 'Person', 'id' => "https://{$host}/accounts/owner"],
            ['type' => 'Group', 'id' => "https://{$host}/video-channels/cats"],
        ],
        'url' => [
            ['mediaType' => 'text/html', 'href' => "https://{$host}/w/{$uuid}"],
        ],
        'embedUrl' => "https://{$host}/videos/embed/{$uuid}",
        'icon' => [
            ['url' => "https://{$host}/static/thumbnails/{$uuid}.jpg", 'mediaType' => 'image/jpeg', 'width' => 560, 'height' => 315],
        ],
        'to' => ['https://www.w3.org/ns/activitystreams#Public'],
    ];
}

function cbrSeedOutbox(Profile $channel, array $videoObjects): void
{
    $outboxUrl = $channel->outbox_url;
    $firstUrl = $outboxUrl.'?page=1';

    cbrSeedFetch($outboxUrl, ['totalItems' => count($videoObjects), 'first' => $firstUrl]);
    cbrSeedFetch($firstUrl, ['orderedItems' => $videoObjects]);

    foreach ($videoObjects as $videoObject) {
        cbrSeedFetch($videoObject['id'], $videoObject);
    }
}

function cbrSeedEmptyOutbox(Profile $channel): void
{
    $outboxUrl = $channel->outbox_url;
    $firstUrl = $outboxUrl.'?page=1';

    cbrSeedFetch($outboxUrl, ['totalItems' => 0, 'first' => $firstUrl]);
    cbrSeedFetch($firstUrl, ['orderedItems' => []]);
}

function cbrFollow(Profile $channel, User $follower): void
{
    Follower::withoutEvents(fn () => Follower::create([
        'profile_id' => $follower->profile_id,
        'following_id' => $channel->id,
        'local_profile' => true,
    ]));

    FollowerService::add($follower->profile_id, $channel->id);
}

function cbrWarmFeed(int $profileId): int
{
    $seed = Status::factory()->create([
        'profile_id' => $profileId,
        'type' => 'photo',
        'scope' => 'public',
        'visibility' => 'public',
    ]);

    Redis::del(HomeTimelineService::CACHE_KEY.$profileId);
    HomeTimelineService::add($profileId, $seed->id);

    return $seed->id;
}

function cbrFeedIds(int $profileId): array
{
    return collect(HomeTimelineService::get($profileId, 0, -1))
        ->map(fn ($id) => (string) $id)
        ->all();
}

function cbrBackfillStatusId(Profile $channel): ?int
{
    return RemoteVideo::query()
        ->where('channel_profile_id', $channel->id)
        ->value('status_id');
}

function cbrAssertDispatchedForFollower(Profile $channel, User $follower): void
{
    Queue::assertPushedOn('follow', FeedFollowPipeline::class, function (FeedFollowPipeline $job) use ($channel, $follower) {
        $unique = $job->uniqueId();

        return str_contains($unique, 'aid:'.$follower->profile_id)
            && str_contains($unique, 'fid:'.$channel->id);
    });
}

it('delivers the backfilled catalog to the follower despite the follow/backfill race', function () {
    $host = cbrHost();
    $channel = cbrChannel($host);
    $author = cbrAuthor($host);
    cbrChannelRow($channel, $author);

    $follower = User::factory()->create();
    $follower->refresh();
    cbrFollow($channel, $follower);
    cbrWarmFeed($follower->profile_id);

    // The race: the observer's FeedFollowPipeline runs before the backfill
    // has populated remote_videos, so the channel contributes nothing yet.
    (new FeedFollowPipeline($follower->profile_id, $channel->id))->handle();
    expect(cbrFeedIds($follower->profile_id))->toHaveCount(1);

    // The backfill stores a 30-day-old catalog video (older than the 7-day
    // FeedInsertRemotePipeline gate) and the fix re-dispatches FeedFollowPipeline.
    Queue::fake();

    cbrSeedOutbox($channel, [cbrVideoObject($host, cbrUuid('1'), now()->subDays(30)->toAtomString())]);

    (new BackfillChannelVideos($channel->id))->handle();

    cbrAssertDispatchedForFollower($channel, $follower);

    // Simulate the re-dispatched job running against the now-populated catalog.
    (new FeedFollowPipeline($follower->profile_id, $channel->id))->handle();

    $statusId = cbrBackfillStatusId($channel);
    expect($statusId)->not->toBeNull();
    expect(cbrFeedIds($follower->profile_id))->toContain((string) $statusId);
});

it('re-dispatches the follow backfill for every local channel follower', function () {
    $host = cbrHost();
    $channel = cbrChannel($host);
    $author = cbrAuthor($host);
    cbrChannelRow($channel, $author);

    $followerA = User::factory()->create();
    $followerA->refresh();
    $followerB = User::factory()->create();
    $followerB->refresh();
    cbrFollow($channel, $followerA);
    cbrFollow($channel, $followerB);
    cbrWarmFeed($followerA->profile_id);
    cbrWarmFeed($followerB->profile_id);

    cbrSeedOutbox($channel, [cbrVideoObject($host, cbrUuid('2'), now()->subDays(45)->toAtomString())]);

    Queue::fake();

    (new BackfillChannelVideos($channel->id))->handle();

    cbrAssertDispatchedForFollower($channel, $followerA);
    cbrAssertDispatchedForFollower($channel, $followerB);

    (new FeedFollowPipeline($followerA->profile_id, $channel->id))->handle();
    (new FeedFollowPipeline($followerB->profile_id, $channel->id))->handle();

    $statusId = cbrBackfillStatusId($channel);
    expect(cbrFeedIds($followerA->profile_id))->toContain((string) $statusId);
    expect(cbrFeedIds($followerB->profile_id))->toContain((string) $statusId);
});

it('does not re-dispatch when the channel outbox yielded no videos', function () {
    $host = cbrHost();
    $channel = cbrChannel($host);
    $author = cbrAuthor($host);
    cbrChannelRow($channel, $author);

    $follower = User::factory()->create();
    $follower->refresh();
    cbrFollow($channel, $follower);

    cbrSeedEmptyOutbox($channel);

    Queue::fake();

    (new BackfillChannelVideos($channel->id))->handle();

    Queue::assertNotPushed(FeedFollowPipeline::class);
    expect(cbrBackfillStatusId($channel))->toBeNull();
});

it('does not bypass the 7-day per-video fan-out gate for backfilled catalog videos', function () {
    $host = cbrHost();
    $channel = cbrChannel($host);
    $author = cbrAuthor($host);
    cbrChannelRow($channel, $author);

    $follower = User::factory()->create();
    $follower->refresh();
    cbrFollow($channel, $follower);

    cbrSeedOutbox($channel, [cbrVideoObject($host, cbrUuid('4'), now()->subDays(30)->toAtomString())]);

    Queue::fake();

    (new BackfillChannelVideos($channel->id))->handle();

    // The catalog video is older than 7 days, so the per-video feed fan-out
    // must stay suppressed; delivery is the re-dispatched FeedFollowPipeline's
    // responsibility, not a relaxed isTooOld gate.
    Queue::assertNotPushed(FeedInsertRemotePipeline::class);
    cbrAssertDispatchedForFollower($channel, $follower);
});

it('still fans out recent catalog videos through the per-video feed pipeline', function () {
    $host = cbrHost();
    $channel = cbrChannel($host);
    $author = cbrAuthor($host);
    cbrChannelRow($channel, $author);

    $follower = User::factory()->create();
    $follower->refresh();
    cbrFollow($channel, $follower);

    cbrSeedOutbox($channel, [cbrVideoObject($host, cbrUuid('5'), now()->subDays(2)->toAtomString())]);

    Queue::fake();

    (new BackfillChannelVideos($channel->id))->handle();

    // A recent video (within 7 days) must still flow through the standard
    // per-video fan-out, while the fix's follow re-dispatch also fires.
    Queue::assertPushedOn('feed', FeedInsertRemotePipeline::class);
    cbrAssertDispatchedForFollower($channel, $follower);
});
