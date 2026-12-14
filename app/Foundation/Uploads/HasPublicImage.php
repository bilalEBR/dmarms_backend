<?php

namespace App\Foundation\Uploads;

use Illuminate\Support\Facades\Storage;

/**
 * Adds a public `image_url` accessor to any model with an `image_path`.
 */
trait HasPublicImage
{
    public function getImageUrlAttribute(): ?string
    {
        if (! $this->image_path) {
            return null;
        }

        return Storage::disk(config('uploads.disk', 'public'))->url($this->image_path);
    }
}
