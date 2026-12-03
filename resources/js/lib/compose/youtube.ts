import type { YouTubeOptions } from '@/types/compose';

/** YouTube's maximum title length, in characters. */
export const YOUTUBE_TITLE_MAX = 100;

/** A new YouTube target's choices (App\Dto\Post\YouTubePostOptions defaults). */
export const DEFAULT_YOUTUBE_OPTIONS: YouTubeOptions = {
    title: '',
    privacy_status: 'public',
    made_for_kids: false,
    notify_subscribers: true,
};

/**
 * The title YouTube shows when none is set: the first non-empty line of the
 * post text without angle brackets, cut to the title limit. Mirrors
 * YouTubeConnector::titleFor() on the server.
 */
export function youTubeFallbackTitle(segments: string[]): string {
    const line = (
        segments
            .join('\n')
            .split('\n')
            .find((candidate) => candidate.trim().length > 0) ?? ''
    )
        .replace(/[<>]/g, '')
        .trim();

    return line.length > YOUTUBE_TITLE_MAX
        ? `${line.slice(0, YOUTUBE_TITLE_MAX - 1).trimEnd()}…`
        : line;
}
