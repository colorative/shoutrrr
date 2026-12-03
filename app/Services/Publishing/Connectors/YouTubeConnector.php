<?php

declare(strict_types=1);

namespace App\Services\Publishing\Connectors;

use App\Dto\Post\YouTubePostOptions;
use App\Dto\Publishing\MediaUploadState;
use App\Dto\Publishing\PublishContext;
use App\Dto\Publishing\PublishResult;
use App\Enums\ErrorKind;
use App\Enums\UsageCategory;
use App\Models\ConnectedAccount;
use App\Models\PostMedia;
use App\Models\PostTarget;
use App\Services\Publishing\Connectors\Concerns\MapsHttpErrors;
use App\Services\Publishing\Contracts\PublishConnector;
use App\Services\Usage\Concerns\TracksUsage;
use App\Support\ConnectionFailure;
use App\Support\UsageOperation;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Uploads a video to YouTube through videos.insert with Google's resumable
 * upload protocol: one request opens an upload session and returns its URL,
 * then the file is sent in chunks from storage, never held in memory whole.
 *
 * The session URL is stored on the target before the first byte is sent. A
 * retry after a timeout or an outage asks YouTube how much it already has and
 * carries on from there, so a failed attempt never uploads the video twice.
 * The session is only forgotten when YouTube says it no longer exists, or
 * once the video is created.
 *
 * The post text becomes the video description; the title, privacy and
 * audience come from the post's YouTube settings. A vertical video of three
 * minutes or less becomes a Short on its own: YouTube decides that from the
 * file, there is no flag for it.
 *
 * Videos uploaded through a Google Cloud project YouTube has not audited are
 * locked to private, whatever privacy is chosen.
 *
 * @see https://developers.google.com/youtube/v3/docs/videos/insert
 * @see https://developers.google.com/youtube/v3/guides/using_resumable_upload_protocol
 */
class YouTubeConnector implements PublishConnector
{
    use MapsHttpErrors;
    use TracksUsage;

    public const string UPLOAD_URL = 'https://www.googleapis.com/upload/youtube/v3/videos';

    /** MediaUploadState key holding the resumable session URL for this target. */
    private const string SESSION_KEY = 'youtube-upload';

    /**
     * Bytes per upload request. Google requires every chunk but the last to be
     * a multiple of 256 KiB; 8 MiB keeps requests few without large buffers.
     */
    public const int CHUNK_BYTES = 8 * 1024 * 1024;

    /** videos.insert costs 1,600 of a project's daily quota units. */
    private const int INSERT_QUOTA_UNITS = 1600;

    /** Error reasons that mean "not now", not "never". */
    private const array QUOTA_REASONS = ['quotaExceeded', 'rateLimitExceeded', 'userRateLimitExceeded', 'uploadLimitExceeded'];

    private const array REASON_MESSAGES = [
        'quotaExceeded' => "The Google Cloud project has used up today's YouTube API quota. It resets at midnight Pacific Time.",
        'uploadLimitExceeded' => 'This YouTube channel has reached its upload limit for now. Try again later.',
        'rateLimitExceeded' => 'YouTube is rate limiting uploads. Try again shortly.',
        'userRateLimitExceeded' => 'YouTube is rate limiting uploads. Try again shortly.',
        'youtubeSignupRequired' => 'This Google account has no YouTube channel. Create one on YouTube, then reconnect.',
        'invalidTitle' => 'YouTube did not accept the video title.',
        'invalidDescription' => 'YouTube did not accept the video description.',
        'invalidCategoryId' => 'YouTube did not accept the video category.',
        'mediaBodyRequired' => 'YouTube received no video file.',
        'forbidden' => 'YouTube refused the upload for this channel.',
        'insufficientPermissions' => 'This YouTube connection is missing the upload permission. Reconnect the channel.',
    ];

    public function __construct(
        private readonly HttpFactory $http,
    ) {}

