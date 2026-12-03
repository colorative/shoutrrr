<?php

declare(strict_types=1);

namespace App\Casts;

use App\Dto\Post\YouTubePostOptions;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;

/**
 * @implements CastsAttributes<YouTubePostOptions|null, YouTubePostOptions|array<string, mixed>|null>
 */
class YouTubePostOptionsCast implements CastsAttributes
{
    /**
     * @param  array<string, mixed>  $attributes
     */
    public function get(Model $model, string $key, mixed $value, array $attributes): ?YouTubePostOptions
    {
        if (! is_string($value)) {
            return null;
        }

        $decoded = json_decode($value, true);

        return YouTubePostOptions::fromArray(is_array($decoded) ? $decoded : null);
    }

    /**
     * @param  YouTubePostOptions|array<string, mixed>|null  $value
     * @param  array<string, mixed>  $attributes
     */
    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null) {
            return null;
        }

        $options = $value instanceof YouTubePostOptions ? $value : YouTubePostOptions::fromArray($value);

        return json_encode($options->toArray(), JSON_THROW_ON_ERROR);
    }
}
