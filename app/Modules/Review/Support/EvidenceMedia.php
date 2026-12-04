<?php

declare(strict_types=1);

namespace App\Modules\Review\Support;

use App\Modules\Review\Models\Delivery;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * Mockups and videos attached to a delivery. Only types a browser can show
 * without running anything — detected from the bytes, never from the
 * client — so they can be served inline: no SVG, no HTML.
 */
final class EvidenceMedia
{
    public const MAX_MB = 200;

    /** @var array<string, string> mime => kind */
    public const ALLOWED = [
        'image/png' => 'image',
        'image/jpeg' => 'image',
        'image/webp' => 'image',
        'image/gif' => 'image',
        'video/mp4' => 'video',
        'video/webm' => 'video',
        'video/quicktime' => 'video',
    ];

    public static function sniff(string $path): ?string
    {
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($path) ?: null;

        return $mime !== null && isset(self::ALLOWED[$mime]) ? $mime : null;
    }

    public static function attach(Delivery $delivery, UploadedFile $file, ?string $caption): Media
    {
        $mime = self::sniff($file->getRealPath());
        if ($mime === null) {
            throw ValidationException::withMessages(['file' => 'Solo imágenes (png, jpg, webp, gif) o vídeos (mp4, webm, mov).']);
        }
        if ($file->getSize() > self::MAX_MB * 1024 * 1024) {
            throw ValidationException::withMessages(['file' => 'El fichero supera '.self::MAX_MB.' MB.']);
        }
        if ($delivery->getMedia('evidence')->count() >= 20) {
            throw ValidationException::withMessages(['file' => 'Una entrega admite como mucho 20 ficheros.']);
        }

        return $delivery->addMedia($file->getRealPath())
            ->usingFileName($file->hashName())
            ->usingName(mb_substr($caption ?: $file->getClientOriginalName(), 0, 200))
            ->withCustomProperties(['mime' => $mime, 'kind' => self::ALLOWED[$mime]])
            ->toMediaCollection('evidence', 'local');
    }

    /** @return list<array{id: int, kind: string, name: string, url: string, size: int}> */
    public static function present(Delivery $delivery): array
    {
        return $delivery->getMedia('evidence')->map(fn (Media $m): array => [
            'id' => $m->id,
            'kind' => (string) $m->getCustomProperty('kind', 'image'),
            'name' => $m->name,
            'url' => route('review.media', ['media' => $m->id]),
            'size' => (int) $m->size,
        ])->values()->all();
    }
}
