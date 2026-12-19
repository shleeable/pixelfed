<?php

use App\Models\Follower;
use App\Models\Status;
use App\Models\User;
use App\Services\FollowerService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Redis;

uses(LazilyRefreshDatabase::class);

/*
|--------------------------------------------------------------------------
| Followers-only replies on the V1.2 status endpoints
|--------------------------------------------------------------------------
|
| The V1.2 endpoints (/api/v1.2/statuses/{id}/comments, /comments/backfill,
| /likes, /shares, /quotes, /quote_approval) all gate access through
| ViewsStatuses::viewableStatus(). A followers-only reply must be visible
| to the author of the post it replies to even without a follow
| relationship — the "addressee" case established in StatusService::get()
| and StatusService::isReplyVisibleTo(), and pinned for the legacy v2
| endpoints by StatusRepliesVisibilityTest / StatusCommentsReplyVisibilityTest.
|
*/

function v1dot2AddresseeUser(): User
{
    $user = User::factory()->create();
    $user->refresh();

    return $user;
}

function v1dot2AddresseeFollow(User $actor, User $target): void
{
    Follower::create([
        'profile_id' => $actor->profile_id,
        'following_id' => $target->profile_id,
    ]);
    FollowerService::add($actor->profile_id, $target->profile_id);
}

function v1dot2AddresseeReply(User $replier, Status $parent, string $scope = 'private'): Status
{
    return Status::factory()->create([
        'profile_id' => $replier->profile_id,
        'in_reply_to_id' => $parent->id,
        'in_reply_to_profile_id' => $parent->profile_id,
        'scope' => $scope,
        'visibility' => $scope,
    ]);
}

beforeEach(function () {
    Redis::flushdb();

    $this->author = v1dot2AddresseeUser();
    $this->replier = v1dot2AddresseeUser();
    $this->viewer = v1dot2AddresseeUser();

    $this->post = Status::factory()->create([
        'profile_id' => $this->author->profile_id,
    ]);

    $this->reply = v1dot2AddresseeReply($this->replier, $this->post);
});

it('shows a followers-only reply to the parent author across every v1.2 endpoint', function () {
    $id = (string) $this->reply->id;

    $this->actingAs($this->author)->getJson("/api/v1.2/statuses/{$id}/comments")->assertOk();
    $this->actingAs($this->author)->getJson("/api/v1.2/statuses/{$id}/comments/backfill")->assertOk();
    $this->actingAs($this->author)->getJson("/api/v1.2/statuses/{$id}/likes")->assertOk();
    $this->actingAs($this->author)->getJson("/api/v1.2/statuses/{$id}/shares")->assertOk();
    $this->actingAs($this->author)->getJson("/api/v1.2/statuses/{$id}/quotes")->assertOk();
    $this->actingAs($this->author)->getJson("/api/v1.2/statuses/{$id}/quote_approval")->assertOk();
});

it('hides a followers-only reply from a non-follower non-addressee third party', function () {
    $id = (string) $this->reply->id;

    $this->actingAs($this->viewer)->getJson("/api/v1.2/statuses/{$id}/comments")->assertNotFound();
    $this->actingAs($this->viewer)->getJson("/api/v1.2/statuses/{$id}/likes")->assertNotFound();
    $this->actingAs($this->viewer)->getJson("/api/v1.2/statuses/{$id}/quotes")->assertNotFound();
});

it('hides a followers-only reply from a follower of the parent author who does not follow the replier', function () {
    v1dot2AddresseeFollow($this->viewer, $this->author);

    $id = (string) $this->reply->id;

    $this->actingAs($this->viewer)->getJson("/api/v1.2/statuses/{$id}/comments")->assertNotFound();
    $this->actingAs($this->viewer)->getJson("/api/v1.2/statuses/{$id}/likes")->assertNotFound();
});

it('hides a followers-only reply addressed to another account from an unrelated viewer', function () {
    $other = v1dot2AddresseeUser();
    $replyToOther = v1dot2AddresseeReply($this->replier, Status::factory()->create([
        'profile_id' => $other->profile_id,
    ]));

    $id = (string) $replyToOther->id;

    $this->actingAs($this->viewer)->getJson("/api/v1.2/statuses/{$id}/comments")->assertNotFound();
    $this->actingAs($this->viewer)->getJson("/api/v1.2/statuses/{$id}/likes")->assertNotFound();
});

it('does not treat an unrelated viewer as the addressee of a private top-level post', function () {
    $private = Status::factory()->private()->create([
        'profile_id' => $this->replier->profile_id,
    ]);

    $id = (string) $private->id;

    $this->actingAs($this->author)->getJson("/api/v1.2/statuses/{$id}/comments")->assertNotFound();
});
