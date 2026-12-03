<?php

use App\Dto\Post\YouTubePostOptions;
use App\Dto\Publishing\MediaUploadState;
use App\Dto\Publishing\PublishContext;
use App\Enums\ErrorKind;
use App\Enums\Platform;
use App\Enums\YouTubePrivacyStatus;
use App\Models\ConnectedAccount;
use App\Models\PostMedia;
use App\Models\PostTarget;
use App\Services\Publishing\Connectors\YouTubeConnector;
use App\Services\Publishing\PublishConnectorRegistry;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

const YOUTUBE_SESSION_URL = 'https://www.googleapis.com/upload/youtube/v3/videos?uploadType=resumable&upload_id=session-1';

beforeEach(function () {
    Storage::fake('public');
});

/**
 * @param  list<PostMedia>  $media
 * @param  list<string>  $segments
 * @param  array<string, mixed>|null  $uploadState
 */
function youTubeContext(array $media, ?YouTubePostOptions $options = null, array $segments = ['Teach the event AI your own PDFs'], ?array $uploadState = null): PublishContext
{
    $target = PostTarget::factory()->create([
        'platform' => Platform::YouTube->value,
        'youtube_options' => $options ?? new YouTubePostOptions(title: 'Day 28: Teach the event AI'),
        'media_upload_state' => $uploadState,
    ]);
    $account = ConnectedAccount::factory()->create([
        'platform' => Platform::YouTube->value,
        'remote_account_id' => 'UC-channel-1',
    ]);

    return new PublishContext(
        target: $target,
        segments: $segments,
        media: $media,
        account: $account,
        credentials: ['access_token' => 'youtube-access'],
    );
}

function youTubeVideo(int $bytes = 1000): PostMedia
{
    Storage::disk('public')->put('media/day-28.mp4', str_repeat('v', $bytes));

    return PostMedia::factory()->video()->create(['disk' => 'public', 'path' => 'media/day-28.mp4', 'size_bytes' => $bytes]);
}

/**
 * Fake YouTube's upload endpoints: the POST that opens a session and each PUT
 * to it, answered in order from $puts.
 *
 * @param  list<PromiseInterface>  $puts
 */
function fakeYouTubeUpload(array $puts, mixed $init = null): void
{
    $init ??= Http::response('', 200, ['Location' => YOUTUBE_SESSION_URL]);
    $sequence = Http::sequence($puts);

    Http::fake(function (Request $request) use ($init, $sequence) {
        if ($request->method() === 'POST') {
            return $init;
        }

        return $sequence($request);
    });
}

function youTubeSessionOf(PublishContext $context): ?string
{
    return new MediaUploadState($context->target->fresh()->media_upload_state)->remoteRef('youtube-upload');
}

test('the registry hands out the youtube connector', function () {
    expect(app(PublishConnectorRegistry::class)->for(Platform::YouTube))->toBeInstanceOf(YouTubeConnector::class);
});

test('a video uploads in one chunk with the title, description, privacy and audience', function () {
    fakeYouTubeUpload([Http::response(['id' => 'vid-28'], 200)]);
    $context = youTubeContext([youTubeVideo(1000)], new YouTubePostOptions(
        title: 'Day 28: Teach the event AI',
        privacyStatus: YouTubePrivacyStatus::Unlisted,
        madeForKids: false,
        notifySubscribers: false,
    ));

    $result = app(YouTubeConnector::class)->publish($context);

    expect($result->isSuccessful())->toBeTrue()
        ->and($result->remoteIds)->toBe(['vid-28'])
        ->and(youTubeSessionOf($context))->toBeNull();

    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
        && str_starts_with($request->url(), YouTubeConnector::UPLOAD_URL.'?')
        && str_contains($request->url(), 'uploadType=resumable')
        && str_contains($request->url(), 'part=snippet%2Cstatus')
        && str_contains($request->url(), 'notifySubscribers=false')
        && $request->hasHeader('Authorization', 'Bearer youtube-access')
        && $request->hasHeader('X-Upload-Content-Length', '1000')
        && $request->hasHeader('X-Upload-Content-Type', 'video/mp4')
        && $request['snippet'] === ['title' => 'Day 28: Teach the event AI', 'description' => 'Teach the event AI your own PDFs']
        && $request['status'] === ['privacyStatus' => 'unlisted', 'selfDeclaredMadeForKids' => false]);
    Http::assertSent(fn (Request $request): bool => $request->method() === 'PUT'
        && $request->url() === YOUTUBE_SESSION_URL
        && $request->hasHeader('Content-Range', 'bytes 0-999/1000')
        && strlen($request->body()) === 1000);
});

