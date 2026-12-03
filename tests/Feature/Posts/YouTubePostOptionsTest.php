<?php

use App\Dto\Post\YouTubePostOptions;
use App\Enums\Platform;
use App\Enums\WorkspaceRole;
use App\Enums\YouTubePrivacyStatus;
use App\Models\ConnectedAccount;
use App\Models\Post;
use App\Models\PostMedia;
use App\Models\PostTarget;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMembership;
use App\Services\Posts\PublishPrecheck;

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->workspace = Workspace::factory()->create(['owner_id' => $this->user->id]);
    WorkspaceMembership::factory()->create([
        'workspace_id' => $this->workspace->id,
        'user_id' => $this->user->id,
        'role' => WorkspaceRole::Owner,
    ]);
    $this->user->forceFill(['current_workspace_id' => $this->workspace->id])->save();
    $this->youtube = ConnectedAccount::factory()->create([
        'workspace_id' => $this->workspace->id,
        'platform' => Platform::YouTube->value,
    ]);
    $this->post = Post::factory()->create(['workspace_id' => $this->workspace->id]);
});

/**
 * @param  array<string, mixed>  $target
 * @return array<string, mixed>
 */
function youTubeDraftBody(Post $post, array $target): array
{
    return [
        'segments' => ['Teach the event AI your own PDFs'],
        'destination' => ['kind' => 'account', 'id' => $target['connected_account_id']],
        'targets' => [$target],
        'media_ids' => [],
        'expected_updated_at' => $post->fresh()->updated_at->toIso8601String(),
    ];
}

/**
 * @return array<string, mixed>
 */
function youTubeChoices(array $overrides = []): array
{
    return [
        'title' => 'Day 28: Teach the event AI',
        'privacy_status' => 'unlisted',
        'made_for_kids' => false,
        'notify_subscribers' => false,
        ...$overrides,
    ];
}

test('a new youtube target starts public, not for kids, notifying subscribers', function () {
    $this->actingAs($this->user)->putJson(route('posts.update', $this->post), youTubeDraftBody($this->post, [
        'connected_account_id' => $this->youtube->id,
    ]))->assertOk()->assertJsonPath('post.targets.0.youtube', [
        'title' => '',
        'privacy_status' => 'public',
        'made_for_kids' => false,
        'notify_subscribers' => true,
    ]);
});

test('youtube choices round-trip through save and the post view', function () {
    $this->actingAs($this->user)->putJson(route('posts.update', $this->post), youTubeDraftBody($this->post, [
        'connected_account_id' => $this->youtube->id,
        'youtube' => youTubeChoices(),
    ]))->assertOk()->assertJsonPath('post.targets.0.youtube', youTubeChoices());

    $options = PostTarget::query()->where('post_id', $this->post->id)->sole()->youtube_options;

    expect($options)->toBeInstanceOf(YouTubePostOptions::class)
        ->and($options->title)->toBe('Day 28: Teach the event AI')
        ->and($options->privacyStatus)->toBe(YouTubePrivacyStatus::Unlisted)
        ->and($options->notifySubscribers)->toBeFalse();
});

test('an update without youtube choices keeps the saved ones', function () {
    $this->actingAs($this->user)->putJson(route('posts.update', $this->post), youTubeDraftBody($this->post, [
        'connected_account_id' => $this->youtube->id,
        'youtube' => youTubeChoices(['privacy_status' => 'private']),
    ]))->assertOk();

    $this->actingAs($this->user)->putJson(route('posts.update', $this->post), youTubeDraftBody($this->post, [
        'connected_account_id' => $this->youtube->id,
    ]))->assertOk()->assertJsonPath('post.targets.0.youtube.privacy_status', 'private');
});

test('targets on other platforms carry no youtube choices', function () {
    $x = ConnectedAccount::factory()->create(['workspace_id' => $this->workspace->id, 'platform' => Platform::X->value]);

    $this->actingAs($this->user)->putJson(route('posts.update', $this->post), youTubeDraftBody($this->post, [
        'connected_account_id' => $x->id,
    ]))->assertOk()->assertJsonPath('post.targets.0.youtube', null);
});

