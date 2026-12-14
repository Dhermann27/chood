<?php

use App\Http\Controllers\AssignmentController;
use App\Http\Controllers\DataController;
use App\Http\Controllers\MapController;
use App\Http\Controllers\PhotoController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\TaskController;
use App\Jobs\GoFetchListJob;
use App\Jobs\MarkCabinsForCleaningJob;
use App\Jobs\WIW\GoFetchShiftsJob;
use App\Models\Cabin;
use App\Models\CleaningStatus;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

Route::get('/photos/{filename}', [PhotoController::class, 'serve']);

Route::get('/', function () {
    return Inertia::render('Welcome', [
        'canLogin' => Route::has('login'),
        'canRegister' => Route::has('register'),
        'thedate' => DB::table('migrations')->select(DB::raw('NOW() AS now'))->first(),
        'laravelVersion' => Application::VERSION,
        'phpVersion' => PHP_VERSION,
    ]);
});

Route::get('/fullmap{i?}', [MapController::class, 'fullmap'])->where('i', '1|2|3');
Route::get('/rowmap{i}', [MapController::class, 'rowmap'])->where('i', 'first|mid|last');
Route::get('/yardmap{i}', [MapController::class, 'yardmap'])->where('i', 'small|large');
Route::get('/mealmap', [MapController::class, 'mealmap']);
Route::get('/groommap', [MapController::class, 'groommap']);


Route::prefix('reports')->group(function () {
    Route::prefix('daily')->group(function () {
        Route::get('/{date?}', [ReportController::class, 'dailyIndex'])->where('date', '\d{4}-\d{2}-\d{2}');
        Route::get('/{date}/dogs', [ReportController::class, 'dailyDogData'])->where('date', '\d{4}-\d{2}-\d{2}');
    });
    Route::prefix('journal')->group(function () {
        Route::get('/', [ReportController::class, 'journalIndex']);
        Route::post('/transform', [ReportController::class, 'journalTransform']);
    });
    Route::prefix('deposit')->group(function () {
        Route::get('/', [ReportController::class, 'depositIndex']);
        Route::post('/fetch', [ReportController::class, 'fetchDeposit']);
        Route::get('/results/{i}', [ReportController::class, 'depositResults']);
    });
    Route::prefix('checkin')->group(function () {
        Route::get('/', [ReportController::class, 'checkinIndex']);
        Route::post('/fetch', [ReportController::class, 'fetchCheckin']);
        Route::get('/results/{id}', [ReportController::class, 'checkinResults']);
    });
    Route::get('/restbreaks/{from?}/{to?}', [ReportController::class, 'lobby'])
        ->where(['from' => '\d{4}-\d{2}-\d{2}', 'to' => '\d{4}-\d{2}-\d{2}']);
    Route::delete('/restbreaks/{restBreak}', [ReportController::class, 'deleteBreak']);
});

Route::prefix('supervisor')->group(function () {
    Route::get('/', [TaskController::class, 'supervisor']);
    Route::get('/data/{checksum?}', [TaskController::class, 'supervisorData'])
        ->where('checksum', '[a-f0-9]{32}');
});

Route::prefix('task')->group(function () {
    Route::get('/', [TaskController::class, 'index']);
    Route::get('/data/{checksum?}', [TaskController::class, 'getData'])
        ->where('checksum', '[a-f0-9]{32}');
    Route::post('/cleanCabin', [TaskController::class, 'markCleaned']);
    Route::post('/assignCabin', [TaskController::class, 'assignDogsToCabin']);
    Route::post('/setLunch', [TaskController::class, 'setLunch']);
    Route::post('/startBreak', [TaskController::class, 'startBreak']);
    Route::post('/markReturned/{dogId}', [TaskController::class, 'markReturned']);
    Route::post('/moveDog', [TaskController::class, 'moveDogs']);
    Route::post('/assignFeedingCabin', [TaskController::class, 'assignFeedingCabin']);
    Route::delete('/assignFeedingCabin', [TaskController::class, 'clearFeedingCabin']);

});

Route::prefix('api')->group(function () {
    Route::get('/fullmap/{checksum?}', [DataController::class, 'fullmap'])
        ->where('checksum', '[a-f0-9]{32}');
    Route::get('/yardmap{size}/{checksum?}', [DataController::class, 'yardmap'])->where([
        'size' => 'small|large',
        'checksum' => '[a-f0-9]{32}'
    ]);
    Route::get('/mealmap/{checksum?}', [DataController::class, 'mealmap'])
        ->where('checksum', '[a-f0-9]{32}');
    Route::post('/mealmap/markActive', [DataController::class, 'markActiveYards']);
    Route::post('/mealmap/recalculateRotation', [DataController::class, 'recalculateRotation']);
    Route::post('/mealmap/yard', [DataController::class, 'assignYard']);
    Route::post('/mealmap/break', [DataController::class, 'assignBreak']);
    Route::post('/mealmap/refreshShifts', [DataController::class, 'refreshShifts']);

    Route::get('/groommap/{checksum?}', [DataController::class, 'groommap'])
        ->where('checksum', '[a-f0-9]{32}');

    Route::post('/dog', [AssignmentController::class, 'storeAssignment']);
    Route::put('/dog', [AssignmentController::class, 'updateAssignment']);
    Route::delete('/dog', [AssignmentController::class, 'deleteAssignment']);
    Route::delete('/assignFeedingCabin', [TaskController::class, 'clearFeedingCabin']);

});

Route::get('/current-time', function () {
    return DB::table('migrations')->select(DB::raw('NOW() AS now'))->first();
});

if (app()->environment('local')) {
    Route::get('/markForCleaning', function () {
        $cabinIds = Cabin::inRandomOrder()->limit(12)->pluck('id');

        // Use the factory to create 12 cleaning statuses
        foreach ($cabinIds as $cabinId) {
            CleaningStatus::factory()->create([
                'cabin_id' => $cabinId, // Assign each unique cabin ID
            ]);
        }
        return 'Rando cabins marked for cleaning';
    });
    Route::get('/markForCleaningJob', function () {
        MarkCabinsForCleaningJob::dispatchSync();
        return 'Cleaning jobbed';
    });
    Route::get('/sync', function () {
        GoFetchListJob::dispatchSync();
        return 'Sync complete';
    });
    Route::get('/syncShifts', function () {
        GoFetchShiftsJob::dispatchSync();
        return 'Shifts synced';
    });
}

Route::get('/note', function () {
    return view('note');
});

Route::get('/dashboard', function () {
    return Inertia::render('Dashboard');
})->middleware(['auth', 'verified'])->name('dashboard');

Route::middleware('auth')->group(function () {
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');
});

require __DIR__ . '/auth.php';

