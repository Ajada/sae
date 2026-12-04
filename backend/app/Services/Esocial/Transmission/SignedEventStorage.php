<?php

namespace App\Services\Esocial\Transmission;

use App\Models\EsocialEvent;
use App\Services\Credentials\EnvelopeEncryption;
use App\Services\Credentials\Exceptions\CredentialException;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Guarda o XML assinado CIFRADO em disco privado (envelope: DEK própria por evento, embrulhada pela KEK).
 * O XML contém CPF e dados clínicos: nunca vai para logs, auditoria ou respostas da API.
 * A leitura confere o hash do conteúdo cifrado, a autenticação GCM e o hash do XML em texto claro.
 */
final class SignedEventStorage
{
    public function __construct(private readonly EnvelopeEncryption $envelope)
    {
    }

    /** @return array{xml_path: string, xml_wrapped_key: string, xml_key_id: string, xml_ciphertext_sha256: string, xml_sha256: string, xml_size: int} */
    public function store(int $companyId, string $signedXml): array
    {
        $key = $this->envelope->newDataKey();
        $payload = $this->envelope->encrypt($key['dek'], $signedXml);
        $path = 'accounts/'.$companyId.'/'.Str::uuid().'.xml.enc';
        $disk = $this->disk();
        try {
            $written = $disk->put($path, $payload, ['visibility' => 'private']);
            $ok = $written === true && hash_equals(hash('sha256', $payload), hash('sha256', (string) $disk->get($path)));
        } catch (Throwable $e) {
            Log::warning('esocial_event.storage_write_failed', ['error' => class_basename($e)]);
            $ok = false;
        }
        if (! $ok) {
            $this->discard($path);
            throw new RuntimeException('Não foi possível armazenar o evento assinado com segurança.');
        }

        return ['xml_path' => $path, 'xml_wrapped_key' => $key['wrapped_key'], 'xml_key_id' => $key['key_id'],
            'xml_ciphertext_sha256' => hash('sha256', $payload), 'xml_sha256' => hash('sha256', $signedXml), 'xml_size' => strlen($signedXml)];
    }

    /** @throws RuntimeException se o arquivo faltar ou não conferir (adulteração/corrupção) */
    public function read(EsocialEvent $event): string
    {
        $disk = $this->disk();
        if (! $event->xml_path || ! $disk->exists($event->xml_path)) {
            throw new RuntimeException('XML assinado do evento não encontrado.');
        }
        $payload = (string) $disk->get($event->xml_path);
        if (! hash_equals((string) $event->xml_ciphertext_sha256, hash('sha256', $payload))) {
            throw new RuntimeException('XML assinado do evento foi alterado em disco.');
        }
        try {
            $xml = $this->envelope->decrypt($this->envelope->unwrap((string) $event->xml_wrapped_key, (string) $event->xml_key_id), $payload);
        } catch (CredentialException) {
            throw new RuntimeException('Não foi possível abrir o XML assinado do evento.');
        }
        if (! hash_equals($event->xml_sha256, hash('sha256', $xml))) {
            throw new RuntimeException('Hash do XML assinado não confere.');
        }

        return $xml;
    }

    /**
     * PR 7: arquivos cifrados que nenhum evento referencia (ex.: processo interrompido entre a gravação e o
     * commit). Só arquivos mais antigos que N minutos, para não tocar em preparações em andamento. Arquivos de
     * eventos substituídos/invalidados continuam referenciados e nunca entram aqui.
     *
     * @return list<string>
     */
    public function orphans(int $olderThanMinutes = 60): array
    {
        $disk = $this->disk();
        $limit = now()->subMinutes(max(5, $olderThanMinutes))->getTimestamp();
        $candidates = array_values(array_filter($disk->allFiles(), function (string $p) use ($disk, $limit) {
            try {
                return str_ends_with($p, '.xml.enc') && $disk->lastModified($p) < $limit;
            } catch (Throwable) {
                return false; // removido entre a listagem e a leitura
            }
        }));
        $referenced = [];
        foreach (array_chunk($candidates, 500) as $chunk) {
            $referenced = array_merge($referenced, EsocialEvent::whereIn('xml_path', $chunk)->pluck('xml_path')->all());
        }

        return array_values(array_diff($candidates, $referenced));
    }

    public const REMOVED = 'removed';       // apagado e confirmado ausente
    public const ABSENT = 'absent';         // já não existia (idempotente)
    public const FAILED = 'failed';         // exclusão falhou: arquivo continua no disco
    public const REFERENCED = 'referenced'; // pertence a um evento registrado: NUNCA é apagado

    /**
     * PR 8: descarte com resultado verificável. Confere o retorno booleano E a ausência final do arquivo; um
     * arquivo referenciado por qualquer evento (inclusive substituído/invalidado) nunca é apagado por aqui.
     */
    public function discard(string $path): string
    {
        if (EsocialEvent::where('xml_path', $path)->exists()) {
            return self::REFERENCED;
        }
        $disk = $this->disk();
        try {
            if (! $disk->exists($path)) {
                return self::ABSENT;
            }
            $deleted = $disk->delete($path);
            $stillThere = $disk->exists($path);
        } catch (Throwable $e) {
            Log::warning('esocial_event.orphan_file', ['file' => basename($path), 'error' => class_basename($e)]);

            return self::FAILED;
        }
        if (! $stillThere) {
            return $deleted === true ? self::REMOVED : self::ABSENT; // false + ausente = removido por outro processo
        }
        Log::warning('esocial_event.orphan_file', ['file' => basename($path), 'error' => 'delete_returned_false']);

        return self::FAILED;
    }

    private function disk(): Filesystem
    {
        return Storage::disk('esocial_events');
    }
}
