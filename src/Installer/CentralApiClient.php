<?php

namespace Nadi\LaravelAgent\Installer;

use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

class CentralApiClient
{
    public function post(string $path, array $payload): array
    {
        $url = $this->url($path);

        try {
            $response = Http::acceptJson()
                ->asJson()
                ->connectTimeout(5)
                ->timeout(15)
                ->retry(2, 500)
                ->withOptions([
                    'allow_redirects' => false,
                ])
                ->post($url, $payload);
        } catch (Throwable $exception) {
            throw new RuntimeException('Unable to connect to NADI Central.', 0, $exception);
        }

        if (! $response->successful()) {
            throw new RuntimeException(
                'NADI Central returned HTTP ' . $response->status() . ': '
                . substr((string) $response->json('message', 'Request failed.'), 0, 300)
            );
        }

        $data = $response->json();

        if (! is_array($data) || ($data['success'] ?? false) !== true) {
            throw new RuntimeException('NADI Central returned an invalid response.');
        }

        return $data;
    }

    private function url(string $path): string
    {
        $baseUrl = rtrim((string) config('nadi-agent.central_url'), '/');

        if (
            ! str_starts_with($baseUrl, 'https://')
            || parse_url($baseUrl, PHP_URL_HOST) === false
        ) {
            throw new RuntimeException('NADI Central URL must use HTTPS.');
        }

        return $baseUrl . '/' . ltrim($path, '/');
    }
}
