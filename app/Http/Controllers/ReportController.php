<?php

namespace App\Http\Controllers;

use App\Enums\HousingServiceCodes;
use App\Enums\ReportCategory;
use App\Jobs\GoFetchReportDogJob;
use App\Jobs\Report\FetchCheckinCardsJob;
use App\Jobs\Report\GoFetchReports;
use App\Models\Dog;
use App\Models\Report;
use App\Models\RestBreak;
use App\Services\DepositReportBuilder;
use App\Services\FetchDataService;
use App\Services\JournalEntryTransformer;
use Carbon\Carbon;
use DOMDocument;
use DOMXPath;
use Exception;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;
use Inertia\Response;

class ReportController extends Controller
{
    public function __construct(
        private readonly FetchDataService        $fetchDataService,
        private readonly JournalEntryTransformer $journalTransformer,
        private readonly DepositReportBuilder    $depositBuilder,
    )
    {
    }

    public function checkinIndex(): Response
    {
        return Inertia::render('Reports/CheckinCards');
    }

    public function fetchCheckin(Request $request): JsonResponse
    {
        $validated = $request->validate(['date' => 'required|date', 'include_in_house' => 'boolean']);

        $report = Report::updateOrCreate(
            ['username' => 'checkin', 'report_date' => $validated['date']],
            ['data' => ['complete' => false]]
        );

        FetchCheckinCardsJob::dispatch((string)$report->id, $validated['date'], (bool)($validated['include_in_house'] ?? false));

        return response()->json($report);
    }

    public function checkinResults($reportId): JsonResponse
    {
        $report = Report::findOrFail($reportId);
        return response()->json(['data' => $report->data ?? []]);
    }

    public function depositIndex(): Response
    {
        return Inertia::render('DepositFinder/Report');
    }

