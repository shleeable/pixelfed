<?php

use App\Federation\ActivityBuilders\GroupActivityBuilder;
use App\Jobs\Federation\DeliverGroupActivity;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\GroupPost;
use App\Models\GroupReport;
use App\Models\Profile;
use App\Models\RemoteReport;
use App\Models\Status;
use App\Models\User;
use App\Services\GroupService;
use App\Util\ActivityPub\Inbox;
use App\Util\ActivityPub\KeyPair;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;

uses(LazilyRefreshDatabase::class);

/*
|--------------------------------------------------------------------------
| Mixed-object inbound Flag (ActivityPub)
|--------------------------------------------------------------------------
|
| A Flag activity may bundle objects of several kinds at once (account URIs,
| regular status URIs, group post/comment URIs). Before the fix the group
| moderation path consumed the whole payload as soon as it found a single
| group object, silently dropping every other target — and even objects of a
| second group. These tests pin the post-fix contract.
|
*/

beforeEach(function () {
    Redis::flushdb();
    Queue::fake();
    Http::fake();
    Bus::fake([DeliverGroupActivity::class]);

    config([
        'instance.enable_cc' => false,
        'instance.restricted.enabled' => false,
        'groups.enabled' => true,
        'groups.federation' => true,
        'federation.activitypub.enabled' => true,
    ]);

    static $pair = null;
    $pair ??= KeyPair::create();
    KeyPair::generateUsing(fn () => $pair);
});

afterEach(function () {
    KeyPair::generateUsing(null);
    Redis::flushdb();
});

function mixedFlagGroup(string $slug = 'film_shooters', string $name = 'Film Shooters'): array
{
    $owner = User::factory()->create();
    $owner->refresh();

    $group = new Group;
    $group->profile_id = $owner->profile_id;
    $group->name = $name;
    $group->slug = $slug;
    $group->local = true;
    $group->is_private = false;
    $group->local_only = false;
    $group->activitypub = true;
    $group->discoverable = true;
    $group->save();

    $member = new GroupMember;
    $member->group_id = $group->id;
    $member->profile_id = $owner->profile_id;
    $member->role = 'founder';
    $member->local_group = 1;
    $member->local_profile = 1;
    $member->join_request = 0;
    $member->approved_at = now();
    $member->save();

    GroupService::del($group->id);

    return [$owner, $group->fresh()];
}

function mixedFlagGroupPost(Group $group, int $profileId): GroupPost
{
    $post = new GroupPost;
    $post->group_id = $group->id;
    $post->profile_id = $profileId;
    $post->type = 'text';
    $post->caption = 'A group post';
    $post->visibility = 'public';
    $post->save();

    return $post;
}

function mixedFlagLocalAccount(): Profile
{
    $user = User::factory()->create();
    $user->refresh();

    return $user->profile;
}

function mixedFlagStatus(Profile $owner): Status
{
    return Status::factory()->create([
        'profile_id' => $owner->id,
        'type' => 'text',
        'caption' => 'A regular status',
        'scope' => 'public',
        'visibility' => 'public',
        'local' => true,
    ]);
}

function mixedFlagReporter(string $name = 'reporter', string $domain = 'remote.example'): Profile
{
    return Profile::factory()->remote()->create([
        'username' => $name.'@'.$domain,
        'domain' => $domain,
        'remote_url' => "https://{$domain}/u/{$name}",
        'inbox_url' => "https://{$domain}/u/{$name}/inbox",
        'sharedInbox' => "https://{$domain}/inbox",
        'last_fetched_at' => now(),
    ]);
}

function mixedFlagDeliver(string $uri, Profile $reporter, array $object): void
{
    $payload = [
        '@context' => 'https://www.w3.org/ns/activitystreams',
        'id' => $uri,
        'type' => 'Flag',
        'actor' => $reporter->remote_url,
        'object' => $object,
        'content' => 'annoying spam',
    ];

    (new Inbox([], null, $payload))->handle();
}

it('creates a GroupReport and a RemoteReport for a Flag mixing a group post with a regular status', function () {
    [, $group] = mixedFlagGroup();
    $target = mixedFlagLocalAccount();
    $groupPost = mixedFlagGroupPost($group, $target->id);
    $status = mixedFlagStatus($target);
    $reporter = mixedFlagReporter();

    $uri = 'https://remote.example/reports/mixed-1';
    mixedFlagDeliver($uri, $reporter, [
        $target->permalink(),
        url('/p/'.$target->username.'/'.$status->id),
        GroupActivityBuilder::postUrl($group, $groupPost->id),
    ]);

    $groupReport = GroupReport::where('group_id', $group->id)
        ->where('profile_id', $reporter->id)
        ->where('item_type', GroupPost::class)
        ->where('item_id', (string) $groupPost->id)
        ->first();
    expect($groupReport)->not->toBeNull()
        ->and((bool) $groupReport->open)->toBeTrue();

    $remoteReport = RemoteReport::where('uri', $uri)->where('account_id', $target->id)->first();
    expect($remoteReport)->not->toBeNull();
    expect($remoteReport->status_ids)->toBe([(string) $status->id]);
});

