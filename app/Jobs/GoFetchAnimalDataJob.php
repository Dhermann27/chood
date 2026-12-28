<?php

namespace App\Jobs;

use App\Models\Allergy;
use App\Models\Breed;
use App\Models\Dog;
use App\Models\Feeding;
use App\Models\Medication;
use App\Models\Owner;
use App\Models\Timeslot;
use App\Services\FetchDataService;
use Exception;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use App\Traits\ParsesAnimalNotes;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class GoFetchAnimalDataJob implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels, ParsesAnimalNotes;

    public int $tries = 3;

    public function __construct(protected string $ownerId)
    {
    }

    public function uniqueId(): string
    {
        return 'animal_owner' . $this->ownerId;
    }

    public function backoff(): int
    {
        return (int) config('services.gingr.job_backoff');
    }

    public function handle(FetchDataService $fetchDataService): void
    {
        $url = config('services.gingr.uris.ownerData') . $this->ownerId;

        try {
            $output = $fetchDataService->fetchWithSession($url);
        } catch (Exception $e) {
            if (in_array($e->getCode(), [404, 500])) {
                Log::warning("GoFetchAnimalDataJob skipping owner {$this->ownerId}: {$e->getMessage()}");
                return;
            }
            Cache::forget('gingr_session_cookies');
            throw $e;
        }

        $ownerRow = $output['owner'] ?? [];
        $owner = Owner::updateOrCreate(
            ['gingr_owner_id' => $this->ownerId],
            [
                'first_name' => $ownerRow['first_name'] ?? null,
                'last_name' => $ownerRow['last_name'] ?? null,
                'cell_phone' => $ownerRow['cell_phone'] ?? null,
                'emergency_contact_name' => $ownerRow['emergency_contact_name'] ?? null,
                'emergency_contact_phone' => $ownerRow['emergency_contact_phone'] ?? null,
            ]
        );

        $timeslots = Timeslot::pluck('id', 'gingr_label');
        $breeds = Breed::pluck('name', 'gingr_breed_id');

        if (empty($output['animals'])) {
            return;
        }

        foreach ($output['animals'] as $animal) {
            $petId = $animal['system_id'];
            $dog = Dog::where('pet_id', $petId)->first();
            if (!$dog) continue;

            $breedId = (string)($animal['breed'] ?? '');
            $dog->update([
                'owner_id' => $owner->id,
                'color' => $animal['color_and_markings_gingr'] ?? null,
                'breed' => $breedId ? ($breeds->get($breedId) ?? null) : null,
                'gender' => match ($animal['gender'] ?? null) {
                    'Male' => 'M',
                    'Female' => 'F',
                    default => null,
                },
            ]);

            $feedingSchedule = $animal['feeding_schedule'] ?? null;
            $dog->update([
                'food_type' => $feedingSchedule['foodType']['label'] ?? null,
                'feeding_method' => $feedingSchedule['feedingMethod']['label'] ?? null,
                'feeding_notes' => trim($feedingSchedule['feedingNotes'] ?? '') ?: null,
            ]);

            $this->getAllergies($petId, $animal['allergies'] ?? null);
            $this->getMedications($petId, $animal, $timeslots);
            $this->getFeedings($petId, $feedingSchedule, $timeslots);
            $this->cachePhoto($dog, $fetchDataService);
        }

        Dog::where('account_id', $this->ownerId)->whereNull('checked_out_at')->update(['last_checked_at' => now()]);

        $delay = config('services.gingr.queue_delay');
        usleep(mt_rand($delay, $delay + 1000) * 1000);
    }

    private function cachePhoto(Dog $dog, FetchDataService $fetchDataService): void
    {
        $rawUrl = $dog->getRawOriginal('photoUri');
        if (!$rawUrl) return;

        $path = public_path('photos/' . urldecode(basename(parse_url($rawUrl, PHP_URL_PATH))));
        if (file_exists($path) && filesize($path) > 0) return;

        try {
            $response = $fetchDataService->fetchPhoto($rawUrl);
            if ($response->successful()) {
                file_put_contents($path, $response->body());
            } else {
                Log::warning("GoFetchAnimalDataJob: photo cache failed [{$response->status()}] for pet {$dog->pet_id}: $rawUrl");
            }
        } catch (Exception $e) {
            Log::warning("GoFetchAnimalDataJob: photo cache failed for pet {$dog->pet_id}: " . $e->getMessage());
        }
    }

    private function getAllergies(string $petId, ?string $allergiesHtml): void
    {
        Allergy::where('pet_id', $petId)->delete();

        $text = $allergiesHtml ? trim(strip_tags($allergiesHtml)) : '';
        if ($text !== '' && !$this->isBoilerplate($text)) {
            Allergy::create(['pet_id' => $petId, 'description' => $text]);
        }
    }

    private function resolveTimeslot(string $label, Collection $timeslots): ?int
    {
        $name = trim(explode(' - ', ltrim($label, '*'))[0]);
        $value = $timeslots->get($name);
        return $value !== null ? (int)$value : null;
    }

    private function getMedications(string $petId, array $animal, Collection $timeslots): void
    {
        Medication::where('pet_id', $petId)->delete();

        // Predefined medical condition
        $condition = trim($animal['medical_condition'] ?? '');
        if ($condition !== '' && !$this->isBoilerplate($condition)) {
            Medication::create([
                'pet_id' => $petId,
                'type' => 'Medical Condition',
                'description' => $condition,
            ]);
        }

        // Free-text other condition
        $otherCondition = trim($animal['medical_conditions_please_explain'] ?? '');
        if ($otherCondition !== '' && !$this->isBoilerplate($otherCondition)) {
            Medication::create([
                'pet_id' => $petId,
                'type' => 'Medical Condition',
                'description' => $otherCondition,
            ]);
        }

        // Handling note
        $handlingNote = trim($animal['medication_schedule']['medicationNotes'] ?? '');
        if ($handlingNote !== '' && !$this->isBoilerplate($handlingNote)) {
            Medication::create([
                'pet_id' => $petId,
                'type' => 'Handling',
                'description' => $handlingNote,
            ]);
        }

        // Individual medication schedules
        foreach ($animal['medication_schedule']['medicationSchedules'] ?? [] as $schedule) {
            $timeslotId = $this->resolveTimeslot($schedule['medicationSchedule']['label'] ?? '', $timeslots);

            foreach ($schedule['medications'] ?? [] as $med) {
                Medication::create([
                    'medication_id' => $med['id'],
                    'pet_id' => $petId,
                    'type_id' => $med['medicationType']['value'] ?? null,
                    'type' => $med['medicationType']['label'] ?? '',
                    'timeslot_id' => $timeslotId,
                    'quantity' => $med['medicationAmount']['label'] ?? null,
                    'unit' => $med['medicationUnit']['label'] ?? null,
                    'start_date' => $med['start_date'] ?: null,
                    'end_date' => $med['end_date'] ?: null,
                    'description' => $this->cleanHtml($med['medicationNotes'] ?? '') ?: null,
                ]);
            }
        }
    }

    private function cleanHtml(string $text): string
    {
        return trim(html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    private function getFeedings(string $petId, ?array $feedingSchedule, Collection $timeslots): void
    {
        Feeding::where('pet_id', $petId)->where('is_task', 0)->delete();

        if (!$feedingSchedule) return;

        foreach ($feedingSchedule['feedingSchedules'] ?? [] as $schedule) {
            Feeding::create([
                'feeding_id' => $schedule['id'],
                'pet_id' => $petId,
                'timeslot_id' => $this->resolveTimeslot($schedule['feedingSchedule']['label'] ?? '', $timeslots),
                'quantity' => $schedule['feedingAmount']['label'] ?? null,
                'unit' => $schedule['feedingUnit']['label'] ?? null,
                'description' => $this->cleanHtml($schedule['feedingInstructions'] ?? '') ?: null,
            ]);
        }
    }
}
