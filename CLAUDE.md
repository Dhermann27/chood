# CLAUDE.md

**Chood** — internal ops tool for a dog boarding/daycare facility. Integrates with **Gingr** (pet management) and **When I Work / WIW** (employee scheduling).

Features: cabin/yard/groom/meal maps, cabin cleaning status, yard rotation, break/lunch scheduling, dog task management, deposit finder report.

## Tech Stack

- Laravel 11 / PHP 8.3, Vue 3 + Inertia.js, Tailwind CSS, Vite
- FontAwesome kit `@awesome.me/kit-ed8e499057` — add new icons in `resources/js/app.js` `library.add()`
- Telescope enabled for local debugging
- Production: Raspberry Pi 4 at `chood.local` (192.168.1.94), Nginx + MariaDB + PHP-FPM

## Commands

```bash
php artisan serve    # dev backend
npm run dev          # dev frontend (run concurrently)
npm run build
php artisan migrate
php artisan schedule:run   # production scheduler
php artisan app:chood-deploy  # initial seed (services, employees, shifts)
./vendor/bin/pint    # PHP lint (only run when explicitly asked)
php artisan test
```

## Key Files by Feature

### Cabin Cleaning Status
- `app/Models/CleaningStatus.php` — constants: `STATUS_DAILY` (yellow), `STATUS_DEEP` (dashed red, departing today), `STATUS_DEPARTED` (solid red, checked out)
- `app/Jobs/GoFetchListJob.php` — detects newly-gone dogs; upgrades DEEP→DEPARTED (boarders) and DAILY→DEPARTED (feeding cabins)
- `app/Jobs/MarkCabinsForCleaningJob.php` — runs midnight; sets departing boarders to STATUS_DEEP
- `database/migrations/2024_10_20_103526_create_cleaning_status_table.php` — cleaning_type enum
- `database/migrations/2025_02_08_085626_create_cleaning_service_trigger_on_delete.php` — DB trigger that resets status on dog delete (protects deep/departed if uncompleted)
- `resources/js/Components/chood/Map.vue` — `cabinStyle()` reads status directly for border color/style

### Map Rendering
- `resources/js/Components/chood/Map.vue` — cabin grid, `cabinStyle()`, hover, CO mask
- `resources/js/Components/chood/DogCard.vue` — individual card: photo bg, dog name (font-fit), icons
- `resources/js/Components/chood/GroupGrid.vue` — yard card grid layout for TV display
- `resources/js/Pages/Yardmap.vue` — 1920×1080 TV layout; `cardHeight = ((1080-100) - (maxRows-1)*10) / maxRows`, `cardWidth` from group columns, chyron at bottom 100px
- `resources/js/Pages/Fullmap.vue`, `Rowmap.vue`, `Mealmap.vue`, `Groommap.vue` — other map views

### Chyron (Yardmap bottom bar)
- Defined in `Yardmap.vue`: 100px height, dynamic font via `getFittedFontSize(chyron.value, 1920, 10, 80)`
- Shows yard assignments + employee names; callout badge when `calloutTime` is set
- Callout logic in `DataController`: `$isCallout = $hour < 8 || $now->minute >= 50` (shows next rotation from X:50 onward)

### Polling / Data Assembly
- `app/Http/Controllers/DataController.php` — assembles all map data; checksum-based diff (returns `false` if unchanged)
- `app/Traits/ChoodTrait.php` — shared queries: `getCabins()`, `getDogs()`, `getDogsByCabin()`, `getGroomingDogsToday()`
- `resources/js/Composables/useMapPolling.js` — frontend polling composable with checksum logic

### Dog Photos
- `app/Http/Controllers/PhotoController.php` — serves photos; encodes only spaces as `%20` for GCS LOCATE match (parens stay literal)
- `app/Jobs/GoFetchAnimalDataJob.php` — fetches/caches photos to `/public/photos/`; $tries=3; skips if file exists and >0 bytes