test('a large video uploads in chunks, following the byte YouTube asks for next', function () {
    $total = YouTubeConnector::CHUNK_BYTES + 5000;
    fakeYouTubeUpload([
        Http::response('', 308, ['Range' => 'bytes=0-'.(YouTubeConnector::CHUNK_BYTES - 1)]),
        Http::response(['id' => 'vid-big'], 201),
    ]);
    $context = youTubeContext([youTubeVideo($total)]);

    $result = app(YouTubeConnector::class)->publish($context);

    expect($result->isSuccessful())->toBeTrue()->and($result->remoteIds)->toBe(['vid-big']);

    $ranges = Http::recorded(fn (Request $request): bool => $request->method() === 'PUT')
        ->map(fn (array $pair): string => $pair[0]->header('Content-Range')[0])
        ->values()
        ->all();
    expect($ranges)->toBe([
        'bytes 0-'.(YouTubeConnector::CHUNK_BYTES - 1)."/{$total}",
        'bytes '.YouTubeConnector::CHUNK_BYTES.'-'.($total - 1)."/{$total}",
    ]);
});

test('the session is stored before the first byte is sent', function () {
    fakeYouTubeUpload([Http::response(['error' => ['code' => 503, 'message' => 'Backend Error', 'errors' => [['reason' => 'backendError']]]], 503)]);
    $context = youTubeContext([youTubeVideo(1000)]);

    $result = app(YouTubeConnector::class)->publish($context);

    expect($result->isSuccessful())->toBeFalse()
        ->and($result->errorKind)->toBe(ErrorKind::ServerError)
        ->and(youTubeSessionOf($context))->toBe(YOUTUBE_SESSION_URL);
});

test('a retry resumes the stored session from the byte YouTube already has', function () {
    fakeYouTubeUpload([
        Http::response('', 308, ['Range' => 'bytes=0-399']),
        Http::response(['id' => 'vid-resumed'], 200),
    ]);
    $state = new MediaUploadState(null);
    $state->markUploaded('youtube-upload', YOUTUBE_SESSION_URL);
    $context = youTubeContext([youTubeVideo(1000)], uploadState: $state->toArray());

    $result = app(YouTubeConnector::class)->publish($context);

    expect($result->isSuccessful())->toBeTrue()->and($result->remoteIds)->toBe(['vid-resumed']);

    Http::assertNotSent(fn (Request $request): bool => $request->method() === 'POST');
    $puts = Http::recorded(fn (Request $request): bool => $request->method() === 'PUT')->values();
    expect($puts[0][0]->header('Content-Range')[0])->toBe('bytes */1000')
        ->and($puts[1][0]->header('Content-Range')[0])->toBe('bytes 400-999/1000')
        ->and(strlen($puts[1][0]->body()))->toBe(600);
});

test('a retry after YouTube already finished takes the video without sending it again', function () {
    fakeYouTubeUpload([Http::response(['id' => 'vid-done'], 200)]);
    $state = new MediaUploadState(null);
    $state->markUploaded('youtube-upload', YOUTUBE_SESSION_URL);
    $context = youTubeContext([youTubeVideo(1000)], uploadState: $state->toArray());

    $result = app(YouTubeConnector::class)->publish($context);

    expect($result->remoteIds)->toBe(['vid-done']);
    Http::assertSentCount(1);
});