it('creates a GroupReport for every group when a Flag spans several groups', function () {
    [, $groupA] = mixedFlagGroup('film_shooters', 'Film Shooters');
    [, $groupB] = mixedFlagGroup('darkroom', 'Darkroom');

    $target = mixedFlagLocalAccount();
    $postA = mixedFlagGroupPost($groupA, $target->id);
    $postB = mixedFlagGroupPost($groupB, $target->id);
    $reporter = mixedFlagReporter();

    mixedFlagDeliver('https://remote.example/reports/multi-group', $reporter, [
        GroupActivityBuilder::postUrl($groupA, $postA->id),
        GroupActivityBuilder::postUrl($groupB, $postB->id),
    ]);

    expect(
        GroupReport::where('group_id', $groupA->id)
            ->where('profile_id', $reporter->id)
            ->where('item_type', GroupPost::class)
            ->where('item_id', (string) $postA->id)
            ->exists()
    )->toBeTrue()
        ->and(
            GroupReport::where('group_id', $groupB->id)
                ->where('profile_id', $reporter->id)
                ->where('item_type', GroupPost::class)
                ->where('item_id', (string) $postB->id)
                ->exists()
        )->toBeTrue();

    expect(RemoteReport::where('uri', 'https://remote.example/reports/multi-group')->exists())->toBeFalse();
});

it('still creates a RemoteReport when a Flag has no group objects', function () {
    $target = mixedFlagLocalAccount();
    $status = mixedFlagStatus($target);
    $reporter = mixedFlagReporter();

    $uri = 'https://remote.example/reports/no-group';
    mixedFlagDeliver($uri, $reporter, [
        $target->permalink(),
        url('/p/'.$target->username.'/'.$status->id),
    ]);

    $report = RemoteReport::where('uri', $uri)->where('account_id', $target->id)->first();
    expect($report)->not->toBeNull()
        ->and($report->status_ids)->toBe([(string) $status->id]);
});

it('fully consumes a Flag that lists only group objects and records no RemoteReport', function () {
    [, $group] = mixedFlagGroup();
    $target = mixedFlagLocalAccount();
    $groupPost = mixedFlagGroupPost($group, $target->id);
    $reporter = mixedFlagReporter();

    $uri = 'https://remote.example/reports/only-group';
    mixedFlagDeliver($uri, $reporter, [
        GroupActivityBuilder::postUrl($group, $groupPost->id),
    ]);

    expect(
        GroupReport::where('group_id', $group->id)
            ->where('profile_id', $reporter->id)
            ->where('item_type', GroupPost::class)
            ->where('item_id', (string) $groupPost->id)
            ->exists()
    )->toBeTrue()
        ->and(RemoteReport::where('uri', $uri)->exists())->toBeFalse();
});

it('records a RemoteReport for the non-group objects even when the reporter cannot be resolved as a remote actor', function () {
    [, $group] = mixedFlagGroup();
    $target = mixedFlagLocalAccount();
    $groupPost = mixedFlagGroupPost($group, $target->id);
    $status = mixedFlagStatus($target);

    // The reporter's Profile row is intentionally not created; with HTTP faked
    // to return an empty body, Helpers::profileFetch returns null, so
    // GroupModerationHandler::actor() resolves to null and no GroupReport is
    // created. The non-group targets must still reach handleFlagActivity().
    $uri = 'https://remote.example/reports/unknown-actor';
    $payload = [
        '@context' => 'https://www.w3.org/ns/activitystreams',
        'id' => $uri,
        'type' => 'Flag',
        'actor' => 'https://remote.example/u/ghost',
        'object' => [
            $target->permalink(),
            url('/p/'.$target->username.'/'.$status->id),
            GroupActivityBuilder::postUrl($group, $groupPost->id),
        ],
        'content' => 'report from unknown actor',
    ];

    (new Inbox([], null, $payload))->handle();

    expect(GroupReport::where('group_id', $group->id)->exists())->toBeFalse();

    $remoteReport = RemoteReport::where('uri', $uri)->where('account_id', $target->id)->first();
    expect($remoteReport)->not->toBeNull()
        ->and($remoteReport->status_ids)->toBe([(string) $status->id]);
});
