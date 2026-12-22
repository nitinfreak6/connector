<?php

namespace App\Services;

use Illuminate\Support\Facades\Storage;

/**
 * Keeps copies of ERP product images at a public address, for systems that take an
 * image by URL (WareIQ). ERP images are not reachable from outside on their own.
 *
 * The file name is an HMAC of the image, so it cannot be guessed and the same image
 * is stored once. Served by ProductImageController (no storage:link needed).
 */
class ProductImageStore
{
    private const FOLDER = 'product-images';

    private const MAX_BYTES = 5 * 1024 * 1024;

    private const TYPES = [
        IMAGETYPE_PNG  => 'png',
        IMAGETYPE_JPEG => 'jpg',
        IMAGETYPE_GIF  => 'gif',
        IMAGETYPE_WEBP => 'webp',
    ];

    /**
     * @param  ?string  $base64  the image as the ERP returns it
     * @return ?string  its address, or null when there is no usable picture
     */
    public function publish(?string $base64): ?string
    {
        $bytes = base64_decode(preg_replace('/\s+/', '', (string) $base64), true);

        if ($bytes === false || $bytes === '' || strlen($bytes) > self::MAX_BYTES) {
            return null;
        }

        $extension = self::TYPES[@getimagesizefromstring($bytes)[2] ?? 0] ?? null;

        if ($extension === null) {
            return null;
        }

        $file = hash_hmac('sha256', $bytes, (string) config('app.key')) . '.' . $extension;

        if (!Storage::disk('local')->exists(self::FOLDER . '/' . $file)) {
            Storage::disk('local')->put(self::FOLDER . '/' . $file, $bytes);
        }

        return url('/api/product-images/' . $file);
    }

    /** Full path of a stored image, or null. $file is checked by the route. */
    public function path(string $file): ?string
    {
        $name = self::FOLDER . '/' . $file;

        return Storage::disk('local')->exists($name) ? Storage::disk('local')->path($name) : null;
    }
}
