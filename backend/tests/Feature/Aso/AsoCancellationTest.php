<?php

namespace Tests\Feature\Aso;

use App\Models\ActivityLog;
use App\Models\Aso;
use App\Models\EsocialEvent;
use App\Services\Esocial\Signature\S2220SigningException;
use App\Services\Esocial\Transmission\S2220EventPreparer;
use App\Services\Esocial\Transmission\S2220TransmissionService;
use App\Services\Esocial\Transmission\SimulatedTransport;
use App\Services\Esocial\Transmission\TransmissionRefusedException;
use App\Services\Esocial\Xml\XsdValidator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsTenantFixtures;
use Tests\Concerns\CompletesS2220Data;
use Tests\Concerns\FakeCertificates;
use Tests\Concerns\PreparesS2220Events;
use Tests\TestCase;

/** PR 7 — cancelamento LÓGICO de ASO (dados e certificados fictícios). */
class AsoCancellationTest extends TestCase
{
    use BuildsTenantFixtures;
    use CompletesS2220Data;
    use FakeCertificates;
    use PreparesS2220Events;
    use RefreshDatabase;

    private const REASON = 'ASO lançado no colaborador errado por engano';

    private array $a;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->setUpTransmissionEnvironment();
    }

    private function base(?array $t = null): string
    {
        $t ??= $this->a;

        return '/api/v1/managed-companies/'.$t['managed']->uuid.'/employment-links/'.$t['link']->uuid.'/asos';
    }

    private function cancel(array $payload = [], ?Aso $aso = null)
    {
        return $this->postJson($this->base().'/'.($aso ?? $this->a['aso'])->uuid.'/cancel', $payload + ['reason' => self::REASON]);
    }

    private function newerAso(): Aso
    {
        return Aso::create(['company_id' => $this->a['company']->id, 'managed_company_id' => $this->a['managed']->id,
            'employment_link_id' => $this->a['link']->id, 'exam_type' => 'periodico', 'performed_at' => now()->subDays(10)->toDateString(),
            'next_due_at' => now()->subDays(2)->toDateString(), 'esocial_submitted' => false]);
    }

    public function test_simple_cancellation_is_logical_audited_and_recalculates_monitoring(): void
    {
        $wrong = $this->newerAso(); // mais recente, com vencimento já passado => "vencido"
        $this->assertSame(1, $this->getJson('/api/v1/aso-monitoring')->json('companies.0.counts.overdue'));
        $this->getJson($this->base())->assertJsonPath('data.0.cancellation.allowed', true)->assertJsonPath('data.0.cancellation.code', 'simple');

        $this->cancel([], $wrong)->assertOk()->assertJsonPath('already_cancelled', false);

        $this->assertNotNull(DB::table('asos')->where('id', $wrong->id)->value('cancelled_at'), 'Registro preservado (sem exclusão física).');
        $this->assertSame(1, $this->getJson($this->base())->json('total'), 'Listagem ignora cancelados.');
        $counts = $this->getJson('/api/v1/aso-monitoring')->json('companies.0.counts');
        $this->assertSame([0, 0], [$counts['overdue'], $counts['without_aso']], 'Vencimento volta a ser o do ASO ativo anterior.');

        $history = $this->getJson($this->base().'/cancelled')->assertOk()->json('data.0');
        $this->assertSame([$wrong->uuid, self::REASON, $this->a['user']->name], [$history['uuid'], $history['reason'], $history['cancelled_by']]);
        $this->assertSame(now()->subDays(2)->toDateString(), $history['previous_next_due_at']);
        $log = ActivityLog::where('action', 'aso.cancelled')->firstOrFail();
        $this->assertStringNotContainsString('engano', json_encode($log->new_values), 'Justificativa fora da auditoria comum.');
    }

    public function test_cancellation_is_idempotent_and_requires_reason_and_permission(): void
    {
        $this->cancel(['reason' => 'curta'])->assertStatus(422);
        $this->cancel()->assertOk();
        $this->postJson($this->base().'/'.$this->a['aso']->uuid.'/cancel', ['reason' => self::REASON])->assertOk()->assertJsonPath('already_cancelled', true);
        $this->assertSame(1, ActivityLog::where('action', 'aso.cancelled')->count());

        DB::table('company_user')->where('user_id', $this->a['user']->id)->update(['role' => 'member', 'is_owner' => false]);
        $other = $this->newerAso();
        $this->cancel([], $other)->assertForbidden();
        $this->getJson($this->base())->assertJsonPath('data.0.cancellation.code', 'not_permitted');
        $this->assertNull($other->fresh()->cancelled_at);
    }

    public function test_never_sent_preparation_is_invalidated_preserving_xml_and_cannot_be_transmitted(): void
    {
        $this->authorizeOwnCertificate($this->a);
        $event = $this->preparedEvent($this->a);
        $this->getJson($this->base())->assertJsonPath('data.0.cancellation.code', 'invalidates_preparation');

        $this->cancel()->assertOk()->assertJsonPath('invalidated_events.0', $event->uuid);

        $e = $event->fresh();
        $this->assertSame([EsocialEvent::INVALIDATED, 'aso_cancelled', null], [$e->status, $e->invalidation_reason, $e->dedupe_key]);
        $this->assertSame([$event->event_id, $event->xml_sha256], [$e->event_id, $e->xml_sha256]);
        $this->assertTrue(Storage::disk('esocial_events')->exists($e->xml_path), 'XML cifrado preservado.');
        $snapshot = Aso::withTrashed()->find($this->a['aso']->id)->cancellation_snapshot;
        $this->assertSame(['prepared', 'invalidated'], [$snapshot['events'][0]['status_before'], $snapshot['events'][0]['status_after']]);

        config(['esocial.transmission.enabled' => true]);
        try {
            app(S2220TransmissionService::class)->transmit($e, $this->operator(), new SimulatedTransport(app(XsdValidator::class), 'received'));
            $this->fail('ASO cancelado não pode ter evento transmitido.');
        } catch (TransmissionRefusedException $ex) {
            $this->assertSame('aso_cancelled', $ex->errorCode);
        }
        $this->getJson($this->eventsUrl($this->a))->assertNotFound(); // rotas do ASO cancelado deixam de existir
        $this->assertSame(0, $e->attempts()->count());
    }

    public function test_received_accepted_or_unknown_events_block_cancellation(): void
    {
        $this->authorizeOwnCertificate($this->a);
        $event = $this->preparedEvent($this->a);
        foreach ([EsocialEvent::RECEIVED => 'event_received', EsocialEvent::PROCESSING => 'event_received',
            EsocialEvent::ACCEPTED => 'event_accepted', EsocialEvent::UNKNOWN => 'event_unknown', EsocialEvent::SENDING => 'event_sending'] as $status => $code) {
            $event->forceFill(['status' => $status])->save();
            $this->cancel()->assertStatus(409)->assertJsonPath('code', $code);
            $this->getJson($this->base())->assertJsonPath('data.0.cancellation.allowed', false);
        }
        $this->assertNull($this->a['aso']->fresh()->cancelled_at);
        $this->assertSame(EsocialEvent::SENDING, $event->fresh()->status, 'Nada alterado no evento.');
    }

    public function test_portal_declaration_requires_explicit_acknowledgement(): void
    {
        DB::table('asos')->where('id', $this->a['aso']->id)->update(['esocial_submitted' => true, 'esocial_submitted_at' => now()]);
        $this->getJson($this->base())->assertJsonPath('data.0.cancellation.requires_portal_acknowledgement', true);
        $this->cancel()->assertStatus(409)->assertJsonPath('code', 'portal_acknowledgement_required');
        $this->assertNull($this->a['aso']->fresh()->cancelled_at);

        $this->cancel(['acknowledge_portal_declaration' => true])->assertOk();
        $aso = Aso::withTrashed()->find($this->a['aso']->id);
        $this->assertTrue($aso->cancellation_snapshot['portal_declaration_acknowledged']);
        $this->assertTrue($aso->cancellation_snapshot['previous']['esocial_submitted'], 'Declaração preservada, não reinterpretada.');
        $this->assertTrue((bool) $aso->esocial_submitted);
        $this->assertTrue($this->getJson($this->base().'/cancelled')->json('data.0.portal_declaration_acknowledged'));
    }

    public function test_other_tenant_cannot_cancel_or_list_cancellations(): void
    {
        $b = $this->makeTenant('B', '45723174000110', '11144477735');
        Sanctum::actingAs($b['user']);
        $this->cancel()->assertNotFound();
        $this->getJson($this->base().'/cancelled')->assertNotFound();
        $this->postJson($this->base($b).'/'.$this->a['aso']->uuid.'/cancel', ['reason' => self::REASON])->assertNotFound();
        $this->assertNull($this->a['aso']->fresh()->cancelled_at);
    }

    public function test_concurrency_with_preparation_and_transmission(): void
    {
        $this->authorizeOwnCertificate($this->a);
        // Envio reivindicado antes (situação "sending") => cancelamento recusado.
        $event = $this->preparedEvent($this->a);
        $event->forceFill(['status' => EsocialEvent::SENDING])->save();
        $this->cancel()->assertStatus(409)->assertJsonPath('code', 'event_sending');

        // Cancelado antes => preparação concorrente que já tinha o ASO em memória é recusada sob trava.
        $event->forceFill(['status' => EsocialEvent::REJECTED, 'dedupe_key' => null])->save();
        $asoInMemory = $this->a['aso']->fresh();
        $this->cancel()->assertOk();
        try {
            app(S2220EventPreparer::class)->prepare($asoInMemory, $this->a['user']->id);
            $this->fail('Preparação de ASO cancelado deveria falhar.');
        } catch (S2220SigningException $e) {
            $this->assertContains($e->errorCode, ['aso_cancelled', 'data_incomplete']);
        }
        $this->assertSame(1, EsocialEvent::count());
        $this->assertSame(count(Storage::disk('esocial_events')->allFiles()), EsocialEvent::count(), 'Nenhum arquivo órfão.');
    }
}