test('a stored session YouTube no longer knows starts a new upload', function () {
    fakeYouTubeUpload([
        Http::response(['error' => ['code' => 404]], 404),
        Http::response(['id' => 'vid-fresh'], 200),
    ]);
    $state = new MediaUploadState(null);
    $state->markUploaded('youtube-upload', 'https://www.googleapis.com/upload/youtube/v3/videos?upload_id=gone');
    $context = youTubeContext([youTubeVideo(1000)], uploadState: $state->toArray());

    $result = app(YouTubeConnector::class)->publish($context);

    expect($result->remoteIds)->toBe(['vid-fresh']);
    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST');
});

test('a used-up quota is a rate limit and opens no session', function () {
    fakeYouTubeUpload([], Http::response(['error' => ['code' => 403, 'message' => 'quota', 'errors' => [['reason' => 'quotaExceeded']]]], 403));
    $context = youTubeContext([youTubeVideo(1000)]);

    $result = app(YouTubeConnector::class)->publish($context);

    expect($result->errorKind)->toBe(ErrorKind::RateLimited)
        ->and($result->errorMessage)->toContain('quota')
        ->and(youTubeSessionOf($context))->toBeNull();
    Http::assertNotSent(fn (Request $request): bool => $request->method() === 'PUT');
});

test('an expired token is reported as auth expired', function () {
    fakeYouTubeUpload([], Http::response(['error' => ['code' => 401, 'message' => 'Invalid Credentials', 'errors' => [['reason' => 'authError']]]], 401));

    $result = app(YouTubeConnector::class)->publish(youTubeContext([youTubeVideo(1000)]));

    expect($result->errorKind)->toBe(ErrorKind::AuthExpired);
});

test('a post must be exactly one video', function () {
    Http::fake();
    Storage::disk('public')->put('media/photo.jpg', 'jpg');
    $photo = PostMedia::factory()->create(['disk' => 'public', 'path' => 'media/photo.jpg', 'mime' => 'image/jpeg']);

    $result = app(YouTubeConnector::class)->publish(youTubeContext([youTubeVideo(1000), $photo]));

    expect($result->errorKind)->toBe(ErrorKind::Validation);
    Http::assertNothingSent();
});

test('publishing without a token asks for a reconnect', function () {
    Http::fake();
    $context = youTubeContext([youTubeVideo(1000)]);
    $context = new PublishContext($context->target, $context->segments, $context->media, $context->account, []);

    $result = app(YouTubeConnector::class)->publish($context);

    expect($result->errorKind)->toBe(ErrorKind::AuthExpired);
    Http::assertNothingSent();
});

test('the title falls back to the first line of the text and fits YouTube\'s limits', function () {
    $long = str_repeat('Eventify ', 20);

    expect(YouTubeConnector::titleFor(new YouTubePostOptions, "Your <venue> screens\nare a feature"))->toBe('Your venue screens')
        ->and(YouTubeConnector::titleFor(new YouTubePostOptions(title: '  Set title  '), 'Ignored'))->toBe('Set title')
        ->and(YouTubeConnector::titleFor(new YouTubePostOptions, ''))->toBe('Untitled video')
        ->and(mb_strlen(YouTubeConnector::titleFor(new YouTubePostOptions, $long)))->toBeLessThanOrEqual(100)
        ->and(YouTubeConnector::titleFor(new YouTubePostOptions, $long))->toEndWith('Eventify…');
});

test('deleting a youtube post is not supported remotely', function () {
    expect(Platform::YouTube->supportsRemoteDelete())->toBeFalse()
        ->and(fn () => app(YouTubeConnector::class)->delete(PostTarget::factory()->create(), []))->toThrow(RuntimeException::class);
});
