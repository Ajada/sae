<?php

namespace Tests\Feature\Esocial;

use App\Models\EsocialHomologationDeclaration;
use App\Models\EsocialStatusQuery;
use App\Models\EsocialTransmissionAttempt;
use App\Services\Esocial\Transmission\TransmissionPreflight;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsTenantFixtures;
use Tests\Concerns\CompletesS2220Data;
use Tests\Concerns\FakeCertificates;
use Tests\Concerns\PreparesS2220Events;
use Tests\TestCase;

/** PR 8 — diagnóstico de prontidão para homologação (somente leitura) e declarações não verificadas. */
class HomologationReadinessTest extends TestCase
{
    use BuildsTenantFixtures;
    use CompletesS2220Data;
    use FakeCertificates;
    use PreparesS2220Events;
    use RefreshDatabase;

    private array $a;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->setUpTransmissionEnvironment();
    }

    private function url(string $suffix = ''): string
    {
        return '/api/v1/managed-companies/'.$this->a['managed']->uuid.'/esocial/homologation'.$suffix;
    }

    private function items($response): \Illuminate\Support\Collection
    {
        return collect($response->json('items'))->keyBy('code');
    }

    public function test_diagnostic_is_read_only_never_ready_and_never_infers_esocial_registration(): void
    {
        $this->authorizeOwnCertificate($this->a);
        $event = $this->preparedEvent($this->a);
        $before = [DB::table('esocial_events')->get()->toJson(), EsocialTransmissionAttempt::count(), EsocialStatusQuery::count()];

        $r = $this->getJson($this->url('-readiness?aso='.$this->a['aso']->uuid))->assertOk()
            ->assertJsonPath('ready', false)->assertJsonPath('network_accessed', false);
        $items = $this->items($r);
        $this->assertSame('ok', $items['certificate']['status']);
        $this->assertSame('not_verified', $items['employer']['status'], 'Cadastro no S.A.E não prova S-1000 no eSocial.');
        $this->assertSame('not_verified', $items['link']['status']);
        $this->assertSame(['ok', 'ok', 'ok'], [$items['event_state']['status'], $items['event_xml']['status'], $items['event_content']['status']]);
        $this->assertSame(['pending', 'pending'], [$items['tls_chain']['status'], $items['return_trust']['status']]);
        foreach (['transmit', 'query_official', 'enabled', 'restricted', 'release', 'driver'] as $blocked) {
            $this->assertSame('blocked', $items[$blocked]['status'], $blocked);
        }
        $this->assertSame('ok', $items['production']['status']);
        $this->assertFalse(TransmissionPreflight::REAL_TRANSMISSION_RELEASED);
        foreach (['52998224725', '<evtMonit', 'PRIVATE KEY', self::FAKE_PASSWORD] as $needle) {
            $this->assertStringNotContainsString($needle, $r->getContent());
        }
        $this->assertSame($before, [DB::table('esocial_events')->get()->toJson(), EsocialTransmissionAttempt::count(), EsocialStatusQuery::count()]);
        $this->assertSame($event->status, $event->fresh()->status);
    }

    public function test_declarations_are_explicit_and_shown_as_not_verified(): void
    {
        $this->postJson($this->url('-declarations'), ['kind' => 'employer_registered'])->assertStatus(422); // confirmação obrigatória
        $this->postJson($this->url('-declarations'), ['kind' => 'employer_registered', 'confirm' => true, 'note' => 'S-1000 enviado pelo portal'])
            ->assertCreated()->assertJsonPath('declaration.verification', 'not_verified');
        $this->postJson($this->url('-declarations'), ['kind' => 'link_registered', 'confirm' => true])->assertStatus(422); // vínculo obrigatório
        $decl = $this->postJson($this->url('-declarations'), ['kind' => 'link_registered', 'confirm' => true,
            'employment_link_uuid' => $this->a['link']->uuid])->assertCreated()->json('declaration.uuid');

        $items = $this->items($this->getJson($this->url('-readiness?aso='.$this->a['aso']->uuid)));
        $this->assertSame(['declared', 'declared'], [$items['employer']['status'], $items['link']['status']]);
        $this->assertStringContainsString('não verificado no eSocial', $items['employer']['detail']);

        $this->postJson($this->url('-declarations/'.$decl.'/withdraw'))->assertOk();
        $this->assertSame('not_verified', $this->items($this->getJson($this->url('-readiness?aso='.$this->a['aso']->uuid)))['link']['status']);
        $this->assertSame(2, EsocialHomologationDeclaration::count(), 'Retirada preserva o histórico.');
    }

    public function test_restricted_to_account_managers_and_isolated_by_tenant(): void
    {
        $b = $this->makeTenant('B', '45723174000110', '11144477735');
        Sanctum::actingAs($b['user']);
        $this->getJson($this->url('-readiness'))->assertNotFound();
        $this->postJson($this->url('-declarations'), ['kind' => 'employer_registered', 'confirm' => true])->assertNotFound();
        $this->getJson('/api/v1/managed-companies/'.$b['managed']->uuid.'/esocial/homologation-readiness?aso='.$this->a['aso']->uuid)->assertNotFound();

        Sanctum::actingAs($this->a['user']);
        DB::table('company_user')->where('user_id', $this->a['user']->id)->update(['role' => 'member', 'is_owner' => false]);
        $this->getJson($this->url('-readiness'))->assertForbidden();
        $this->assertSame(0, EsocialHomologationDeclaration::count());
    }

    public function test_command_prints_diagnostic_without_secrets(): void
    {
        $this->authorizeOwnCertificate($this->a);
        $this->artisan('sae:esocial-homologation-check', ['managed_company' => $this->a['managed']->uuid])
            ->expectsOutputToContain('NÃO pronto para homologação. Nenhuma conexão foi feita.')
            ->doesntExpectOutputToContain(self::FAKE_PASSWORD)
            ->assertExitCode(0);
        $this->artisan('sae:esocial-homologation-check', ['managed_company' => 'inexistente'])->assertExitCode(2);
    }
}
