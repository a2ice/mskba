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

    public function __construct(private readonly WebpImageNormalizer $normalizer) {}

    /** Only for the newly created court. Editing/replacement will have its own access checks. */
    public function storeNew(VenueCourt $court, string $contents): Media
    {
        if (($court->visual_settings['banner']['mode'] ?? null) !== 'image') {
            throw new InvalidArgumentException('Для зала не выбран баннер-изображение.');
        }
        $image = $this->normalizer->normalize($contents, 1024);
        $disk = 'public';
        $path = sprintf('venues/%d/courts/%d/banners/%s.webp', $court->venue_id, $court->id, Str::uuid());
        if (! Storage::disk($disk)->put($path, $image['contents'])) {
            throw new RuntimeException('Не удалось сохранить баннер.');
        }
        try {
            return DB::transaction(function () use ($court, $disk, $path, $image): Media {
                $locked = VenueCourt::query()->whereKey($court->id)->lockForUpdate()->firstOrFail();
                if ($locked->media()->where('collection', self::COLLECTION)->exists()) {
                    throw new InvalidArgumentException('У игровой зоны уже есть изображение баннера.');
                }

                return $locked->media()->create([
                    'collection' => self::COLLECTION,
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
            });
        } catch (Throwable $exception) {
            Storage::disk($disk)->delete($path);
            throw $exception;
        }
    }
}
