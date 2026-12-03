<?php

declare(strict_types=1);

namespace App\Services\Auth\Socialite;

use Illuminate\Support\Facades\Http;
use Laravel\Socialite\Two\GoogleProvider;
use Laravel\Socialite\Two\User;
use Override;
use RuntimeException;

/**
 * Socialite driver for connecting a YouTube channel.
 *
 * It is Google's OAuth flow with two changes. It asks for offline access with
 * a forced consent screen, so every connection comes back with a refresh
 * token (Google only issues one on first consent otherwise). And the "user"
 * it returns is the YouTube channel picked on Google's account chooser, read
 * from channels.list, not the Google account behind it: brand-account channels
 * have their own id, name and avatar.
 *
 * Registered via `Socialite::extend()` in `AppServiceProvider::boot()`, with
 * its own `services.youtube` credentials so it never shares a client with
 * "Sign in with Google".
 *
 * @see https://developers.google.com/youtube/v3/guides/auth/server-side-web-apps
 * @see https://developers.google.com/youtube/v3/docs/channels/list
 */
class YouTubeProvider extends GoogleProvider
{
    public const string CHANNELS_URL = 'https://www.googleapis.com/youtube/v3/channels';

    public const string TOKEN_URL = 'https://oauth2.googleapis.com/token';

    public const string REVOKE_URL = 'https://oauth2.googleapis.com/revoke';

    /**
     * Mirrors Platform::YouTube->scopes(); the connect flow always calls
     * setScopes() explicitly, but this keeps the driver usable on its own.
     *
     * @var array<int, string>
     */
    #[Override]
    protected $scopes = [
        'https://www.googleapis.com/auth/youtube.upload',
        'https://www.googleapis.com/auth/youtube.readonly',
    ];

    /**
     * @param  string|null  $state
     * @return array<string, mixed>
     */
    #[Override]
    protected function getCodeFields($state = null): array
    {
        return [
            ...parent::getCodeFields($state),
            'access_type' => 'offline',
            'prompt' => 'consent',
        ];
    }

    #[Override]
    protected function getTokenUrl(): string
    {
        return self::TOKEN_URL;
    }

    /**
     * Exchange the code through Laravel's HTTP client so it can be faked in
     * tests, and fail with Google's own reason when it refuses.
     *
     * @param  string  $code
     * @return array<string, mixed>
     */
    #[Override]
    public function getAccessTokenResponse($code): array
    {
        $response = Http::asForm()->acceptJson()->timeout(10)->connectTimeout(5)
            ->post($this->getTokenUrl(), $this->getTokenFields($code));

        $payload = (array) $response->json();

        if ($response->successful() && is_string($payload['access_token'] ?? null)) {
            return $payload;
        }

        $error = is_string($payload['error'] ?? null) ? $payload['error'] : 'HTTP '.$response->status();
        $description = $payload['error_description'] ?? null;

        throw new RuntimeException(
            'YouTube token exchange failed: '.$error.(is_string($description) && $description !== '' ? " ({$description})" : ''),
        );
    }

    /**
     * The channel the token belongs to. A Google account without a YouTube
     * channel can't upload, so it fails the connection with a clear reason.
     *
     * @param  string  $token
     * @return array<string, mixed>
     */
    #[Override]
    protected function getUserByToken($token): array
    {
        $response = Http::withToken($token)->acceptJson()->timeout(15)->connectTimeout(5)
            ->get(self::CHANNELS_URL, ['part' => 'snippet', 'mine' => 'true']);

        if ($response->failed()) {
            throw new RuntimeException("YouTube channel lookup failed ({$response->status()}): ".mb_substr($response->body(), 0, 300));
        }

        $channel = $response->json('items.0');

        if (! is_array($channel) || ! is_string($channel['id'] ?? null)) {
            throw new RuntimeException('This Google account has no YouTube channel. Create a channel on YouTube first, then connect it here.');
        }

        return $channel;
    }

    /**
     * @param  array<string, mixed>  $user
     */
    #[Override]
    protected function mapUserToObject(array $user): User
    {
        /** @var array<string, mixed> $snippet */
        $snippet = is_array($user['snippet'] ?? null) ? $user['snippet'] : [];
        $customUrl = is_string($snippet['customUrl'] ?? null) ? $snippet['customUrl'] : null;
        $title = is_string($snippet['title'] ?? null) ? $snippet['title'] : null;
        $avatar = $snippet['thumbnails']['medium']['url'] ?? $snippet['thumbnails']['default']['url'] ?? null;

        return (new User)->setRaw($user)->map([
            'id' => (string) $user['id'],
            // A channel handle comes back as "@name"; channels created before
            // handles existed may have none, so the title stands in.
            'nickname' => $customUrl,
            'name' => $title,
            'email' => null,
            'avatar' => is_string($avatar) ? $avatar : null,
        ]);
    }
}
