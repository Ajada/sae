<?php

/*
|--------------------------------------------------------------------------
| Certificados digitais e autorizações de transmissão (PR 3)
|--------------------------------------------------------------------------
| Criptografia em envelope:
|  - cada certificado recebe uma chave de dados (DEK) aleatória de 256 bits;
|  - o arquivo PKCS#12 e a senha são cifrados com a DEK (AES-256-GCM);
|  - a DEK é cifrada ("embrulhada") pela chave mestra KEK abaixo;
|  - a KEK é SEPARADA da APP_KEY e nunca é gravada no banco nem no disco de certificados.
| Em produção, a KEK deve vir de um cofre/variável de ambiente do servidor, fora do repositório.
*/

return [
    // Disco privado e exclusivo (não servido pela web). Ver config/filesystems.php.
    'disk' => env('CERTIFICATES_DISK', 'certificates'),

    // Chave mestra (KEK): "base64:" + 32 bytes aleatórios. Gerar com: php artisan sae:certificates-key
    'kek' => env('CERTIFICATES_KEK'),
    'kek_id' => env('CERTIFICATES_KEK_ID', 'v1'),

    // Rotação: KEKs anteriores ainda aceitas para LEITURA, formato "id=base64:...;id2=base64:..."
    'previous_keks' => env('CERTIFICATES_PREVIOUS_KEKS', ''),

    // Limites de upload e avisos.
    'max_upload_kb' => 64,
    'expiring_soon_days' => 30,

    // Papéis (company_user.role) que podem cadastrar, substituir, revogar e validar.
    'manager_roles' => ['owner', 'admin'],
];
