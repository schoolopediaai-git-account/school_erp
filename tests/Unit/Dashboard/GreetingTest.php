<?php

namespace Tests\Unit\Dashboard;

use App\Support\Dashboard\Greeting;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class GreetingTest extends TestCase
{
    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /** Moments on Indian time, the app's clock. */
    public static function moments(): array
    {
        return [
            '5:29 am IST' => ['2026-09-25 05:29:00', 'Good morning'],
            '11:59 am IST' => ['2026-09-25 11:59:00', 'Good morning'],
            '12:00 pm IST' => ['2026-09-25 12:00:00', 'Good afternoon'],
            '4:59 pm IST' => ['2026-09-25 16:59:00', 'Good afternoon'],
            '5:00 pm IST' => ['2026-09-25 17:00:00', 'Good evening'],
            '11:59 pm IST' => ['2026-09-25 23:59:00', 'Good evening'],
        ];
    }

    #[DataProvider('moments')]
    public function test_it_greets_by_indian_time(string $moment, string $expected): void
    {
        Carbon::setTestNow(Carbon::parse($moment));

        $this->assertSame($expected, Greeting::forNow());
    }
}
