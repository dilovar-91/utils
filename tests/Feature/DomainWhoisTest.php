<?php

namespace Tests\Feature;

use App\Jobs\CheckDomainWhoisJob;
use App\Models\Domain;
use App\Services\WhoisService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DomainWhoisTest extends TestCase
{
    use RefreshDatabase;

    public function test_failed_lookup_keeps_the_previous_expiry_date(): void
    {
        $expiresAt = now()->addYear()->startOfDay();

        $domain = Domain::query()->create([
            'domain' => 'keep.example',
            'expires_at' => $expiresAt,
            'status' => 'active',
            'registrar' => 'Old Registrar',
        ]);

        $this->mock(WhoisService::class, function ($mock) {
            $mock->shouldReceive('lookup')->once()->andReturn([
                'success' => false,
                'expires_at' => null,
                'registrar' => null,
                'raw_whois' => 'rate limit',
                'error' => 'WHOIS-сервер не ответил',
            ]);
        });

        CheckDomainWhoisJob::dispatchSync($domain->id);

        $domain->refresh();

        $this->assertSame('active', $domain->status);
        $this->assertSame('Old Registrar', $domain->registrar);
        $this->assertSame('WHOIS-сервер не ответил', $domain->last_error);
        $this->assertTrue($expiresAt->equalTo($domain->expires_at));
        $this->assertSame('rate limit', $domain->raw_whois);
    }
}
