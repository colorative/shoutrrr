<?php

use App\Enums\ConnectedAccountStatus;
use App\Enums\Platform;
use App\Exceptions\TokenRefreshException;
use App\Models\ConnectedAccount;
use App\Models\ConnectedAccountSecret;
use App\Services\Auth\Socialite\YouTubeProvider;
use App\Services\Publishing\TokenManager;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Laravel\Socialite\Facades\Socialite;

const YOUTUBE_SCOPE_UPLOAD = 'https://www.googleapis.com/auth/youtube.upload';
const YOUTUBE_SCOPE_READONLY = 'https://www.googleapis.com/auth/youtube.readonly';

beforeEach(function () {
    config()->set('services.youtube.client_id', 'youtube-client-id');
    config()->set('services.youtube.client_secret', 'youtube-client-secret');
    config()->set('services.youtube.redirect', 'https://app.test/accounts/callback/youtube');
});

/**
 * @param  array<string, mixed>  $token
 * @param  array<string, mixed>|null  $channels
 */
function fakeYouTubeOAuth(array $token = [], ?array $channels = null): void
{
    Http::fake([
        YouTubeProvider::TOKEN_URL => Http::response([
            'access_token' => 'youtube-access',
            'refresh_token' => 'youtube-refresh',
            'expires_in' => 3599,
            'scope' => YOUTUBE_SCOPE_UPLOAD.' '.YOUTUBE_SCOPE_READONLY,
            'token_type' => 'Bearer',
            ...$token,
        ]),
        YouTubeProvider::CHANNELS_URL.'*' => Http::response($channels ?? [
            'items' => [[
                'id' => 'UC-eventify',
                'snippet' => [
                    'title' => 'Eventify',
                    'customUrl' => '@eventify',
                    'thumbnails' => ['medium' => ['url' => 'https://yt3.ggpht.test/avatar.jpg']],
                ],
            ]],
        ]),
        YouTubeProvider::REVOKE_URL => Http::response([]),
    ]);
}

function startYouTubeConnect(): string
{
    $location = test()->get('/accounts/connect/youtube')->assertRedirect()->headers->get('Location');

    parse_str((string) parse_url((string) $location, PHP_URL_QUERY), $query);
    Socialite::forgetDrivers();

    return (string) $query['state'];
}

test('the youtube driver resolves to the YouTube provider', function () {
    expect(Socialite::driver('youtube'))->toBeInstanceOf(YouTubeProvider::class);
});

test('connect redirects to Google for offline upload access with a forced consent screen', function () {
    ownerActingIn();

    $location = test()->get('/accounts/connect/youtube')->assertRedirect()->headers->get('Location');

    parse_str((string) parse_url((string) $location, PHP_URL_QUERY), $query);

    expect($location)->toStartWith('https://accounts.google.com/o/oauth2/auth?')
        ->and($query['client_id'])->toBe('youtube-client-id')
        ->and($query['scope'])->toBe(YOUTUBE_SCOPE_UPLOAD.' '.YOUTUBE_SCOPE_READONLY)
        ->and($query['access_type'])->toBe('offline')
        ->and($query['prompt'])->toBe('consent')
        ->and($query['redirect_uri'])->toBe(route('accounts.callback', ['platform' => 'youtube']));
});

test('connect 404s while YouTube is not configured', function () {
    config()->set('services.youtube.client_secret', null);
    ownerActingIn();

    test()->get('/accounts/connect/youtube')->assertNotFound();
});

test('the callback stores the channel, not the Google account, with its tokens', function () {
    [, $workspace] = ownerActingIn();
    fakeYouTubeOAuth();
    $state = startYouTubeConnect();

    test()->get("/accounts/callback/youtube?code=auth-code&state={$state}")
        ->assertRedirect(route('accounts.index'))
        ->assertSessionHas('success', 'YouTube account connected.');

    $account = ConnectedAccount::withoutGlobalScopes()->firstWhere('remote_account_id', 'UC-eventify');

    expect($account)->not->toBeNull()
        ->and($account->platform)->toBe(Platform::YouTube)
        ->and($account->status)->toBe(ConnectedAccountStatus::Active)
        ->and($account->workspace_id)->toBe($workspace->id)
        ->and($account->handle)->toBe('@eventify')
        ->and($account->display_name)->toBe('Eventify')
        ->and($account->avatar_url)->toBe('https://yt3.ggpht.test/avatar.jpg')
        ->and($account->secret->access_token)->toBe('youtube-access')
        ->and($account->secret->refresh_token)->toBe('youtube-refresh')
        ->and($account->token_expires_at->between(now()->addSeconds(3500), now()->addSeconds(3600)))->toBeTrue();

    Http::assertSent(fn (Request $request): bool => $request->url() === YouTubeProvider::TOKEN_URL
        && $request['client_id'] === 'youtube-client-id'
        && $request['client_secret'] === 'youtube-client-secret'
        && $request['code'] === 'auth-code');
    Http::assertSent(fn (Request $request): bool => str_starts_with($request->url(), YouTubeProvider::CHANNELS_URL)
        && str_contains($request->url(), 'mine=true')
        && $request->hasHeader('Authorization', 'Bearer youtube-access'));
});

