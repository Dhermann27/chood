<?php

namespace App\Http\Controllers;

use App\Models\Dog;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class PhotoController extends Controller
{
    public function serve(string $filename): Response
    {
        $dog = Dog::whereNotNull('photoUri')->whereRaw('photoUri LIKE ?', ['%' . $filename])->first();

        if (!$dog) abort(404);

        $rawUrl = $dog->getRawOriginal('photoUri');
        $cdn = Http::timeout(10)->get($rawUrl);

        if (!$cdn->successful()) {
            Log::warning("PhotoController: CDN fetch failed [{$cdn->status()}]: $rawUrl");
            abort(404);
        }

        $path = public_path('photos/' . $filename);
        file_put_contents($path, $cdn->body());

        return response($cdn->body(), 200)
            ->header('Content-Type', $cdn->header('Content-Type') ?: 'image/jpeg')
            ->header('Cache-Control', 'public, max-age=2592000, immutable');
    }
}
