<?php

namespace App\Services;

use Exception;
use GuzzleHttp\Cookie\CookieJar;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

class FetchDataService
{
    const string USER_AGENT = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';
    const string SEC_CH_UA = '"Google Chrome";v="131", "Chromium";v="131", "Not_A Brand";v="24"';

    /**
     * @throws Exception
     */
    public function fetchApi(string $endpoint, array $params = []): array
    {
        $url = config('services.gingr.uris.' . $endpoint, $endpoint);
        $params['key'] = config('services.gingr.api_key');

        $response = Http::withHeaders($this->gingrHeaders())->get($url, $params);

        if ($response->successful() && null !== ($data = $response->json())) return $data;
        if (!in_array($response->status(), [401, 403])) {
            throw new Exception("Gingr API request failed [{$response->status()}]: $url");
        }

        $response = Http::withHeaders($this->gingrHeaders(fresh: true))->get($url, $params);

        if (!$response->successful()) {
            throw new Exception("Gingr API request failed [{$response->status()}]: $url");
        }

        return $response->json() ?? throw new Exception("Gingr API returned non-JSON after re-authentication: $url");
    }

    /**
     * @throws Exception
     */
    public function postHtmlWithSession(string $url, array $params): string
    {
        $response = Http::withHeaders($this->gingrHeaders(isPost: true))->asForm()->post($url, $params);

        if ($response->successful() && !str_contains($response->body(), 'gingr_csrf_token')) {
            return $response->body();
        }
        if (!$response->successful() && !in_array($response->status(), [401, 403])) {
            throw new Exception("Gingr HTML POST failed [{$response->status()}]: $url");
        }

        $response = Http::withHeaders($this->gingrHeaders(fresh: true, isPost: true))->asForm()->post($url, $params);
        if (!$response->successful()) {
            throw new Exception("Gingr HTML POST failed [{$response->status()}]: $url");
        }
        return $response->body();
    }

    /**
     * @throws Exception
     */
    public function fetchServicesByDate(string $date): string
    {
        return $this->postHtmlWithSession(
            config('services.gingr.uris.servicesByDate'),
            [
                'date_from' => $date,
                'date_to' => $date,
                'locations' => [config('services.gingr.location_id')],
                'service_type' => 'addl_services',
                'type' => 'scheduled',
                'checked_out' => 'true',
            ]
        );
    }

    /**
     * @throws Exception
     */
    public function fetchWithSession(string $path): array
    {
        $url = config('services.gingr.uris.' . $path, $path);

        $response = Http::withHeaders($this->gingrHeaders())->get($url);

        if ($response->successful() && null !== ($data = $response->json())) return $data;
        if (!in_array($response->status(), [401, 403])) {
            throw new Exception("Gingr session request failed [{$response->status()}]: $path", $response->status());
        }

        $response = Http::withHeaders($this->gingrHeaders(fresh: true))->get($url);

        if (!$response->successful()) {
            throw new Exception("Gingr session request failed [{$response->status()}]: $path", $response->status());
        }

        return $response->json() ?? throw new Exception("Gingr session returned non-JSON after re-authentication: $path");
    }

    /**
     * @throws Exception
     */
    public function postWithSession(string $url, array $params = []): array
    {
        $params['key'] = config('services.gingr.api_key');

        $response = Http::withHeaders($this->gingrHeaders(isPost: true))->asForm()->post($url, $params);

        if ($response->successful() && null !== ($data = $response->json())) return $data;
        if (!in_array($response->status(), [401, 403])) {
            throw new Exception("Gingr POST request failed [{$response->status()}]: $url", $response->status());
        }

        $response = Http::withHeaders($this->gingrHeaders(fresh: true, isPost: true))->asForm()->post($url, $params);

        if (!$response->successful()) {
            throw new Exception("Gingr POST request failed [{$response->status()}]: $url", $response->status());
        }

        return $response->json() ?? throw new Exception("Gingr POST returned non-JSON after re-authentication: $url");
    }

