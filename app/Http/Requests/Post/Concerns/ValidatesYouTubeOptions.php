<?php

declare(strict_types=1);

namespace App\Http\Requests\Post\Concerns;

use App\Dto\Post\YouTubePostOptions;
use App\Enums\Platform;
use App\Enums\YouTubePrivacyStatus;
use App\Models\ConnectedAccount;
use Illuminate\Validation\Rule;

/**
 * Server-side validation of the per-target `youtube` options shared by the web
 * composer, the public API and the MCP tools. YouTube rejects a title over 100
 * characters or one containing angle brackets, so neither can be saved.
 */
trait ValidatesYouTubeOptions
{
    /**
     * @return array<string, array<int, mixed>>
     */
    protected function youTubeOptionRules(): array
    {
        return [
            'targets.*.youtube' => ['sometimes', 'array'],
            'targets.*.youtube.title' => ['nullable', 'string', 'max:'.YouTubePostOptions::TITLE_MAX, 'not_regex:/[<>]/'],
            'targets.*.youtube.privacy_status' => ['nullable', Rule::enum(YouTubePrivacyStatus::class)],
            'targets.*.youtube.made_for_kids' => ['boolean'],
            'targets.*.youtube.notify_subscribers' => ['boolean'],
        ];
    }

    /**
     * YouTube options sent for an account that is not a YouTube channel, keyed
     * by field path.
     *
     * @param  array<array-key, mixed>  $targets
     * @return array<string, string>
     */
    protected function youTubeOptionErrors(array $targets): array
    {
        $withOptions = array_filter(
            $targets,
            static fn (mixed $target): bool => is_array($target) && is_array($target['youtube'] ?? null),
        );

        if ($withOptions === []) {
            return [];
        }

        $platforms = ConnectedAccount::query()
            ->whereKey(array_column($withOptions, 'connected_account_id'))
            ->pluck('platform', 'id');
        $errors = [];

        foreach ($withOptions as $index => $target) {
            if ($platforms->get($target['connected_account_id'] ?? '') !== Platform::YouTube) {
                $errors["targets.{$index}.youtube"] = 'YouTube options can only be set on a YouTube channel.';
            }
        }

        return $errors;
    }
}