### Break / Task Flow
- `resources/js/Composables/useTaskFlow.js` — all task state machine logic (break types, flow steps)
- `resources/js/Components/chood/BreakPanel.vue` — break UI
- `resources/js/Pages/Task/TaskEntry.vue` — main task page
- `resources/js/Pages/Supervisor/Index.vue` — supervisor view

### Gingr Auth
- `app/Services/FetchDataService.php` — `fetchApi()` uses `GINGR_API_KEY`; `fetchWithSession()` uses cookie-based CodeIgniter session (cached ~2h, password expires periodically)
- See memory runbook for auth failure diagnosis

### Employee / Shift Data (WIW)
- `app/Jobs/WIW/GoFetchEmployeesJob.php`, `GoFetchShiftsJob.php`

### Reports
- `resources/js/Pages/Reports/CheckinCards.vue` — boarding check-in card generator; polls `/reports/checkin/results/{id}` every 2s
- `resources/js/Pages/Reports/DailyReports.vue` — daily service report
- `app/Http/Controllers/ReportController.php` — all report routes
- `app/Jobs/Report/FetchCheckinCardsJob.php` — fetches Gingr reservations HTML, filters out in-house dogs, dispatches `FetchOwnerCardJob` for dogs not in local DB; Gingr span timestamps are Unix (UTC) — always pass `config('app.timezone')` to `Carbon::createFromTimestamp()`
- `app/Jobs/Report/FetchOwnerCardJob.php` — fetches owner/dog details from Gingr API for dogs not yet in local DB
- Deposit finder: `resources/js/Pages/DepositFinder/Report.vue` + `ReportController`

## Architecture

### Data Flow
Jobs pull from Gingr API and upsert local DB. No local DB as source of truth.

**Scheduled jobs** (`routes/console.php`):
- `GoFetchListJob` — every 15s (6am–7:30pm): syncs in-house dogs, triggers animal/section-count sub-jobs
- `GoFetchSectionCountsJob` — dispatched on list changes: checkin/checkout counts (session auth)
- `GoFetchAnimalDataJob` — per-dog: photo, breed, weight
- `GoFetchServiceListJob` / `MarkCabinsForCleaningJob` / `GoFetchBreedsJob` / `GoFetchIconsJob` — daily
- `GoFetchEmployeesJob` / `GoFetchShiftsJob` — daily

### Polling Pattern
Frontend polls `/api/*` on a timer. Response includes MD5 `checksum`; if unchanged returns `false`. See `DataController` and Vue pages using `localChecksum`.

### Cabin Coordinate System
Cabins have `rho` (row) and `kappa` (column). `getCabins()` in `ChoodTrait` applies hardcoded offsets for `first`/`mid`/`last` row-map views. Cabin IDs < 1500 = "first" section.

### Enums
- `YardCodes` — yard presets (2–4 yards, optional midday reduction); fixed IDs 1000–1004
- `HousingServiceCodes` — BRDC/BRDL (boarding), DCFD/DCHD (daycare), INTV (interview)
- `RotationSettings` (`app/Services/RotationSettings.php`) — daily cache for active YardCodes preset

### Frontend Structure
- `resources/js/Pages/` — Inertia page components
- `resources/js/Components/chood/` — shared components
- `resources/js/controlSchemes.js` — `ControlSchemes` enum (NONE/MODAL/SELECT_CABIN)
- `resources/js/utils.js` — `getFittedFontSize()`, `formatTime()`, `getNewGifAndPosition()`

### External Integrations
- **Gingr** (`config/services.php` `gingr` key): `GINGR_API_KEY` + session credentials from `.env`
- **WIW**: `app/Jobs/WIW/`
- **Google Calendar**: `GoogleCalendarService` + `GOOGLE_APPLICATION_CREDENTIALS` env var

### Routes
- `/fullmap`, `/rowmap{first|mid|last}`, `/yardmap{small|large}`, `/mealmap`, `/groommap` — display maps
- `/task` — staff task entry
- `/depositfinder` — report tool
- `/api/*` — JSON endpoints polled by frontend
- Auth via Laravel Breeze — `/dashboard`, `/profile` only