test('youtube choices are rejected on another platform', function () {
    $x = ConnectedAccount::factory()->create(['workspace_id' => $this->workspace->id, 'platform' => Platform::X->value]);

    $this->actingAs($this->user)->putJson(route('posts.update', $this->post), youTubeDraftBody($this->post, [
        'connected_account_id' => $x->id,
        'youtube' => youTubeChoices(),
    ]))->assertUnprocessable()->assertJsonValidationErrors(['targets.0.youtube']);
});

test('youtube choices only accept what YouTube allows', function (array $choices, string $field) {
    $this->actingAs($this->user)->putJson(route('posts.update', $this->post), youTubeDraftBody($this->post, [
        'connected_account_id' => $this->youtube->id,
        'youtube' => $choices,
    ]))->assertUnprocessable()->assertJsonValidationErrors([$field]);
})->with([
    'unknown privacy' => [youTubeChoices(['privacy_status' => 'friends']), 'targets.0.youtube.privacy_status'],
    'title over 100 characters' => [youTubeChoices(['title' => str_repeat('a', 101)]), 'targets.0.youtube.title'],
    'angle brackets in the title' => [youTubeChoices(['title' => 'Use <b>bold</b>']), 'targets.0.youtube.title'],
    'non-boolean audience' => [youTubeChoices(['made_for_kids' => 'maybe']), 'targets.0.youtube.made_for_kids'],
]);

test('the api accepts youtube choices on create', function () {
    [, $workspace, $token] = issuedKey();
    $youtube = ConnectedAccount::factory()->create(['workspace_id' => $workspace->id, 'platform' => Platform::YouTube->value]);

    $this->withToken($token)->postJson('/api/v1/posts', [
        'base_text' => 'From the API',
        'destination' => ['kind' => 'account', 'id' => $youtube->id],
        'targets' => [['connected_account_id' => $youtube->id, 'youtube' => youTubeChoices()]],
    ])->assertCreated()->assertJsonPath('post.targets.0.youtube.title', 'Day 28: Teach the event AI');
});

test('the api rejects youtube choices on another platform', function () {
    [, $workspace, $token] = issuedKey();
    $x = ConnectedAccount::factory()->create(['workspace_id' => $workspace->id, 'platform' => Platform::X->value]);

    $this->withToken($token)->postJson('/api/v1/posts', [
        'base_text' => 'x',
        'destination' => ['kind' => 'all'],
        'targets' => [['connected_account_id' => $x->id, 'youtube' => youTubeChoices()]],
    ])->assertUnprocessable()->assertJsonValidationErrors(['targets.0.youtube']);
});

test('a copy of the post keeps the youtube choices', function () {
    $options = YouTubePostOptions::fromArray(youTubeChoices());

    expect($options->forCopy()->toArray())->toBe(youTubeChoices());
});

test('the precheck holds a youtube post until it has exactly one video', function () {
    $target = PostTarget::factory()->create([
        'post_id' => $this->post->id,
        'connected_account_id' => $this->youtube->id,
        'platform' => Platform::YouTube->value,
    ]);
    $precheck = app(PublishPrecheck::class);
    $issues = fn (): array => collect($precheck->blockingTargets($this->post->fresh(['targets', 'media'])))->pluck('issues')->flatten()->all();

    expect($issues())->toContain('video_required');

    PostMedia::factory()->create(['workspace_id' => $this->workspace->id, 'post_id' => $this->post->id, 'mime' => 'image/jpeg']);
    expect($issues())->toContain('video_required');

    PostMedia::query()->where('post_id', $this->post->id)->delete();
    PostMedia::factory()->video()->create(['workspace_id' => $this->workspace->id, 'post_id' => $this->post->id, 'duration_seconds' => 50, 'size_bytes' => 9_000_000]);
    expect($issues())->not->toContain('video_required');

    expect($precheck->describe(['video_required'], Platform::YouTube))->toBe('YouTube needs exactly one video and no images.');
});
