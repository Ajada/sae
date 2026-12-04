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
        $this->assertSame(['pending', 'pending', 'pending'], [$items['tls_chain']['status'], $items['return_trust_bundle']['status'], $items['return_signer_identity']['status']]);
        $this->assertSame('not_verified', $items['return_revocation']['status']);
        $this->assertSame(['ok', 'ok', 'ok'], [$items['employer_cnpj']['status'], $items['aso_data']['status'], $items['event_employer']['status']]);
        $this->assertNotEmpty($r->json('sources'));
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
    /** Certificado fictício autoassinado com o CN informado (só o NOME é conferido pelo diagnóstico). */
    private function pemWithCn(string $cn): string
    {
        $cnf = sys_get_temp_dir().DIRECTORY_SEPARATOR.'sae-pr9a-'.getmypid().'.cnf';
        file_put_contents($cnf, "[ req ]
distinguished_name = dn
[ dn ]
");
        $opts = ['config' => $cnf, 'private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA, 'digest_alg' => 'sha256'];
        $key = openssl_pkey_new($opts);
        openssl_x509_export(openssl_csr_sign(openssl_csr_new(['commonName' => $cn], $key, $opts), null, $key, 30, $opts), $pem);

        return $pem;
    }

    public function test_tls_server_chain_return_signer_and_transmitter_are_distinct_materials(): void
    {
        $this->authorizeOwnCertificate($this->a);
        $icp = tempnam(sys_get_temp_dir(), 'icp');
        file_put_contents($icp, $this->pemWithCn('Autoridade Certificadora do SERPRO RFB SSL'));
        config(['esocial.transmission.ca_bundle' => $icp]);
        $items = $this->items($this->getJson($this->url('-readiness')));
        $this->assertSame('pending', $items['tls_chain']['status'], 'Cadeia antiga do Manual 9.10 não é a do comunicado Sectigo.');
        $this->assertStringContainsString('Sectigo Public Server Authentication Root R4', $items['tls_chain']['detail']);

        $sectigo = tempnam(sys_get_temp_dir(), 'sec');
        file_put_contents($sectigo, $this->pemWithCn('Sectigo Public Server Authentication Root R4').$this->pemWithCn('Sectigo Public Server Authentication CA OV R36'));
        config(['esocial.transmission.ca_bundle' => $sectigo, 'esocial.returns.trust_bundle' => $sectigo, 'esocial.returns.signer_cnpjs' => '11222333000181']);
        $r = $this->getJson($this->url('-readiness'));
        $items = $this->items($r);
        $this->assertSame('ok', $items['tls_chain']['status']);
        $this->assertSame('pending', $items['chains_not_equivalent']['status'], 'Mesmo arquivo para HTTPS e retornos é sinalizado.');
        $this->assertSame('declared', $items['return_signer_identity']['status'], 'CNPJ configurado não é tratado como verificado.');
        $this->assertSame('not_verified', $items['return_revocation']['status']);
        $this->assertSame(['credential', 'tls_server', 'return_signer'], [$items['certificate']['group'], $items['tls_chain']['group'], $items['return_trust_bundle']['group']]);
        $this->assertFalse($r->json('ready'));
        @unlink($icp);
        @unlink($sectigo);
    }
}