    public function publish(PublishContext $context): PublishResult
    {
        $token = (string) ($context->credentials['access_token'] ?? '');

        if ($token === '') {
            return PublishResult::failure(ErrorKind::AuthExpired, 'YouTube access token unavailable; reconnect the channel.');
        }

        if ($context->target->remote_id !== null) {
            return PublishResult::success($context->target->remote_ids ?? [$context->target->remote_id]);
        }

        $videos = array_values(array_filter($context->media, static fn (PostMedia $item): bool => $item->isVideo()));

        if (count($videos) !== 1 || count($context->media) !== 1) {
            return PublishResult::failure(ErrorKind::Validation, 'A YouTube post is exactly one video, with no images.');
        }

        $video = $videos[0];
        $disk = Storage::disk($video->disk);
        $total = (int) $disk->size($video->path);
        $state = new MediaUploadState($context->target->media_upload_state);
        $sessionUrl = $state->remoteRef(self::SESSION_KEY);

        try {
            $offset = 0;

            if ($sessionUrl !== null) {
                $resumed = $this->resumePoint($context->account, $token, $sessionUrl, $total);

                if ($resumed instanceof Response) {
                    return $this->finish($context, $state, $resumed);
                }

                if ($resumed === null) {
                    // YouTube no longer knows this session (it expired or was
                    // never committed), so nothing was created: start over.
                    $state->forget(self::SESSION_KEY);
                    $sessionUrl = null;
                } else {
                    $offset = $resumed;
                }
            }

            if ($sessionUrl === null) {
                $init = $this->openSession($context, $token, $video, $total);

                if ($init->status() !== 200 || $init->header('Location') === '') {
                    return $this->failure($init);
                }

                $sessionUrl = $init->header('Location');

                // Persist the session before sending any bytes, so a retry
                // resumes this upload instead of creating a second video.
                $state->markUploaded(self::SESSION_KEY, $sessionUrl);
                $this->persistState($context, $state);
            }

            $response = $this->sendFrom($context->account, $token, $sessionUrl, $video, $offset, $total);
        } catch (ConnectionException $e) {
            return PublishResult::failure(ErrorKind::Network, ConnectionFailure::report($e));
        }

        if ($response->status() === 404) {
            $state->forget(self::SESSION_KEY);
            $this->persistState($context, $state);

            return PublishResult::failure(ErrorKind::ServerError, 'The YouTube upload session expired. The next attempt uploads the video again.', 404);
        }

        if (! $response->successful()) {
            // The session stays stored: the next attempt resumes from what
            // YouTube already holds.
            return $this->failure($response);
        }

        return $this->finish($context, $state, $response);
    }

    /**
     * YouTube's videos.delete needs a broader scope than `youtube.upload`, which
     * this connection does not ask for, so a YouTube post is never deleted
     * remotely (see Platform::supportsRemoteDelete()).
     */
    public function delete(PostTarget $target, array $credentials): void
    {
        throw new RuntimeException('Deleting YouTube videos is not supported; delete it in YouTube Studio.');
    }

    /**
     * The title YouTube shows: the one set in the post's YouTube settings, or
     * else the first line of the post text, cut to YouTube's 100-character
     * limit. Angle brackets are not allowed in either field, so they are
     * dropped rather than failing the upload.
     */
    public static function titleFor(YouTubePostOptions $options, string $description): string
    {
        $title = trim(str_replace(['<', '>'], '', $options->title));

        if ($title === '') {
            $firstLine = strtok(trim($description), "\n");
            $title = trim(str_replace(['<', '>'], '', $firstLine === false ? '' : $firstLine));
        }

        if ($title === '') {
            $title = 'Untitled video';
        }

        return mb_strlen($title) > YouTubePostOptions::TITLE_MAX
            ? rtrim(mb_substr($title, 0, YouTubePostOptions::TITLE_MAX - 1)).'…'
            : $title;
    }

    private function openSession(PublishContext $context, string $token, PostMedia $video, int $total): Response
    {
        $options = $context->target->youtube_options ?? new YouTubePostOptions;
        $description = $this->description($context);

        $response = $this->http->withToken($token)->acceptJson()->timeout(30)->connectTimeout(10)
            ->withHeaders([
                'X-Upload-Content-Length' => (string) $total,
                'X-Upload-Content-Type' => $video->mime !== '' ? $video->mime : 'video/mp4',
            ])
            ->withQueryParameters([
                'uploadType' => 'resumable',
                'part' => 'snippet,status',
                'notifySubscribers' => $options->notifySubscribers ? 'true' : 'false',
            ])
            ->post(self::UPLOAD_URL, [
                'snippet' => [
                    'title' => self::titleFor($options, $description),
                    'description' => $description,
                ],
                'status' => [
                    'privacyStatus' => $options->privacyStatus->value,
                    'selfDeclaredMadeForKids' => $options->madeForKids,
                ],
            ]);

        $this->meter(UsageCategory::Publish, UsageOperation::POST, $context->account, $response, quotaWeight: self::INSERT_QUOTA_UNITS);

        return $response;
    }