    /**
     * @throws Exception
     */
    public function authenticateUser(string $username, string $password): array
    {
        $jar = new CookieJar();

        $loginPage = Http::withOptions(['cookies' => $jar])
            ->withHeaders($this->loginHeaders())
            ->get(config('services.gingr.uris.login'));

        preg_match('/<input[^>]+name=["\']gingr_csrf_token["\'][^>]+value=["\']([^"\']+)["\']/', $loginPage->body(), $m);
        $csrfToken = $m[1] ?? null;

        Http::withOptions(['cookies' => $jar])
            ->withHeaders($this->loginHeaders(isPost: true))
            ->asForm()
            ->post(config('services.gingr.uris.login'), [
                'identity' => $username,
                'password' => $password,
                'gingr_csrf_token' => $csrfToken,
            ]);

        $cookies = [];
        foreach ($jar as $cookie) {
            $cookies[$cookie->getName()] = $cookie->getValue();
        }

        if (empty($cookies['gingr_ci_session'])) {
            throw new Exception('Gingr authentication failed for user: ' . $username);
        }

        return $cookies;
    }

    /**
     * @throws Exception
     */
    public function postReport(string $url, array $params, array $cookies): array
    {
        $cookieHeader = collect($cookies)->map(fn($value, $name) => "$name=$value")->implode('; ');

        $response = Http::withHeaders([
            'Cookie' => $cookieHeader,
            'X-Requested-With' => 'XMLHttpRequest',
            'Accept' => 'application/json, text/javascript, */*; q=0.01',
            'Accept-Language' => 'en-US,en;q=0.9',
            'Origin' => config('services.gingr.uris.base'),
            'User-Agent' => self::USER_AGENT,
            'Referer' => config('services.gingr.uris.dashboard'),
            'sec-ch-ua' => self::SEC_CH_UA,
            'sec-ch-ua-mobile' => '?0',
            'sec-ch-ua-platform' => '"Windows"',
            'Sec-Fetch-Site' => 'same-origin',
            'Sec-Fetch-Mode' => 'cors',
            'Sec-Fetch-Dest' => 'empty',
        ])->asForm()->post($url, $params);

        if (!$response->successful()) {
            throw new Exception("Gingr report request failed [{$response->status()}]: $url");
        }

        return $response->json() ?? throw new Exception("Gingr report returned non-JSON response: $url");
    }

    /**
     * @throws Exception
     */
    public function fetchOccupancy(string $url, array $params, array $cookies): string
    {
        $cookieHeader = collect($cookies)->map(fn($value, $name) => "$name=$value")->implode('; ');

        $response = Http::withHeaders([
            'Cookie' => $cookieHeader,
            'X-Requested-With' => 'XMLHttpRequest',
            'Accept' => 'application/json, text/javascript, */*; q=0.01',
            'Accept-Language' => 'en-US,en;q=0.9',
            'Origin' => config('services.gingr.uris.base'),
            'User-Agent' => self::USER_AGENT,
            'Referer' => config('services.gingr.uris.dashboard'),
            'sec-ch-ua' => self::SEC_CH_UA,
            'sec-ch-ua-mobile' => '?0',
            'sec-ch-ua-platform' => '"Windows"',
            'Sec-Fetch-Site' => 'same-origin',
            'Sec-Fetch-Mode' => 'cors',
            'Sec-Fetch-Dest' => 'empty',
        ])->asForm()->post($url, $params);

        if (!$response->successful()) {
            throw new Exception("Gingr occupancy request failed [{$response->status()}]: $url");
        }

        $body = $response->body();
        if (str_contains($body, 'gingr_csrf_token')) {
            throw new Exception('Gingr occupancy session expired - re-authenticate in Deposit Finder');
        }

        return $body;
    }

