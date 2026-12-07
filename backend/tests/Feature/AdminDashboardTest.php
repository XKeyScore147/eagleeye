<?php

namespace Tests\Feature;

use App\Models\Admin;
use Tests\TestCase;

class AdminDashboardTest extends TestCase
{
    public function test_dashboard_renders_every_range_with_kpis_and_series(): void
    {
        $this->approvedUser();
        $this->actingAsAdmin();

        foreach (['today' => now()->hour + 1, '7d' => 7, '30d' => 30, '90d' => 90] as $range => $points) {
            $page = $this->get('/admin?range='.$range)->assertOk()->viewData('page')['props'];
            $this->assertSame($range, $page['range']);
            $this->assertCount($points, $page['series']);
            $this->assertArrayHasKey('revenue', $page['kpis']);
            $this->assertTrue($page['show_money']);
        }

        $this->get('/admin?range=nonsense')->assertOk();
    }

    public function test_reviewer_sees_no_money_and_only_their_work(): void
    {
        $this->actingAsAdmin(Admin::ROLE_REVIEWER);
        $page = $this->get('/admin')->assertOk()->viewData('page')['props'];

        $this->assertFalse($page['show_money']);
        $this->assertSame([], $page['top_customers']);
        foreach ($page['attention'] as $item) {
            $this->assertStringNotContainsString('payments', $item['href']);
        }
    }
}
