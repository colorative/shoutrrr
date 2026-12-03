<?php

declare(strict_types=1);

namespace App\Dto\Post;

use App\Enums\YouTubePrivacyStatus;

/**
 * The per-post choices a YouTube upload needs beyond the post text, which
 * becomes the video description. An empty title falls back to the first line
 * of the post text when publishing (see YouTubeConnector).
 */
final readonly class YouTubePostOptions
{
    /** YouTube's documented maximum title length, in characters. */
    public const int TITLE_MAX = 100;

    public function __construct(
        public string $title = '',
        public YouTubePrivacyStatus $privacyStatus = YouTubePrivacyStatus::Public,
        public bool $madeForKids = false,
        public bool $notifySubscribers = true,
    ) {}

    /**
     * Rebuild from the stored/request shape. Unknown values fall back to the
     * defaults rather than throwing, so a stored row can always be read.
     *
     * @param  array<string, mixed>|null  $data
     */
    public static function fromArray(?array $data): self
    {
        $data ??= [];
        $privacy = $data['privacy_status'] ?? null;

        return new self(
            title: is_string($data['title'] ?? null) ? $data['title'] : '',
            privacyStatus: (is_string($privacy) ? YouTubePrivacyStatus::tryFrom($privacy) : null) ?? YouTubePrivacyStatus::Public,
            madeForKids: (bool) ($data['made_for_kids'] ?? false),
            notifySubscribers: (bool) ($data['notify_subscribers'] ?? true),
        );
    }

    /**
     * @return array{title: string, privacy_status: string, made_for_kids: bool, notify_subscribers: bool}
     */
    public function toArray(): array
    {
        return [
            'title' => $this->title,
            'privacy_status' => $this->privacyStatus->value,
            'made_for_kids' => $this->madeForKids,
            'notify_subscribers' => $this->notifySubscribers,
        ];
    }

    /**
     * A copy of the post keeps every choice: none of them is a per-upload
     * consent the platform asks the creator to repeat.
     */
    public function forCopy(): self
    {
        return $this;
    }
}
