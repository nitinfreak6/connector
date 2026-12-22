<?php

namespace App\Http\Controllers;

use App\Services\ProductImageStore;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** Public address of a published product image (see ProductImageStore). */
class ProductImageController extends Controller
{
    public function __invoke(ProductImageStore $images, string $file): BinaryFileResponse
    {
        $path = $images->path($file);

        abort_if($path === null, 404);

        return response()->file($path, [
            'Cache-Control'          => 'public, max-age=31536000, immutable',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
