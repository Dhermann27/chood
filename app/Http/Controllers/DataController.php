<?php

namespace App\Http\Controllers;

use App\Enums\YardCodes;
use App\Enums\YardIds;
use App\Jobs\WIW\GoFetchShiftsJob;
use App\Models\CleaningStatus;
use App\Models\Dog;
use App\Models\Employee;
use App\Models\EmployeeYardRotation;
use App\Models\Feeding;
use App\Models\Rotation;
use App\Models\RotationYardView;
use App\Models\Shift;
use App\Models\Timeslot;
use App\Models\Yard;
use App\Services\RotationSettings;
use App\Traits\ChoodTrait;
use Carbon\Carbon;
use Exception;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

class DataController extends Controller
{
    private const array BREAK_COLUMNS = ['next_first_break', 'next_lunch_break', 'next_second_break'];
    private const int FLOATER_YARD_ID = 999;
    use ChoodTrait;

    // TODO: add a dedicated endpoint to fetch unassigned non-boarding dogs fresh when the assignment modal opens
    public function fullmap(?string $checksum = null): JsonResponse
    {
        $dogs = $this->getDogsByCabin();
        $statuses = CleaningStatus::whereNull('completed_at')->pluck('cleaning_type', 'cabin_id')->toArray();
        $sectionCounts = $this->getSectionCounts();
        $new_checksum = md5($dogs->toJson() . json_encode($statuses) . json_encode($sectionCounts));
        if ($checksum !== $new_checksum) {
            $response = [
                'dogs' => $dogs,
                'statuses' => $statuses,
                'sectionCounts' => array_merge($sectionCounts, ['in_house' => Dog::inHouse()->count()]),
                'checksum' => $new_checksum,
            ];

            return response()->json($response);
        }
        return response()->json(false);
    }

