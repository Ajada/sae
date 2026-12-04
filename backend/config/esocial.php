<?php

/*
|--------------------------------------------------------------------------
| eSocial — configuração do gerador de eventos (S.A.E)
|--------------------------------------------------------------------------
| PR 1: apenas geração e validação XSD do S-2220. Não há assinatura nem
| transmissão. Os XSDs em resources/esocial/xsd são cópias fiéis dos oficiais.
*/

return [
    // Leiaute e pacote de esquemas efetivamente usados (ver resources/esocial/xsd/README.md).
    'layout_version' => 'S-1.3',
    'schema_package' => '2026-12-01',
    'xsd_path' => resource_path('esocial/xsd/S-1.3/2026-12-01'),

    // ideEvento/verProc: versão do aplicativo emissor (1 a 20 caracteres).
    'ver_proc' => env('ESOCIAL_VER_PROC', 'SAE-0.1.0'),

    // Fuso usado no identificador do evento (data/hora de geração).
    'timezone' => 'America/Sao_Paulo',

    // ideEvento/tpAmb usado na avaliação de prontidão: 2 = produção restrita.
    // Fixo de propósito: produção (1) somente após aprovação expressa do responsável.
    'environment' => 2,
];
