<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Who can watch an uploaded video (`status.privacyStatus` on videos.insert).
 *
 * Videos uploaded through an API project that Google has not audited are
 * locked to private whatever is chosen here, until the project passes
 * YouTube's API compliance audit.
 */
enum YouTubePrivacyStatus: string
{
    case Public = 'public';
    case Unlisted = 'unlisted';
    case Private = 'private';

    public function label(): string
    {
        return match ($this) {
            self::Public => 'Public',
            self::Unlisted => 'Unlisted',
            self::Private => 'Private',
        };
    }
}
