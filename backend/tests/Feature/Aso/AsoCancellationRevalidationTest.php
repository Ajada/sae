<?php

namespace Tests\Feature\Aso;

use App\Models\ActivityLog;
use App\Models\Aso;
use App\Models\EsocialEvent;
use App\Services\Esocial\Signature\S2220SigningException;
use App\Services\Esocial\Transmission\ProcessingPollSchedule;
use App\Services\Esocial\Transmission\S2220EventPreparer;
use App\Services\Esocial\Transmission\S2220TransmissionService;
use App\Services\Esocial\Transmission\TransmissionRefusedException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BuildsTenantFixtures;
use Tests\Concerns\CompletesS2220Data;
use Tests\Concerns\FakeCertificates;
use Tests\Concerns\PreparesS2220Events;
use Tests\TestCase;

/** PR 8 — revalidação das regras de cancelamento lógico do PR 7. */
class AsoCancellationRevalidationTest extends TestCase
{
    use BuildsTenantFixtures;
    use CompletesS2220Data;
    use FakeCertificates;
    use PreparesS2220Events;
    use RefreshDatabase;

    private const REASON = 'Exame registrado com dados clinicos incorretos';

    private array $a;
    private EsocialEvent $event;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->setUpTransmissionEnvironment();
        $this->authorizeOwnCertificate($this->a);
        $this->event = $this->preparedEvent($this->a);
    }

    private function cancelUrl(): string
    {
        return '/api/v1/managed-companies/'.$this->a['managed']->uuid.'/employment-links/'.$this->a['link']->uuid.'/asos/'.$this->a['aso']->uuid.'/cancel';
    }

    private function cancelNow(): void
    {
        $this->postJson($this->cancelUrl(), ['reason' => self::REASON])->assertOk();
    }

    public function test_cancelled_aso_cannot_generate_check_or_transmit_events(): void
    {
        $this->cancelNow();
        $aso = Aso::withTrashed()->findOrFail($this->a['aso']->id);

        try {
            app(S2220EventPreparer::class)->prepare($aso, $this->a['user']->id);
            $this->fail('ASO cancelado não gera evento.');
        } catch (S2220SigningException $e) {
            $this->assertSame('aso_cancelled', $e->errorCode);
        }
        $base = $this->asoUrlFor($this->a);
        $this->getJson($base)->assertNotFound();
        $this->postJson($base.'/signature-check')->assertNotFound();
        $this->postJson($base.'/events/prepare')->assertNotFound();
        $this->getJson($base.'/events/'.$this->event->uuid.'/transmission-check')->assertNotFound();

        config(['esocial.transmission.enabled' => true]);
        try {
            app(S2220TransmissionService::class)->transmit($this->event->fresh(), $this->operator());
            $this->fail('Evento de ASO cancelado não é transmitido.');
        } catch (TransmissionRefusedException $e) {
            $this->assertSame('aso_cancelled', $e->errorCode);
        }
        $this->artisan('sae:s2220-signature-check', ['aso' => $aso->uuid, '--confirm' => true])->assertExitCode(1);
        $this->assertSame(1, EsocialEvent::count());
        $this->assertSame(1, count(Storage::disk('esocial_events')->allFiles()), 'Sem novos arquivos.');
    }

    public function test_invalidated_preparation_is_preserved_and_never_polled(): void
    {
        $this->cancelNow();
        $e = $this->event->fresh();
        $this->assertSame(EsocialEvent::INVALIDATED, $e->status);
        $this->assertTrue(Storage::disk('esocial_events')->exists($e->xml_path));
        $e->forceFill(['next_query_at' => now()->subHour(), 'last_protocol' => '1.8.202612.0000000000000000001'])->saveQuietly();
        $this->assertCount(0, app(ProcessingPollSchedule::class)->due());
    }

    public function test_sent_accepted_or_unknown_events_still_block_simple_cancellation(): void
    {
        foreach ([EsocialEvent::SENDING, EsocialEvent::RECEIVED, EsocialEvent::PROCESSING, EsocialEvent::ACCEPTED, EsocialEvent::UNKNOWN] as $status) {
            $this->event->forceFill(['status' => $status])->save();
            $this->postJson($this->cancelUrl(), ['reason' => self::REASON])->assertStatus(409);
        }
        $this->assertNull($this->a['aso']->fresh()->cancelled_at);
    }

    public function test_monitoring_alerts_and_listing_ignore_cancelled(): void
    {
        $this->assertSame(1, $this->getJson('/api/v1/aso-monitoring')->json('companies.0.counts.active'));
        $this->assertSame(0, $this->getJson('/api/v1/aso-monitoring')->json('companies.0.counts.without_aso'));
        $this->cancelNow();
        $this->assertSame(1, $this->getJson('/api/v1/aso-monitoring')->json('companies.0.counts.without_aso'), 'Sem ASO ativo após o cancelamento.');
        $this->assertSame(0, Aso::count());
        $this->assertSame(1, Aso::withTrashed()->count(), 'Registro preservado.');
        $this->artisan('sae:notify-asos', ['--dry-run' => true])->assertExitCode(0); // alertas usam o mesmo serviço
    }

    public function test_cancellation_reason_does_not_leak(): void
    {
        $this->cancelNow();
        $aso = Aso::withTrashed()->findOrFail($this->a['aso']->id);
        $this->assertArrayNotHasKey('cancellation_reason', $aso->toArray());
        $this->assertStringNotContainsString('clinicos', ActivityLog::all()->toJson());
        $this->assertStringNotContainsString('clinicos', $this->postJson($this->cancelUrl(), ['reason' => self::REASON])->getContent());

        $list = '/api/v1/managed-companies/'.$this->a['managed']->uuid.'/employment-links/'.$this->a['link']->uuid.'/asos/cancelled';
        $this->getJson($list)->assertJsonPath('data.0.reason', self::REASON)->assertJsonPath('reason_visible', true);
        DB::table('company_user')->where('user_id', $this->a['user']->id)->update(['role' => 'member', 'is_owner' => false]);
        $this->getJson($list)->assertOk()->assertJsonPath('data.0.reason', null)->assertJsonPath('reason_visible', false);
        $this->assertStringNotContainsString('clinicos', (string) @file_get_contents(storage_path('logs/laravel.log')));
    }
}