    /**
     * @throws Exception
     */
    public function fetchHtmlWithSession(string $url): string
    {
        $response = Http::withHeaders($this->gingrHeaders())->get($url);

        if ($response->successful() && !str_contains($response->body(), 'gingr_csrf_token')) {
            return $response->body();
        }
        if (!$response->successful() && !in_array($response->status(), [401, 403])) {
            throw new Exception("Gingr HTML request failed [{$response->status()}]: $url");
        }

        $response = Http::withHeaders($this->gingrHeaders(fresh: true))->get($url);
        if (!$response->successful()) {
            throw new Exception("Gingr HTML request failed [{$response->status()}]: $url");
        }
        return $response->body();
    }

    private function loginHeaders(bool $isPost = false): array
    {
        $headers = [
            'User-Agent' => self::USER_AGENT,
            'Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,*/*;q=0.8',
            'Accept-Language' => 'en-US,en;q=0.9',
            'sec-ch-ua' => self::SEC_CH_UA,
            'sec-ch-ua-mobile' => '?0',
            'sec-ch-ua-platform' => '"Windows"',
            'Sec-Fetch-Site' => 'same-origin',
            'Sec-Fetch-Mode' => 'navigate',
            'Sec-Fetch-Dest' => 'document',
        ];
        if ($isPost) $headers['Origin'] = config('services.gingr.uris.base');
        return $headers;
    }

    public function fetchPhoto(string $url): Response
    {
        return Http::withHeaders($this->gingrHeaders())->timeout(10)->get($url);
    }

    private function gingrHeaders(bool $fresh = false, bool $isPost = false): array
    {
        if ($fresh) Cache::forget('gingr_session_cookies');
        $cookies = Cache::get('gingr_session_cookies') ?? $this->authenticate();
        $cookieHeader = collect($cookies)->map(fn($v, $n) => "$n=$v")->implode('; ');

        $headers = [
            'Cookie' => $cookieHeader,
            'X-Requested-With' => 'XMLHttpRequest',
            'Accept' => 'application/json, text/javascript, */*; q=0.01',
            'Accept-Language' => 'en-US,en;q=0.9',
            'User-Agent' => self::USER_AGENT,
            'Referer' => config('services.gingr.uris.dashboard'),
            'sec-ch-ua' => self::SEC_CH_UA,
            'sec-ch-ua-mobile' => '?0',
            'sec-ch-ua-platform' => '"Windows"',
            'Sec-Fetch-Site' => 'same-origin',
            'Sec-Fetch-Mode' => 'cors',
            'Sec-Fetch-Dest' => 'empty',
        ];
        if ($isPost) $headers['Origin'] = config('services.gingr.uris.base');
        return $headers;
    }

    /**
     * @throws Exception
     */
    private function authenticate(): array
    {
        $jar = new CookieJar();

        // GET login page to receive CSRF token
        $loginPage = Http::withOptions(['cookies' => $jar])
            ->withHeaders($this->loginHeaders())
            ->get(config('services.gingr.uris.login'));

        preg_match('/<input[^>]+name=["\']gingr_csrf_token["\'][^>]+value=["\']([^"\']+)["\']/', $loginPage->body(), $m);
        $csrfToken = $m[1] ?? null;

        $response = Http::withOptions(['cookies' => $jar])
            ->withHeaders($this->loginHeaders(isPost: true))
            ->asForm()
            ->post(config('services.gingr.uris.login'), [
                'identity' => config('services.gingr.username'),
                'password' => config('services.gingr.password'),
                'gingr_csrf_token' => $csrfToken,
            ]);

        $cookies = [];
        foreach ($jar as $cookie) {
            $cookies[$cookie->getName()] = $cookie->getValue();
        }

        if (empty($cookies['gingr_ci_session'])) {
            throw new Exception('Gingr authentication failed — session cookie not set. The password may have expired; check GINGR_PASSWORD in .env. CSRF token found: ' . ($csrfToken ? 'yes' : 'no'));
        }

        // Cache just under 3 days — CSRF cookie is shortest-lived at 3 days
        Cache::put('gingr_session_cookies', $cookies, now()->addMinutes(4318));

        return $cookies;
    }
}