    public function mealmap(?string $checksum = null): JsonResponse
    {
        $preset = RotationSettings::get();

        $rotations = Rotation::forToday()->get(['id', 'is_midday', 'start_time']);

        $openByRotation = $rotations->mapWithKeys(function ($r) use ($preset) {
            $allowed = $preset->allowedYards(false); // (bool)$r->is_midday); Display all assignments
            $allowed[] = YardIds::FLOAT->value;
            return [$r->id => array_values(array_unique($allowed))];
        });

        $headerYardIds = Yard::whereIn('id', $openByRotation->flatten()->unique()->all())
            ->orderBy('display_order')->pluck('id');

        $assignments = RotationYardView::query()->get(['rotation_id', 'yard_id', 'wiw_user_id', 'first_name'])
            ->groupBy('rotation_id')->map(fn($group) => $group->mapWithKeys(fn($row) => [
                $row->yard_id => $row->wiw_user_id ?
                    ['wiw_user_id' => $row->wiw_user_id, 'first_name' => $row->first_name,] : null,
            ]));


        $breaks = Shift::whereIn('role', ['Camp Counselor', 'Camp Counselor In Training', 'Supervisor'])
            ->with('employee')->get()->map(function ($shift) {
                return [
                    'wiw_user_id' => $shift->employee->wiw_user_id,
                    'first_name' => $shift->employee->first_name,
                    'shift_start' => $shift->start_time,
                    'shift_end' => $shift->end_time,
                    'next_first_break' => $shift->next_first_break ? Carbon::parse($shift->next_first_break)->format('h:ia') : null,
                    'next_lunch_break' => $shift->next_lunch_break ? Carbon::parse($shift->next_lunch_break)->format('h:ia') : null,
                    'next_second_break' => $shift->next_second_break ? Carbon::parse($shift->next_second_break)->format('h:ia') : null,
                ];
            })->sortBy('first_name')->values();

        $lunchDogs = Feeding::select('id', 'pet_id', 'quantity', 'unit', 'description')->whereHas('dog', fn($q) => $q->inHouse())->where(function ($query) {
            $query->where('is_task', 1)->orWhere('timeslot_id', Timeslot::LUNCH);
        })->with('dog')->get()->unique('pet_id')->map(function ($feeding) {
            $dog = $feeding->dog;
            if (!$dog) return null; // safety
            $parts = array_filter([$feeding->quantity, $feeding->unit, $feeding->description], fn($p) => trim($p ?? '') !== '*See Notes*');
            $dog->lunch_notes = implode(' ', $parts);
            return $dog->lunch_notes !== '' ? $dog : null;
        })->filter()->sortBy('cabin_id')->values();

        $medicatedDogs = Dog::inHouse()->where(function ($query) {
            $query->whereHas('medications')->orWhereHas('allergies');
        })->with('medications.timeslot', 'allergies')->orderBy('cabin_id')->get();

        $groupedEmployees = Employee::with('shifts')->orderBy('first_name')->get()
            ->groupBy(function ($employee) {
                return $employee->shifts->contains(fn($s) => Carbon::parse($s->start_time)->isToday()) ? 'Scheduled' : 'Unscheduled';
            })->map(function ($group, $status) {
                return ['status' => $status, 'employees' => $group];
            })->sortBy(fn($group) => $group['status'] === 'Scheduled' ? 0 : 1)->values()->all();

        // Gingr continually bumps updated_at on dogs and child tables; exclude all timestamps from checksum
        $md5Dogs = $medicatedDogs->map(function ($dog) {
            $dogData = collect($dog->toArray())->except(['created_at', 'updated_at']);
            $dogData['medications'] = collect($dogData['medications'])->map(function ($medication) {
                return collect($medication)->except(['created_at', 'updated_at'])->toArray();
            });
            $dogData['allergies'] = collect($dogData['allergies'])->map(function ($allergy) {
                return collect($allergy)->except(['created_at', 'updated_at'])->toArray();
            });
            return $dogData->toArray();
        });
        $largeYardIds = Yard::where('is_large', true)->pluck('id');

        $assignmentsFlat = $assignments->map(fn($yardMap) => $yardMap->map(fn($d) => is_array($d) ? $d['wiw_user_id'] : null));
        $overscheduled = $this->getOverscheduled($rotations->values(), $largeYardIds, $assignmentsFlat);

        $new_checksum = md5(json_encode($assignments) . json_encode($breaks) . json_encode($groupedEmployees)
            . json_encode($lunchDogs) . json_encode($md5Dogs) . $preset->value . json_encode($headerYardIds)
            . json_encode($openByRotation));
        if ($checksum !== $new_checksum) {
            $response = [
                'assignments' => $assignments,
                'breaks' => $breaks,
                'lunchDogs' => $lunchDogs,
                'medicatedDogs' => $medicatedDogs,
                'employees' => $groupedEmployees,
                'fohStaff' => Cache::get('foh_staff'),
                'preset' => $preset->value,
                'headerYards' => $headerYardIds,
                'openYardsByRotation' => $openByRotation,
                'overscheduled' => $overscheduled,
                'sectionCounts' => array_merge($this->getSectionCounts(), ['in_house' => Dog::inHouse()->count()]),
                'checksum' => $new_checksum,
            ];

            return response()->json($response);
        }
        return response()->json(false);

    }

