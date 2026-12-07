<?php

namespace Tests\Concerns;

use App\Models\User;
use App\Services\Mother\MotherSignature;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;

/**
 * Helpers for tests that talk to DS AXIS (the mother app): link Meetly to a
 * fake DS AXIS, fake its answers, and send signed DS AXIS calls to Meetly.
 */
trait InteractsWithAxis
{
    protected string $axisUrl = 'https://axis.test';

    protected string $axisSecret = 'test-shared-secret-0123456789';

    protected function linkAxis(): void
    {
        config(['meetly.mother.url' => $this->axisUrl, 'meetly.mother.token' => $this->axisSecret]);
    }

    /**
     * Fakes DS AXIS: the given routes (path under /api/meetly/v1 => response) answer,
     * a GET /site returns the given site settings, and everything else is a 404.
     *
     * @param  array<string, mixed>  $routes
     * @param  array<string, mixed>  $site
     */
    protected function fakeAxis(array $routes = [], array $site = []): Factory
    {
        $stubs = [];
        foreach ($routes as $path => $response) {
            $stubs[$this->axisUrl.'/api/meetly/v1'.$path] = $response;
        }
        $stubs[$this->axisUrl.'/api/meetly/v1/site'] = Http::response(['data' => $site + [
            'gcash' => ['enabled' => true, 'accountName' => 'Meetly PH', 'accountNumber' => '0917 000 0000'],
            'paypal' => ['enabled' => true],
        ]]);
        $stubs[$this->axisUrl.'/api/meetly/v1/clients'] = Http::response(['data' => ['ref' => 'u_1', 'status' => 'active']]);
        $stubs['*'] = Http::response(['message' => 'Not found'], 404);

        return Http::fake($stubs);
    }

    /**
     * A payment as DS AXIS describes it.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    protected function axisPayment(User $user, array $overrides = []): array
    {
        return array_replace([
            'token' => 'tok'.str_repeat('A', 29),
            'ref' => $user->axisRef(),
            'status' => 'pending',
            'item' => ['type' => 'plan', 'plan' => 'starter', 'months' => 1],
            'title' => 'Meetly Starter — 1 month',
            'amount' => 200,
            'currency' => 'PHP',
            'method' => null,
            'reference' => null,
            'note' => null,
            'gcash' => ['accountName' => 'Meetly PH', 'accountNumber' => '0917 000 0000', 'qrUrl' => null, 'note' => null],
            'paypalEnabled' => true,
            'createdAt' => now()->toIso8601String(),
            'paidAt' => null,
            'expiresAt' => now()->addDays(2)->toIso8601String(),
        ], $overrides);
    }

    /**
     * Sends a signed DS AXIS call (JSON) to Meetly.
     *
     * @param  array<string, mixed>  $payload
     */
    protected function axisPost(string $uri, array $payload, ?string $secret = null, ?int $timestamp = null): TestResponse
    {
        $body = json_encode($payload);
        $headers = MotherSignature::headers($secret ?? $this->axisSecret, 'POST', $uri, $body, [], $timestamp);

        return $this->call('POST', $uri, [], [], [], $this->transformHeadersToServerVars($headers + ['Content-Type' => 'application/json']), $body);
    }

    protected function axisGet(string $uri): TestResponse
    {
        $headers = MotherSignature::headers($this->axisSecret, 'GET', $uri, null);

        return $this->call('GET', $uri, [], [], [], $this->transformHeadersToServerVars($headers));
    }
}
