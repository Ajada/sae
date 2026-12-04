<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Encryption\Encrypter;

/**
 * Gera uma chave mestra (KEK) para os certificados. Apenas EXIBE a chave: o responsável deve
 * colocá-la no ambiente do servidor (CERTIFICATES_KEK), fora do repositório e diferente da APP_KEY.
 * Não altera o .env nem certificados existentes.
 */
class GenerateCertificatesKeyCommand extends Command
{
    protected $signature = 'sae:certificates-key';

    protected $description = 'Gera uma chave mestra (CERTIFICATES_KEK) para cifrar certificados digitais';

    public function handle(): int
    {
        $key = 'base64:'.base64_encode(Encrypter::generateKey('aes-256-gcm'));
        $this->line('Defina no ambiente do servidor (não versionar):');
        $this->line('CERTIFICATES_KEK='.$key);
        $this->line('CERTIFICATES_KEK_ID=v1');
        $this->warn('Guarde a chave em local seguro: sem ela, os certificados cadastrados não poderão ser abertos.');

        return self::SUCCESS;
    }
}
