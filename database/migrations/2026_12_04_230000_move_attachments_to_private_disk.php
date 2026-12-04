<?php

declare(strict_types=1);

use App\Modules\Cycles\Models\CycleResource;
use App\Modules\Issues\Models\IssueResource;
use App\Modules\Projects\Models\ProjectResource;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Storage;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * Attachments used to live on the public disk, served straight from
 * /storage on AIMS's own origin, so an uploaded .html or .svg ran as the
 * person who opened it. They now live on the private disk and are only
 * downloaded through ResourceFileController. Move the existing ones.
 */
return new class extends Migration
{
    public function up(): void
    {
        Media::query()
            ->where('collection_name', 'attachment')
            ->where('disk', 'public')
            ->whereIn('model_type', [IssueResource::class, ProjectResource::class, CycleResource::class])
            ->each(function (Media $media): void {
                $path = $media->getPathRelativeToRoot();
                $public = Storage::disk('public');

                if ($public->exists($path)) {
                    Storage::disk('local')->writeStream($path, $public->readStream($path));
                    $public->delete($path);
                }

                $media->forceFill(['disk' => 'local', 'conversions_disk' => 'local'])->save();
            });
    }

    public function down(): void
    {
        // One way: putting attachments back on the public disk would reopen the hole.
    }
};
