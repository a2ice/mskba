<?php

namespace App\Modules\Venue\Application\Services;

use App\Modules\Media\Application\Services\WebpImageNormalizer;
use App\Modules\Media\Domain\Models\Media;
use App\Modules\Venue\Domain\Models\VenueCourt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

final class VenueCourtBannerManager
{
    public const COLLECTION = 'court_banner';
    public const LOGO_COLLECTION = 'court_center_logo';

    public function __construct(private readonly WebpImageNormalizer $normalizer) {}

    /** Only for the newly created court. Editing/replacement will have its own access checks. */
    public function storeNew(VenueCourt $court, string $contents, string $collection = self::COLLECTION, bool $replace = false): Media
    {
        $enabled = match ($collection) {
            self::COLLECTION => ($court->visual_settings['banner']['mode'] ?? null) === 'image',
            self::LOGO_COLLECTION => (bool) ($court->visual_settings['center_logo']['enabled'] ?? false),
            default => false,
        };
        if (! $enabled) {
            throw new InvalidArgumentException('Для зала не выбран баннер-изображение.');
        }
        $image = $collection === self::LOGO_COLLECTION
            ? $this->normalizer->normalize($contents, 2048, quality: 94)
            : $this->normalizer->normalize($contents, 1024);
        $disk = 'public';
        $path = sprintf('venues/%d/courts/%d/%s/%s.webp', $court->venue_id, $court->id, $collection === self::LOGO_COLLECTION ? 'logos' : 'banners', Str::uuid());
        if (! Storage::disk($disk)->put($path, $image['contents'])) {
            throw new RuntimeException('Не удалось сохранить баннер.');
        }
        try {
            return DB::transaction(function () use ($court, $disk, $path, $image, $collection, $replace): Media {
                $locked = VenueCourt::query()->whereKey($court->id)->lockForUpdate()->firstOrFail();
                $previous = $locked->media()->where('collection', $collection)->get();
                if ($previous->isNotEmpty() && ! $replace) {
                    throw new InvalidArgumentException('У игровой зоны уже есть изображение баннера.');
                }

                $media = $locked->media()->create([
                    'collection' => $collection,
                    'source' => 'upload',
                    'disk' => $disk,
                    'path' => $path,
                    'mime' => $image['mime'],
                    'size' => strlen($image['contents']),
                    'width' => $image['width'],
                    'height' => $image['height'],
                    'is_featured' => false,
                    'sort_order' => 0,
                ]);
                // Preserve old files for the existing soft-deletion/audit lifecycle.
                foreach ($previous as $old) {
                    $old->delete();
                }
                return $media;
            });
        } catch (Throwable $exception) {
            Storage::disk($disk)->delete($path);
            throw $exception;
        }
    }
}
