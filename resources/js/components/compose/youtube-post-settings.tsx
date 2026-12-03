import { PlatformGlyph } from '@/components/common/platform-glyph';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Switch } from '@/components/ui/switch';
import { YOUTUBE_TITLE_MAX } from '@/lib/compose/youtube';
import { cn } from '@/lib/utils';
import type { YouTubeOptions, YouTubePrivacyStatus } from '@/types/compose';

type Props = {
    options: YouTubeOptions;
    onChange: (options: YouTubeOptions) => void;
    /** Shown as the title's placeholder: what YouTube gets when it is left empty. */
    fallbackTitle: string;
};

const HINT_CLASS = 'text-[12px] leading-4 text-muted-foreground';
const ROW_CLASS = 'px-3 py-2.5';
const FIELD_LABEL_CLASS = 'text-[12.5px] font-medium';

const PRIVACY_OPTIONS: { value: YouTubePrivacyStatus; label: string }[] = [
    { value: 'public', label: 'Public' },
    { value: 'unlisted', label: 'Unlisted' },
    { value: 'private', label: 'Private' },
];

/**
 * The choices a YouTube upload needs beyond the post text, which becomes the
 * video description: its title, who can watch it, and its audience.
 */
export function YouTubePostSettings({
    options,
    onChange,
    fallbackTitle,
}: Props) {
    const set = (patch: Partial<YouTubeOptions>) =>
        onChange({ ...options, ...patch });

    return (
        <section
            aria-label="YouTube video settings"
            className="border-t border-border px-4 py-3 sm:px-[26px]"
        >
            <div className="divide-y divide-border overflow-hidden rounded-lg border border-border">
                <div className="flex min-h-10 items-center gap-2.5 bg-muted/40 px-3 py-2">
                    <span className="grid size-[18px] shrink-0 place-items-center rounded-[5px] bg-[#FF0000] text-white">
                        <PlatformGlyph
                            platform="youtube"
                            size={11}
                            className="text-white"
                        />
                    </span>
                    <p className={HINT_CLASS}>
                        The post text becomes the video description. A vertical
                        video of three minutes or less is posted as a Short.
                    </p>
                </div>

                <div
                    className={cn(
                        ROW_CLASS,
                        'grid items-center gap-x-4 gap-y-2.5 sm:grid-cols-[auto_minmax(0,1fr)]',
                    )}
                >
                    <Label
                        htmlFor="youtube-title"
                        className={FIELD_LABEL_CLASS}
                    >
                        Title
                    </Label>
                    <div className="space-y-1">
                        <Input
                            id="youtube-title"
                            value={options.title}
                            maxLength={YOUTUBE_TITLE_MAX}
                            placeholder={
                                fallbackTitle !== ''
                                    ? fallbackTitle
                                    : 'Video title'
                            }
                            onChange={(event) =>
                                set({
                                    // YouTube refuses angle brackets in a title.
                                    title: event.target.value.replace(
                                        /[<>]/g,
                                        '',
                                    ),
                                })
                            }
                            className="h-8 text-[13px]"
                        />
                        <p className={HINT_CLASS}>
                            {options.title === ''
                                ? 'Leave empty to use the first line of the post.'
                                : `${options.title.length} / ${YOUTUBE_TITLE_MAX}`}
                        </p>
                    </div>

                    <Label
                        htmlFor="youtube-privacy"
                        className={FIELD_LABEL_CLASS}
                    >
                        Visibility
                    </Label>
                    <Select
                        items={PRIVACY_OPTIONS}
                        value={options.privacy_status}
                        onValueChange={(value) =>
                            set({
                                privacy_status:
                                    (value as YouTubePrivacyStatus | null) ??
                                    'public',
                            })
                        }
                    >
                        <SelectTrigger
                            id="youtube-privacy"
                            size="sm"
                            className="w-full sm:w-56"
                        >
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            {PRIVACY_OPTIONS.map((option) => (
                                <SelectItem
                                    key={option.value}
                                    value={option.value}
                                >
                                    {option.label}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>

                    <span className={FIELD_LABEL_CLASS}>Notify</span>
                    <div className="flex items-center gap-2">
                        <Checkbox
                            id="youtube-notify"
                            checked={options.notify_subscribers}
                            onCheckedChange={(value) =>
                                set({ notify_subscribers: value === true })
                            }
                        />
                        <Label
                            htmlFor="youtube-notify"
                            className="text-[12.5px] font-normal"
                        >
                            Tell subscribers about this video
                        </Label>
                    </div>
                </div>

                <div
                    className={cn(
                        ROW_CLASS,
                        'flex items-start justify-between gap-4',
                    )}
                >
                    <div className="space-y-0.5">
                        <Label
                            htmlFor="youtube-kids"
                            className={FIELD_LABEL_CLASS}
                        >
                            Made for kids
                        </Label>
                        <p className={HINT_CLASS}>
                            YouTube requires this for every video. Turn it on
                            only if the video is directed at children.
                        </p>
                    </div>
                    <Switch
                        id="youtube-kids"
                        checked={options.made_for_kids}
                        onCheckedChange={(checked) =>
                            set({ made_for_kids: checked })
                        }
                    />
                </div>
            </div>
        </section>
    );
}
