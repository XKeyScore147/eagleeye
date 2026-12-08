<?php

namespace Tests\Feature;

use App\Models\VerificationRequest;
use Illuminate\Support\Str;
use Tests\TestCase;

/** A completed result is shown to the client once; the record of the check stays in history. */
class ShowResultOnceTest extends TestCase
{
    public function test_the_run_response_shows_the_result_and_later_views_do_not(): void
    {
        $user = $this->approvedUser(50000);
        $key = (string) Str::uuid();
        $ref = $this->runCheck($user, 'pan-verification', ['pan' => 'abcde1234f'], $key)->assertCreated()
            ->assertJsonPath('data.result.fields.0.label', 'Name on PAN')
            ->assertJsonPath('data.result_viewed', false)
            ->json('data.reference');

        $this->getJson("/portal-api/v1/runs/$ref")->assertOk()
            ->assertJsonPath('data.result', null)
            ->assertJsonPath('data.result_viewed', true)
            ->assertJsonPath('data.outcome', 'verified')
            ->assertJsonPath('data.inputs.0.value', 'ABCDE1234F')
            ->assertJsonPath('data.charged.paise', 1000);

        // A replay of the same submission does not show it again either.
        $this->runCheck($user, 'pan-verification', ['pan' => 'abcde1234f'], $key)->assertOk()->assertJsonPath('data.result', null);
        $this->withoutVite();
        $this->actingAs($user, 'web')->get("/runs/$ref")->assertOk()->assertInertia(fn ($p) => $p->where('run.result', null)->where('run.result_viewed', true));
    }

    public function test_lists_never_show_results_and_opening_shows_it_once(): void
    {
        $user = $this->approvedUser(50000);
        $ref = $this->runCheck($user, 'pan-verification', ['pan' => 'abcde1234f'])->json('data.reference');
        // Pretend the client never received the run response (closed the app while it was running).
        VerificationRequest::where('reference', $ref)->update(['result_viewed_at' => null]);

        $this->getJson('/portal-api/v1/runs')->assertOk()
            ->assertJsonPath('data.0.result', null)
            ->assertJsonPath('data.0.result_available', true);

        $this->getJson("/portal-api/v1/runs/$ref")->assertOk()->assertJsonPath('data.result.fields.0.label', 'Name on PAN');
        $this->getJson("/portal-api/v1/runs/$ref")->assertOk()->assertJsonPath('data.result', null)->assertJsonPath('data.result_available', false);
    }

    public function test_admins_still_see_the_result(): void
    {
        $user = $this->approvedUser(50000);
        $ref = $this->runCheck($user, 'pan-verification', ['pan' => 'abcde1234f'])->json('data.reference');
        $this->withoutVite();
        $this->actingAsAdmin();
        $this->get("/admin/activity/$ref")->assertOk()->assertInertia(fn ($p) => $p->where('run.result.fields.0.label', 'Name on PAN'));
    }
}
