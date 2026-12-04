<?php

namespace Tests\Concerns;

use App\Models\EsocialEvent;
use App\Services\Esocial\Transmission\S2220EventPreparer;
use Illuminate\Support\Facades\Storage;

/**
 * Prepara um evento S-2220 FICTÍCIO: tenant completo + certificado fictício autorizado (uso próprio).
 * Requer os traits BuildsTenantFixtures, CompletesS2220Data e FakeCertificates no teste.
 */
trait PreparesS2220Events
{
    protected function setUpTransmissionEnvironment(): array
    {
        $this->setUpCertificateEnvironment();
        Storage::fake('esocial_events');
        $this->seedEsocialTables();
        $tenant = $this->makeTenant('A', '11222333000181', '52998224725');
        $this->completeS2220($tenant);
        \Laravel\Sanctum\Sanctum::actingAs($tenant['user']);

        return $tenant;
    }

    protected function authorizeOwnCertificate(array $tenant, string $slot = 'a'): string
    {
        $uuid = $this->uploadCertificate([], $this->makePkcs12('EMPRESA FICTICIA LTDA:11222333000181', keySlot: $slot))
            ->assertCreated()->json('certificate.uuid');
        $this->postJson('/api/v1/transmission-authorizations', ['managed_company_uuid' => $tenant['managed']->uuid,
            'certificate_uuid' => $uuid, 'usage_type' => 'own'])->assertCreated();

        return $uuid;
    }

    protected function preparedEvent(array $tenant): EsocialEvent
    {
        return app(S2220EventPreparer::class)->prepare($tenant['aso']->fresh(), $tenant['user']->id)['event'];
    }

    /**
     * Contexto de processo interno AUTORIZADO SOMENTE NO TESTE (esocial.permissions.system), para exercitar o fluxo
     * real com transportes simulados. Em produção as listas são vazias.
     */
    protected function operator(): \App\Services\Esocial\OperationContext
    {
        config(['esocial.permissions.system.transmit' => ['tests:harness'], 'esocial.permissions.system.query_official' => ['tests:harness']]);

        return \App\Services\Esocial\OperationContext::system('tests:harness');
    }

    protected function eventsUrl(array $tenant): string
    {
        return $this->asoUrlFor($tenant).'/events';
    }
}
