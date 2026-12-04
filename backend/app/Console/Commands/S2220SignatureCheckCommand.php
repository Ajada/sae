<?php

namespace App\Console\Commands;

use App\Models\Aso;
use App\Services\Esocial\Signature\S2220SigningService;
use Illuminate\Console\Command;

/**
 * Conferência LOCAL e controlada da assinatura de um ASO com o certificado JÁ cadastrado no cofre
 * (ex.: validação do responsável com o próprio certificado). Não transmite, não consulta o eSocial,
 * não grava o XML, não altera certificado/autorização e não imprime XML, chave ou senha.
 * Deve ser executado pelo responsável, com o ambiente (.env/KEK) de desenvolvimento.
 */
class S2220SignatureCheckCommand extends Command
{
    protected $signature = 'sae:s2220-signature-check {aso : UUID do ASO} {--confirm : Confirma o uso do certificado cadastrado (somente local)}';

    protected $description = 'Confere localmente a assinatura S-2220 de um ASO com o certificado autorizado (sem transmissão)';

    public function handle(S2220SigningService $signing): int
    {
        if (! $this->option('confirm')) {
            $this->warn('Operação usa o certificado cadastrado (somente em memória, sem transmissão). Repita com --confirm.');

            return self::INVALID;
        }
        $aso = Aso::where('uuid', (string) $this->argument('aso'))->first();
        if (! $aso) {
            $this->error('ASO não encontrado.');

            return self::FAILURE;
        }

        $result = $signing->check($aso, null);
        $this->line('Status: '.$result['status'].(isset($result['code']) ? ' ('.$result['code'].')' : ''));
        if (isset($result['message'])) {
            $this->line('Mensagem: '.$result['message']);
        }
        foreach ($result['checks'] ?? [] as $code => $check) {
            $this->line(sprintf('  [%s] %s', $check['ok'] ? 'OK' : 'FALHA', $code));
        }
        if (isset($result['certificate'])) {
            $this->line('Certificado: '.($result['certificate']['subject_cn'] ?? '').' · validade até '.($result['certificate']['valid_until'] ?? ''));
        }
        $this->line('Validação oficial: não realizada. Cadeia ICP-Brasil: não verificada. Nada foi transmitido.');

        return $result['status'] === 'signature_verified_locally' ? self::SUCCESS : self::FAILURE;
    }
}