test('a channel without a handle shows its title', function () {
    ownerActingIn();
    fakeYouTubeOAuth(channels: ['items' => [['id' => 'UC-old', 'snippet' => ['title' => 'Old Channel']]]]);
    $state = startYouTubeConnect();

    test()->get("/accounts/callback/youtube?code=auth-code&state={$state}")->assertRedirect(route('accounts.index'));

    expect(ConnectedAccount::withoutGlobalScopes()->firstWhere('remote_account_id', 'UC-old')->handle)->toBe('Old Channel');
});

test('a grant without the upload permission is refused and handed back', function () {
    ownerActingIn();
    fakeYouTubeOAuth(['scope' => YOUTUBE_SCOPE_READONLY]);
    $state = startYouTubeConnect();

    test()->get("/accounts/callback/youtube?code=auth-code&state={$state}")
        ->assertRedirect(route('accounts.index'))
        ->assertSessionHas('error', 'YouTube was connected without every permission Shoutrrr needs. Connect again and leave all permissions ticked.');

    expect(ConnectedAccount::withoutGlobalScopes()->count())->toBe(0);
    Http::assertSent(fn (Request $request): bool => $request->url() === YouTubeProvider::REVOKE_URL && $request['token'] === 'youtube-access');
});

test('a Google account without a channel cannot connect', function () {
    ownerActingIn();
    fakeYouTubeOAuth(channels: ['items' => []]);
    $state = startYouTubeConnect();

    test()->get("/accounts/callback/youtube?code=auth-code&state={$state}")
        ->assertRedirect(route('accounts.index'))
        ->assertSessionHas('error');

    expect(ConnectedAccount::withoutGlobalScopes()->count())->toBe(0);
});

test('an expiring youtube token is refreshed at Google and the refresh token is kept', function () {
    $account = ConnectedAccount::factory()->create([
        'platform' => Platform::YouTube->value,
        'token_expires_at' => now()->subMinute(),
    ]);
    ConnectedAccountSecret::factory()->create([
        'connected_account_id' => $account->id,
        'access_token' => 'old-access',
        'refresh_token' => 'youtube-refresh',
    ]);
    Http::fake([YouTubeProvider::TOKEN_URL => Http::response(['access_token' => 'new-access', 'expires_in' => 3599, 'token_type' => 'Bearer'])]);

    $credentials = app(TokenManager::class)->fresh($account->fresh());

    expect($credentials['access_token'])->toBe('new-access')
        ->and($account->fresh()->secret->refresh_token)->toBe('youtube-refresh')
        ->and($account->fresh()->token_expires_at->isFuture())->toBeTrue();
    Http::assertSent(fn (Request $request): bool => $request->url() === YouTubeProvider::TOKEN_URL
        && $request['grant_type'] === 'refresh_token'
        && $request['refresh_token'] === 'youtube-refresh'
        && $request['client_id'] === 'youtube-client-id'
        && $request['client_secret'] === 'youtube-client-secret');
});

test('a revoked youtube grant marks the channel as needing attention', function () {
    $account = ConnectedAccount::factory()->create([
        'platform' => Platform::YouTube->value,
        'token_expires_at' => now()->subMinute(),
    ]);
    ConnectedAccountSecret::factory()->create(['connected_account_id' => $account->id, 'refresh_token' => 'revoked']);
    Http::fake([YouTubeProvider::TOKEN_URL => Http::response(['error' => 'invalid_grant', 'error_description' => 'Token has been expired or revoked.'], 400)]);

    expect(fn () => app(TokenManager::class)->fresh($account->fresh()))->toThrow(TokenRefreshException::class);

    expect($account->fresh()->status)->toBe(ConnectedAccountStatus::NeedsAttention)
        ->and($account->fresh()->refresh_failure_reason)->toContain('expired or revoked');
});