    public function fetchDeposit(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'date' => 'required|date',
        ]);

        try {
            $cookies = $this->fetchDataService->authenticateUser(
                config('services.gingr.username'),
                config('services.gingr.password')
            );

            $report = Report::updateOrCreate(
                ['username' => config('services.gingr.username'), 'report_date' => $validated['date']],
                ['data' => []]
            );

            GoFetchReports::dispatch((string)$report->id, $cookies);

            return response()->json($report);

        } catch (Exception $e) {
            return response()->json([
                'error' => 'Fetching failed',
                'output' => $e->getMessage(),
            ], 500);
        }
    }

    public function depositResults($reportId): JsonResponse
    {
        $report = Report::findOrFail($reportId);
        $report->data = $this->depositBuilder->build($report->data ?? []);
        return response()->json($report);
    }

    public function dailyIndex(string $date = null): Response
    {
        $today = $date ? Carbon::parse($date)->startOfDay() : Carbon::today();
        $isoDate = $today->toDateString();

        $rows = [];
        try {
            $html = $this->fetchDataService->fetchServicesByDate($today->format('m/d/Y'));
            $rows = $this->parseServicesByDate($html);
        } catch (Exception $e) {
            Log::warning('dailyReports: fetch failed: ' . $e->getMessage());
        }

        $petIds = collect($rows)->pluck('pet_id')->unique();
        $dogs = Dog::whereIn('pet_id', $petIds)->with(['allergies', 'cabin'])->get()->keyBy('pet_id');

        $pendingPetIds = [];
        $buildEntry = function (array $row) use ($dogs, $isoDate, &$pendingPetIds): array {
            $dog = $dogs->get($row['pet_id']);
            $cached = Cache::get("report_dog_{$row['pet_id']}_{$isoDate}");

            if (!$cached) {
                $pendingPetIds[] = $row['pet_id'];
                if ($dog?->account_id) {
                    GoFetchReportDogJob::dispatch($dog->account_id, $isoDate, [$row['pet_id']]);
                }
            }

            return [
                'pet_id' => $row['pet_id'],
                'display_name' => trim(preg_replace('/\s*\(.+\)\s*$/', '', $dog?->display_name ?? $row['pet_name'])),
                'breed' => $row['breed'],
                'gender' => $cached['gender'] ?? $dog?->gender,
                'weight' => $cached['weight'] ?? $dog?->weight,
                'size_letter' => $cached['size_letter'] ?? $dog?->size_letter,
                'cabin' => $dog?->cabin,
                'allergies' => $cached ? collect($cached['allergies']) : ($dog?->allergies ?? collect()),
                'report_category' => ReportCategory::fromServiceName($row['service_name'])->value,
                'service_name' => $row['service_name'],
                'assigned_to' => $row['assigned_to'],
                'scheduled_start' => $row['scheduled_start'],
            ];
        };

        $entries = collect($rows)->map($buildEntry);

        $sortByTimeThenName = fn($col) => $col
            ->sortBy('display_name')
            ->sortBy(fn($e) => $e['scheduled_start'] ?? '9999-99-99')
            ->values();

        $interviews = Dog::with(['allergies'])
            ->where('housing_code', HousingServiceCodes::INTV->value)
            ->whereDate('checkin', $today)
            ->get();

        $boarding = Dog::inHouse()
            ->whereIn('housing_code', [HousingServiceCodes::BRDC->value, HousingServiceCodes::BRDL->value])
            ->whereDate('checkin', $today)
            ->with(['allergies', 'cabin'])
            ->get()
            ->sortBy('firstname')
            ->values();

        $daycare = Dog::inHouse()
            ->whereIn('housing_code', [HousingServiceCodes::DCFD->value, HousingServiceCodes::DCHD->value])
            ->whereDate('checkin', $today)
            ->with(['allergies', 'cabin'])
            ->get()
            ->sortBy('firstname')
            ->values();

        return Inertia::render('Reports/DailyReports', [
            'date' => $today->format('l, F j, Y'),
            'iso_date' => $isoDate,
            'pending_pet_ids' => $pendingPetIds,
            'fsg' => $sortByTimeThenName($entries->filter(fn($e) => $e['report_category'] === ReportCategory::FSG->value)),
            'enrichment' => $sortByTimeThenName($entries->filter(fn($e) => $e['report_category'] === ReportCategory::Enrichment->value)),
            'bath' => $sortByTimeThenName($entries->filter(fn($e) => in_array($e['report_category'], [ReportCategory::Bath->value, ReportCategory::Nail->value]))),
            'interviews' => $interviews->sortBy('display_name')->sortBy('checkin')->values(),
            'boarding' => $boarding,
            'daycare' => $daycare,
        ]);
    }

    public function dailyDogData(string $date, Request $request): JsonResponse
    {
        $ids = $request->query('ids', []);
        $result = [];
        foreach ($ids as $petId) {
            $data = Cache::get("report_dog_{$petId}_{$date}");
            if ($data) {
                $result[$petId] = $data;
            }
        }
        return response()->json($result);
    }

    private function parseServicesByDate(string $html): array
    {
        $services = [];

        $dom = new DOMDocument();
        libxml_use_internal_errors(true);
        $dom->loadHTML($html);
        libxml_clear_errors();

        $xpath = new DOMXPath($dom);
        $rows = $xpath->query('//tr[.//*[contains(@class,"completeCheck") and @data-id]]');

        foreach ($rows as $row) {
            $checkNode = $xpath->query('.//*[contains(@class,"completeCheck") and @data-id]', $row)->item(0);
            $serviceId = (int)($checkNode?->getAttribute('data-id') ?? 0);
            if (!$serviceId) continue;

            $tds = $xpath->query('./td', $row);
            if ($tds->length < 12) continue;

            $link = $xpath->query('.//a[contains(@href,"/animals/view/id/")]', $tds->item(3))->item(0);
            if (!$link) continue;
            preg_match('~/animals/view/id/(\d+)~', $link->getAttribute('href'), $animalMatch);
            $petId = (int)($animalMatch[1] ?? 0);
            if (!$petId) continue;
            $linkText = trim(preg_replace('/\s+/', ' ', $link->textContent));
            preg_match('/\((.+)\)\s*$/', $linkText, $breedMatch);
            $breed = $breedMatch[1] ?? null;
            $petName = trim(preg_replace('/\s*\(.+\)\s*$/', '', $linkText));

            $boldNode = $xpath->query('.//*[contains(@class,"font-bold")]', $tds->item(1))->item(0);
            $name = trim($boldNode?->textContent ?? '');
            $name = trim(preg_replace('/ (?:Starting At: )?@.+$/', '', $name));
            if (!$name) continue;

            $timeText = trim(preg_replace('/\s+/', ' ', $tds->item(11)->textContent));
            $scheduledStart = $timeText ? Carbon::createFromFormat('l, n/j/Y g:i a', $timeText) : null;

            $assignedTo = trim(preg_replace('/\s+/', ' ', $tds->item(10)->textContent)) ?: null;

            $services[] = [
                'service_id' => $serviceId,
                'pet_id' => $petId,
                'pet_name' => $petName,
                'breed' => $breed,
                'service_name' => $name,
                'assigned_to' => $assignedTo,
                'scheduled_start' => $scheduledStart,
            ];
        }

        return $services;
    }

    public function journalIndex(): Response
    {
        return Inertia::render('JournalEntry/Index');
    }

    public function deleteBreak(RestBreak $restBreak): \Illuminate\Http\RedirectResponse
    {
        $restBreak->reasons()->detach();
        $restBreak->delete();
        return back();
    }

    public function lobby(string $from = null, string $to = null): Response
    {
        $from = $from ? Carbon::parse($from)->startOfDay() : Carbon::today()->startOfDay();
        $to = $to ? Carbon::parse($to)->endOfDay() : $from->copy()->endOfDay();

        $breaks = RestBreak::with(['breakType', 'reasons', 'dog', 'employee'])
            ->whereHas('breakType', fn($q) => $q->where('is_reported', true))
            ->whereHas('reasons')
            ->whereBetween('started_at', [$from, $to])
            ->orderBy('dog_name')
            ->orderBy('started_at')
            ->get();

        return Inertia::render('Reports/RestBreaks', [
            'breaks' => $breaks,
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
        ]);
    }

    public function journalTransform(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'date' => 'required|date',
            'bank_account' => 'required|string|max:255',
            'csv' => 'required|file|mimes:csv,txt|max:2048',
        ]);

        $content = file_get_contents($request->file('csv')->getRealPath());
        $result = $this->journalTransformer->transform($content, $validated['date'], $validated['bank_account']);

        return response()->json($result);
    }


}
