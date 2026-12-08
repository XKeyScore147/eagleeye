<?php

namespace Tests\Feature;

use App\Support\Redact;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class ProductionHardeningTest extends TestCase
{
    public function test_forwarded_https_is_trusted_only_from_the_local_proxy(): void
    {
        Route::get('/_scheme', fn () => response()->json(['secure' => request()->secure(), 'ip' => request()->ip(), 'url' => url('/x')]));
        $headers = ['X-Forwarded-Proto' => 'https', 'X-Forwarded-For' => '203.0.113.7'];

        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])->getJson('/_scheme', $headers)
            ->assertJson(['secure' => true, 'ip' => '203.0.113.7'])->assertJsonPath('url', fn ($u) => str_starts_with($u, 'https://'));

        // A LAN client talking to Nginx directly cannot pretend to be https or another IP.
        $this->refreshApplication();
        Route::get('/_scheme', fn () => response()->json(['secure' => request()->secure(), 'ip' => request()->ip(), 'url' => url('/x')]));
        $this->withServerVariables(['REMOTE_ADDR' => '192.168.1.50'])->getJson('/_scheme', $headers)
            ->assertJson(['secure' => false, 'ip' => '192.168.1.50']);
    }

    public function test_personal_data_is_masked_in_text(): void
    {
        $this->assertSame('a•••@example.com', Redact::email('asha@example.com'));
        $this->assertSame('•••3210', Redact::phone('+919876543210'));
        $masked = Redact::text('Your EagleEye code is 482913. PAN ABCDE1234F, Aadhaar 1234 5678 9012, mail asha@example.com');
        $this->assertStringNotContainsString('482913', $masked);
        $this->assertStringNotContainsString('ABCDE1234F', $masked);
        $this->assertStringNotContainsString('1234 5678 9012', $masked);
        $this->assertStringNotContainsString('asha@', $masked);
    }

    public function test_health_command_reports_each_part(): void
    {
        $this->artisan('schedule:run')->assertSuccessful();
        $this->artisan('eagleeye:health')->expectsOutputToContain('database')->assertSuccessful();
    }

    public function test_admin_count_command_prints_a_number(): void
    {
        $this->artisan('eagleeye:admin-count')->expectsOutput((string) \App\Models\Admin::count())->assertSuccessful();
    }
}
