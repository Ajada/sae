<?php

namespace Tests\Feature\Tenancy;

use App\Models\Aso;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsTenantFixtures;
use Tests\TestCase;

/**
 * Isolamento entre contas assinantes nos endpoints de ASO.
 */
class AsoTenantIsolationTest extends TestCase
{
    use BuildsTenantFixtures;
    use RefreshDatabase;

    private array $a;
    private array $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->makeTenant('A', '11222333000181', '52998224725');
        $this->b = $this->makeTenant('B', '45723174000110', '11144477735');
        Sanctum::actingAs($this->a['user']);
    }

    private function asoUrl(array $owner, array $linkOwner): string
    {
        return '/api/v1/managed-companies/'.$owner['managed']->uuid
            .'/employment-links/'.$linkOwner['link']->uuid.'/asos';
    }

    private function validPayload(): array
    {
        return [
            'exam_type' => 'periodico',
            'performed_at' => '2026-02-10',
            'next_due_at' => '2027-02-10',
            'esocial_submitted' => false,
        ];
    }

    public function test_user_lists_asos_of_own_link(): void
    {
        $this->getJson($this->asoUrl($this->a, $this->a))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.uuid', $this->a['aso']->uuid);
    }

    public function test_user_cannot_list_asos_of_other_account(): void
    {
        $this->getJson($this->asoUrl($this->b, $this->b))
            ->assertNotFound()
            ->assertJsonMissing(['uuid' => $this->b['aso']->uuid]);
    }

    public function test_user_cannot_mix_own_company_with_link_of_other_account(): void
    {
        $this->getJson($this->asoUrl($this->a, $this->b))->assertNotFound();
        $this->postJson($this->asoUrl($this->a, $this->b), $this->validPayload())->assertNotFound();
    }

    public function test_user_cannot_create_aso_in_other_account(): void
    {
        $before = Aso::count();

        $this->postJson($this->asoUrl($this->b, $this->b), $this->validPayload())->assertNotFound();

        $this->assertSame($before, Aso::count());
        $this->assertSame(1, Aso::where('company_id', $this->b['company']->id)->count());
    }

    public function test_user_creates_aso_in_own_link_scoped_to_own_account(): void
    {
        $this->postJson($this->asoUrl($this->a, $this->a), $this->validPayload())
            ->assertCreated()
            ->assertJsonPath('aso.company_id', $this->a['company']->id);

        $this->assertSame(2, Aso::where('company_id', $this->a['company']->id)->count());
        $this->assertSame(1, Aso::where('company_id', $this->b['company']->id)->count());
    }

    public function test_monitoring_report_contains_only_own_companies(): void
    {
        $response = $this->getJson('/api/v1/aso-monitoring')->assertOk();

        $uuids = collect($response->json('companies'))->pluck('company.uuid')->all();
        $this->assertSame([$this->a['managed']->uuid], $uuids);
    }

    public function test_monitoring_report_with_other_account_header_is_forbidden(): void
    {
        $this->withHeader('X-Company-Id', (string) $this->b['company']->id)
            ->getJson('/api/v1/aso-monitoring')
            ->assertForbidden();
    }
}