    /**
     * Where an interrupted upload should carry on: the next byte to send, the
     * finished response when YouTube already has the whole file, or null when
     * the session is gone.
     */
    private function resumePoint(ConnectedAccount $account, string $token, string $sessionUrl, int $total): int|Response|null
    {
        $response = $this->http->withToken($token)->timeout(30)->connectTimeout(10)
            ->withHeaders(['Content-Range' => "bytes */{$total}"])
            ->withBody('', 'application/octet-stream')
            ->put($sessionUrl);

        $this->meter(UsageCategory::Publish, UsageOperation::MEDIA_UPLOAD, $account, $response, succeeded: $response->status() === 308 || $response->successful());

        if ($response->successful()) {
            return $response;
        }

        if ($response->status() === 308) {
            return $this->nextByte($response);
        }

        if ($response->status() === 404 || $response->status() === 410) {
            return null;
        }

        throw new ConnectionException("YouTube did not report the upload's progress (HTTP {$response->status()}).");
    }

    /**
     * Send the file from $offset to the end, one chunk per request, following
     * the byte YouTube says it wants next. Returns the last response: the
     * created video on success, or the error that stopped the upload.
     */
    private function sendFrom(ConnectedAccount $account, string $token, string $sessionUrl, PostMedia $video, int $offset, int $total): Response
    {
        $stream = Storage::disk($video->disk)->readStream($video->path);

        if (! is_resource($stream)) {
            throw new ConnectionException('The video file could not be read from storage.');
        }

        try {
            while (true) {
                fseek($stream, $offset);
                $chunk = (string) stream_get_contents($stream, self::CHUNK_BYTES);
                $last = $offset + strlen($chunk) - 1;

                $response = $this->http->withToken($token)->timeout(300)->connectTimeout(10)
                    ->withHeaders(['Content-Range' => $total === 0 ? 'bytes */0' : "bytes {$offset}-{$last}/{$total}"])
                    ->withBody($chunk, 'application/octet-stream')
                    ->put($sessionUrl);

                $this->meter(UsageCategory::Publish, UsageOperation::MEDIA_UPLOAD, $account, $response, succeeded: $response->status() === 308 || $response->successful());

                if ($response->status() !== 308) {
                    return $response;
                }

                $next = $this->nextByte($response);

                if ($next <= $offset || $next >= $total) {
                    // YouTube made no progress or claims everything without
                    // creating the video; stop instead of looping.
                    return $response;
                }

                $offset = $next;
            }
        } finally {
            fclose($stream);
        }
    }

    /**
     * The next byte YouTube wants, from a 308's `Range: bytes=0-N` header. No
     * header means it has nothing yet.
     */
    private function nextByte(Response $response): int
    {
        if (preg_match('/bytes=0-(\d+)/', $response->header('Range'), $matches) === 1) {
            return (int) $matches[1] + 1;
        }

        return 0;
    }

    private function finish(PublishContext $context, MediaUploadState $state, Response $response): PublishResult
    {
        $videoId = $response->json('id');

        if (! is_string($videoId) || $videoId === '') {
            return PublishResult::failure(ErrorKind::Unknown, 'YouTube finished the upload but returned no video id.', $response->status(), $this->excerpt($response));
        }

        $state->forget(self::SESSION_KEY);
        $this->persistState($context, $state);

        return PublishResult::success([$videoId]);
    }

    private function failure(Response $response): PublishResult
    {
        $reason = (string) $response->json('error.errors.0.reason', '');
        $message = self::REASON_MESSAGES[$reason]
            ?? (string) ($response->json('error.message') ?: 'YouTube could not upload the video (HTTP '.$response->status().').');

        $kind = match (true) {
            in_array($reason, self::QUOTA_REASONS, true) => ErrorKind::RateLimited,
            $reason === 'youtubeSignupRequired' => ErrorKind::Validation,
            $reason === 'insufficientPermissions' => ErrorKind::AuthExpired,
            default => $this->classifyStatus($response->status()),
        };

        return PublishResult::failure($kind, $message, $response->status(), $this->excerpt($response), $this->retryAfter($response));
    }

    /**
     * Every section of the post text, joined: YouTube has one description.
     */
    private function description(PublishContext $context): string
    {
        $text = implode("\n\n", array_values(array_filter(
            array_map(trim(...), $context->segments),
            static fn (string $segment): bool => $segment !== '',
        )));

        return str_replace(['<', '>'], '', $text);
    }

    private function persistState(PublishContext $context, MediaUploadState $state): void
    {
        $context->target->forceFill(['media_upload_state' => $state->toArray()])->save();
    }
}