    public function markActiveYards(Request $request): JsonResponse
    {
        try {
            $validatedData = $request->validate([
                'preset' => 'required|string|in:default,three-two,three,four-two,four-three,four',
                'from_time' => 'nullable|date_format:H:i',
            ]);

            $newPreset = YardCodes::from($validatedData['preset']);
            RotationSettings::put($newPreset);

            $allowedYardIds = array_merge($newPreset->allowedYards(false), [YardIds::FLOAT->value]);
            EmployeeYardRotation::whereNotIn('yard_id', $allowedYardIds)->delete();

            if (!empty($validatedData['from_time'])) {
                GoFetchShiftsJob::dispatchSync(recalculateBreaks: false, recalculateYards: true, cutoffTime: $validatedData['from_time']);
            }

            return response()->json([
                'message' => 'Noice.',
            ], 200);
        } catch (ValidationException $e) {
            return response()->json([
                'errors' => $e->errors(),
                'message' => 'There was a validation error.',
            ], 422);

        } catch (Exception $e) {
            return response()->json([
                'message' => 'An error occurred while creating the assignment.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    public function recalculateRotation(Request $request): JsonResponse
    {
        $validated = $request->validate(['from_time' => 'required|date_format:H:i']);
        GoFetchShiftsJob::dispatchSync(recalculateBreaks: false, recalculateYards: true, cutoffTime: $validated['from_time']);
        return response()->json(['message' => 'Done.'], 200);
    }

    public function assignYard(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'rotation_id' => ['required', 'exists:rotations,id'],
            'yard_id' => ['required', 'exists:yards,id'],
            'wiw_user_id' => ['nullable', 'exists:employees,wiw_user_id'],
        ]);

        $rotationId = $validated['rotation_id'];
        $yardId = $validated['yard_id'];
        $wiwUserId = $validated['wiw_user_id'] ?? null;

        // Unassign
        if ($wiwUserId === null) {
            EmployeeYardRotation::where('rotation_id', $rotationId)
                ->where('yard_id', $yardId)
                ->delete();

            return response()->json(['message' => 'Joy.'], 200);
        }

        // Ensure employee is not assigned to a different yard this hour
        EmployeeYardRotation::where('rotation_id', $rotationId)
            ->where('wiw_user_id', $wiwUserId)
            ->where('yard_id', '!=', $yardId)
            ->delete();

        // Set (replace whatever is currently in this slot)
        EmployeeYardRotation::where('rotation_id', $rotationId)
            ->where('yard_id', $yardId)
            ->delete();

        EmployeeYardRotation::create([
            'rotation_id' => $rotationId,
            'yard_id' => $yardId,
            'wiw_user_id' => $wiwUserId,
        ]);

        return response()->json(['message' => 'Joy.'], 200);
    }

    public function assignBreak(Request $request): JsonResponse
    {
        try {
            $validatedData = $request->validate([
                'next_first_break' => 'nullable|date_format:h:ia',
                'next_lunch_break' => 'nullable|date_format:h:ia',
                'next_second_break' => 'nullable|date_format:h:ia',
                'wiw_user_id' => 'required|exists:employees,wiw_user_id',
                'shift_start' => 'required|string',
            ]);

            foreach (self::BREAK_COLUMNS as $field) {
                if (!empty($validatedData[$field])) {
                    $validatedData[$field] = Carbon::createFromFormat('h:ia', $validatedData[$field])
                        ->format('H:i:s');
                }
            }

            Shift::where('wiw_user_id', $validatedData['wiw_user_id'])
                ->whereTime('start_time', Carbon::parse($validatedData['shift_start'])->format('H:i:s'))
                ->update(Arr::only($validatedData, self::BREAK_COLUMNS));

            return response()->json([
                'message' => 'Happy.',
            ], 200);
        } catch (ValidationException $e) {
            return response()->json([
                'errors' => $e->errors(),
                'message' => 'There was a validation error.',
            ], 422);

        } catch (Exception $e) {
            return response()->json([
                'message' => 'An error occurred while creating the assignment.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    public function refreshShifts(Request $request): JsonResponse
    {
        $recalculateBreaks = $request->boolean('recalculateBreaks', false);
        $recalculateYards = $request->boolean('recalculateYards', false);
        GoFetchShiftsJob::dispatch($recalculateBreaks, $recalculateYards)->onQueue('high');
        return response()->json(['message' => 'Shift refresh queued.'], 200);
    }

    public function yardmap(string $size, ?string $checksum = null): JsonResponse
    {
        $now = Carbon::now();
        $hour = $now->hour;

        $preset = RotationSettings::get();
        $isMidday = $hour >= 11 && $hour < 13;
        $isCallout = $hour < 8 || $now->minute >= 50;
        $nextHour = $hour + 1;
        $displayMidday = ($isCallout && $now->minute >= 50)
            ? ($nextHour >= 11 && $nextHour < 13)
            : $isMidday;

        $dogs = $this->getDogs(false, $size);
        $dogs->each(fn($d) => $d->hideYardIcon = true);

        $yardCount = count($preset->allowedYards($displayMidday));
        $groupBy = ($yardCount >= 4 || ($yardCount === 3 && $size === 'large')) ? function ($dog) use ($size) {
            if ($size === 'large' && in_array($dog->yard_id, [YardIds::SMALL->value, YardIds::MEDIUM->value])) return YardIds::LARGE->value;
            if ($size !== 'large' && in_array($dog->yard_id, [YardIds::LARGE->value, YardIds::ACTIVE->value])) return YardIds::SMALL->value;
            return $dog->yard_id ?? ($size === 'large' ? 1001 : 1000);
        } : fn($dog) => 'all';
        $dogsByGroup = $dogs->values()->groupBy($groupBy);
        $calloutTime = null;

        $assignments = EmployeeYardRotation::join('rotations', 'employee_yard_rotations.rotation_id', '=', 'rotations.id')
            ->join('yards', 'employee_yard_rotations.yard_id', '=', 'yards.id')
            ->whereTime('rotations.start_time', '<=', $now)
            ->whereTime('rotations.end_time', '>=', $now)
            ->orderBy('yards.display_order')->with('employee', 'rotation', 'yard')->get();

        if ($isCallout) {
            $nextRotation = Rotation::forToday()->whereTime('start_time', '>', $now)->orderBy('start_time')->first();
            if ($nextRotation) {
                $assignments = EmployeeYardRotation::where('rotation_id', $nextRotation->id)
                    ->join('yards', 'employee_yard_rotations.yard_id', '=', 'yards.id')
                    ->orderBy('yards.display_order')->with('employee', 'rotation', 'yard')->get();
                $calloutTime = Carbon::parse($nextRotation->start_time)->format('ga');
            }
        }

        if ($now->isSunday() && $now->hour < 12) {
            $nextBreak = [
                'employee' => ['first_name' => 'Everyone'],
                'next_break' => '10:00:00',
            ];
            $nextLunch = null;
        } else {
            $nextFirstBreak = Shift::with('employee')->whereNotNull('next_first_break')
                ->whereTime('next_first_break', '>=', $now)
                ->orderBy('next_first_break')->first();
            $nextSecondBreak = Shift::with('employee')->whereNotNull('next_second_break')
                ->whereTime('next_second_break', '>=', $now)
                ->orderBy('next_second_break')->first();
            $nextBreak = null;
            if ($nextFirstBreak && $nextSecondBreak) {
                if (Carbon::parse($nextFirstBreak->next_first_break)
                    ->lessThanOrEqualTo(Carbon::parse($nextSecondBreak->next_second_break))) {
                    $nextBreak = $nextFirstBreak;
                    $nextBreak->next_break = $nextFirstBreak->next_first_break;
                } else {
                    $nextBreak = $nextSecondBreak;
                    $nextBreak->next_break = $nextSecondBreak->next_second_break;
                }
            } elseif ($nextFirstBreak) {
                $nextBreak = $nextFirstBreak;
                $nextBreak->next_break = $nextFirstBreak->next_first_break;
            } elseif ($nextSecondBreak) {
                $nextBreak = $nextSecondBreak;
                $nextBreak->next_break = $nextSecondBreak->next_second_break;
            }

            $nextLunch = Shift::with('employee')->whereNotNull('next_lunch_break')
                ->whereTime('next_lunch_break', '>=', $now)
                ->orderBy('next_lunch_break')->first();
        }

        $largeYardIds = Yard::where('is_large', true)->pluck('id');
        $allRotations = Rotation::forToday()->get(['id', 'start_time']);
        $allAssignments = RotationYardView::query()->get(['rotation_id', 'yard_id', 'wiw_user_id'])
            ->groupBy('rotation_id')->map(fn($group) => $group->mapWithKeys(fn($row) => [
                $row->yard_id => $row->wiw_user_id,
            ]));
        $overscheduled = $this->getOverscheduled($allRotations->values(), $largeYardIds, $allAssignments);

        $sectionCounts = $this->getSectionCounts();
        $new_checksum = md5($dogs->toJson() . $assignments->toJson() . json_encode($nextBreak) .
            json_encode($nextLunch) . json_encode($overscheduled) . json_encode($sectionCounts) . $calloutTime);
        if ($checksum !== $new_checksum) {
            $response = [
                'dogs' => $dogsByGroup,
                'assignments' => $assignments,
                'calloutTime' => $calloutTime,
                'nextBreak' => $nextBreak,
                'nextLunch' => $nextLunch,
                'overscheduled' => $overscheduled,
                'sectionCounts' => $sectionCounts,
                'checksum' => $new_checksum,
            ];

            return response()->json($response);
        }
        return response()->json(false);

    }

    public function groommap(?string $checksum = null): JsonResponse
    {
        $dogs = $this->getGroomingDogsToday();
        $new_checksum = md5($dogs->toJson());
        if ($checksum !== $new_checksum) {
            return response()->json([
                'dogs' => $dogs,
                'checksum' => $new_checksum,
            ]);
        }
        return response()->json(false);
    }

    private function wasInYard(mixed $userId, int $rotationId, Collection $assignments, ?Collection $restrictToYards = null): bool
    {
        $row = $assignments->get($rotationId) ?? collect();
        return $restrictToYards
            ? $restrictToYards->contains(fn($lid) => ($row->get($lid) ?? null) == $userId)
            : $row->contains($userId);
    }

    private function isFloaterRotation(mixed $userId, int $rotationId, Collection $assignments): bool
    {
        $row = $assignments->get($rotationId) ?? collect();
        return $row->get(self::FLOATER_YARD_ID) == $userId;
    }

    private function consecutiveInYard(mixed $userId, int $i, int $lookBack, Collection $rotations, Collection $assignments, ?Collection $restrictToYards = null): bool
    {
        $found = 0;
        for ($j = $i - 1; $j >= 0 && $found < $lookBack; $j--) {
            $rotId = $rotations[$j]->id;
            if ($this->isFloaterRotation($userId, $rotId, $assignments)) {
                return false;
            }
            if (!$this->wasInYard($userId, $rotId, $assignments, $restrictToYards)) {
                return false;
            }
            $found++;
        }
        return $found >= $lookBack;
    }

    private function getOverscheduled(Collection $rotationList, Collection $largeYardIds, Collection $assignments): array
    {
        $rotations = $rotationList->slice(1, -1)->values();
        $overscheduled = [];
        $count = $rotations->count();

        for ($i = 0; $i < $count; $i++) {
            $r = $rotations[$i]->id;

            // Large yard: flag at 3+ consecutive hours
            if ($i >= 2) {
                foreach ($largeYardIds as $yardId) {
                    $row = $assignments->get($r) ?? collect();
                    $userId = $row->get($yardId) ?? null;
                    if (!$userId) continue;
                    if ($this->consecutiveInYard($userId, $i, 2, $rotations, $assignments, $largeYardIds))
                        $overscheduled["{$r}-{$yardId}"] = 'Large yard: 3+ hrs';
                }
            }

            // Any yard: flag at 5+ consecutive hours
            if ($i >= 4) {
                foreach (($assignments->get($r) ?? collect())->keys() as $yardId) {
                    if ($yardId == self::FLOATER_YARD_ID) continue;
                    $row = $assignments->get($r) ?? collect();
                    $userId = $row->get($yardId) ?? null;
                    if (!$userId) continue;
                    if ($this->consecutiveInYard($userId, $i, 4, $rotations, $assignments))
                        $overscheduled["{$r}-{$yardId}"] = 'Any yard: 5+ hrs';
                }
            }
        }

        return $overscheduled;
    }
}
