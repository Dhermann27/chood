<?php

namespace App\Http\Controllers;

use App\Models\Dog;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Log;

class PhotoController extends Controller
{
    public function serve(string $filename): RedirectResponse
    {
        $dog = Dog::whereNotNull('photoUri')
            ->whereRaw("SUBSTRING_INDEX(photoUri, '?', 1) LIKE ?", ['%/' . $filename])
            ->first();

        if (!$dog) {
            Log::warning("PhotoController: no dog found for filename '$filename'");
            abort(404);
        }

        return redirect($dog->getRawOriginal('photoUri'));
    }
}
