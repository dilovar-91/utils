<?php

namespace Tests\Unit;

use App\Services\WhoisService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WhoisServiceTest extends TestCase
{
    public function test_rdap_expiry_is_read_without_whois(): void
    {
        Http::preventStrayRequests();

        Http::fake([
            'https://data.iana.org/rdap/dns.json' => Http::response([
                'services' => [
                    [['com'], ['https://rdap.example.test/com/v1/']],
                ],
            ]),
            'https://rdap.example.test/*' => Http::response([
                'objectClassName' => 'domain',
                'ldhName' => 'EXAMPLE.COM',
                'events' => [
                    ['eventAction' => 'expiration', 'eventDate' => '2027-08-13T04:00:00Z'],
                ],
                'entities' => [
                    [
                        'roles' => ['registrar'],
                        'vcardArray' => ['vcard', [
                            ['fn', [], 'text', 'Example Registrar'],
                        ]],
                    ],
                ],
            ]),
        ]);

        $result = app(WhoisService::class)->lookup('https://example.com/path');

        $this->assertTrue($result['success']);
        $this->assertSame('Example Registrar', $result['registrar']);
        $this->assertInstanceOf(Carbon::class, $result['expires_at']);
        $this->assertSame('2027-08-13', $result['expires_at']->utc()->toDateString());
    }

    public function test_paid_till_and_dotted_dates_are_parsed(): void
    {
        $parser = new class extends WhoisService
        {
            public function expiry(string $text): ?Carbon
            {
                return $this->extractExpiryDate($text);
            }
        };

        $paidTill = $parser->expiry("domain: EXAMPLE.RU\npaid-till: 2026.12.01\n");
        $educause = $parser->expiry("Domain expires:             31-Jul-2027\n");

        $this->assertInstanceOf(Carbon::class, $paidTill);
        $this->assertSame('2026-12-01', $paidTill->toDateString());
        $this->assertInstanceOf(Carbon::class, $educause);
        $this->assertSame('2027-07-31', $educause->toDateString());
    }
}
