import { describe, expect, it } from 'vitest';

import { precheckAccount } from '@/lib/compose/precheck';
import { YOUTUBE_TITLE_MAX, youTubeFallbackTitle } from '@/lib/compose/youtube';
import type { Account, PlatformLimits } from '@/types/compose';

const youtubeLimits: PlatformLimits = {
    platform: 'youtube',
    maxLength: 5000,
    maxBytes: null,
    maxMedia: 1,
    requiresMedia: true,
    requiresVideo: true,
    maxMediaBytes: 0,
    allowedMime: [],
    threadMax: 1,
    maxImageDimensions: { width: 0, height: 0 },
    allowedVideoMime: ['video/mp4'],
    maxVideoBytes: 1_073_741_824,
    maxVideoDurationSeconds: 900,
    videoAspectRatioRange: null,
};

const channel: Account = {
    id: 'yt1',
    platform: 'youtube',
    handle: '@eventify',
    display_name: 'Eventify',
    avatar_url: null,
    max_text_length: 5000,
    x_premium: false,
};

function reasonsFor(mediaCount: number, hasVideo: boolean) {
    return precheckAccount({
        account: channel,
        segments: ['Teach the event AI your own PDFs'],
        autoSplit: false,
        mentions: [],
        mediaCount,
        hasVideo,
        format: 'feed',
        limits: youtubeLimits,
    });
}

describe('youTubeFallbackTitle', () => {
    it('uses the first non-empty line without angle brackets', () => {
        expect(youTubeFallbackTitle(['\n  Your <venue> screens\nmore'])).toBe(
            'Your venue screens',
        );
    });

    it('cuts a long line to the title limit', () => {
        const title = youTubeFallbackTitle(['a'.repeat(150)]);

        expect(title.length).toBe(YOUTUBE_TITLE_MAX);
        expect(title.endsWith('…')).toBe(true);
    });

    it('is empty when the post has no text', () => {
        expect(youTubeFallbackTitle(['', '  '])).toBe('');
    });
});

describe('YouTube precheck', () => {
    it('holds a post without a video', () => {
        expect(reasonsFor(0, false)).toContain('video_required');
    });

    it('holds an image instead of a video', () => {
        expect(reasonsFor(1, false)).toContain('video_required');
    });

    it('holds a video with an image beside it', () => {
        expect(reasonsFor(2, true)).toContain('video_required');
    });

    it('passes exactly one video', () => {
        expect(reasonsFor(1, true)).toEqual([]);
    });
});
