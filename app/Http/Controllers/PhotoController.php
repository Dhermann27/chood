<?php

namespace App\Http\Controllers;

use App\Models\Dog;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Log;

class PhotoController extends Controller
{
    public function serve(string $filename): RedirectResponse
    {
        // GCS encodes spaces as %20 but leaves other filename chars (parens, etc.) unencoded
        $encoded = str_replace(' ', '%20', $filename);
        $dog = Dog::whereNotNull('photoUri')
            ->whereRaw("LOCATE(?, SUBSTRING_INDEX(photoUri, '?', 1)) > 0", ['/' . $encoded])->first();

        if (!$dog) {
            Log::warning("PhotoController: no dog found for filename '$filename'");
            abort(404);
        }

        return redirect($dog->getRawOriginal('photoUri'));
    }
}
