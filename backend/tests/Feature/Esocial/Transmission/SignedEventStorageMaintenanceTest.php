<?php

namespace Tests\Feature\Esocial\Transmission;

use App\Models\EsocialEvent;
use App\Services\Esocial\Transmission\SignedEventStorage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BuildsTenantFixtures;
use Tests\Concerns\CompletesS2220Data;
use Tests\Concerns\FakeCertificates;
use Tests\Concerns\PreparesS2220Events;
use Tests\TestCase;

/** PR 8 — descarte verificável e varredura idempotente de arquivos cifrados de eventos. */
class SignedEventStorageMaintenanceTest extends TestCase
{
    use BuildsTenantFixtures;
    use CompletesS2220Data;
    use FakeCertificates;
    use PreparesS2220Events;
    use RefreshDatabase;

    private array $a;
    private EsocialEvent $event;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->setUpTransmissionEnvironment();
        $this->authorizeOwnCertificate($this->a);
        $this->event = $this->preparedEvent($this->a);
    }

    private function storage(): SignedEventStorage { return app(SignedEventStorage::class); }

    private function orphan(string $name = 'orfao'): string
    {
        $path = 'accounts/'.$this->a['company']->id.'/'.$name.'.xml.enc';
        Storage::disk('esocial_events')->put($path, 'conteudo-cifrado-ficticio');

        return $path;
    }

    private ?\Illuminate\Filesystem\FilesystemAdapter $real = null;

    /** Disco (mesmos arquivos) cujo delete() devolve false ou lança, mantendo o arquivo. */
    private function failingDisk(bool $throw = false): void
    {
        $this->real ??= Storage::disk('esocial_events');
        $disk = new class($this->real->getDriver(), $this->real->getAdapter(), $this->real->getConfig()) extends \Illuminate\Filesystem\FilesystemAdapter {
            public bool $throw = false;
            public function delete($paths)
            {
                if ($this->throw) {
                    throw new \RuntimeException('falha de E/S simulada');
                }

                return false;
            }
        };
        $disk->throw = $throw;
        Storage::set('esocial_events', $disk);
    }

    private function healthyDisk(): void
    {
        if ($this->real) {
            Storage::set('esocial_events', $this->real);
        }
    }

    public function test_discard_distinguishes_removed_absent_failed_and_referenced(): void
    {
        $path = $this->orphan();
        $this->assertSame(SignedEventStorage::REMOVED, $this->storage()->discard($path));
        $this->assertSame(SignedEventStorage::ABSENT, $this->storage()->discard($path), 'Idempotente.');

        $this->assertSame(SignedEventStorage::REFERENCED, $this->storage()->discard($this->event->xml_path));
        $this->assertTrue(Storage::disk('esocial_events')->exists($this->event->xml_path), 'Arquivo de evento nunca é apagado.');

        $kept = $this->orphan('falha');
        $this->failingDisk();
        $this->assertSame(SignedEventStorage::FAILED, $this->storage()->discard($kept), 'delete() = false não conta como removido.');
        $this->failingDisk(throw: true);
        $this->assertSame(SignedEventStorage::FAILED, $this->storage()->discard($kept));
        $this->assertTrue(Storage::disk('esocial_events')->exists($kept));
    }

    public function test_sweep_counts_only_confirmed_removals_and_is_idempotent(): void
    {
        $this->orphan('a');
        $this->orphan('b');
        $this->travel(2)->hours();

        $this->failingDisk();
        $this->artisan('sae:esocial-sweep-orphans')->expectsOutputToContain('removidos: 0 · Já ausentes: 0 · Falhas: 2')->assertExitCode(1);
        $this->assertCount(3, Storage::disk('esocial_events')->allFiles());

        $this->healthyDisk();
        $this->artisan('sae:esocial-sweep-orphans')->expectsOutputToContain('removidos: 2 · Já ausentes: 0 · Falhas: 0')->assertExitCode(0);
        $this->artisan('sae:esocial-sweep-orphans')->expectsOutputToContain('removidos: 0')->assertExitCode(0);
        $this->assertTrue(Storage::disk('esocial_events')->exists($this->event->xml_path));
    }

    public function test_file_that_becomes_referenced_during_the_sweep_is_preserved(): void
    {
        $path = $this->orphan('em-uso');
        $this->travel(2)->hours();
        $listed = $this->storage()->orphans(60);
        $this->assertContains($path, $listed);

        // Concorrência: entre a listagem e o descarte, um registro passou a referenciar o arquivo.
        $this->event->forceFill(['xml_path' => $path])->saveQuietly();
        $this->assertSame(SignedEventStorage::REFERENCED, $this->storage()->discard($path));
        $this->assertTrue(Storage::disk('esocial_events')->exists($path));
    }
}
