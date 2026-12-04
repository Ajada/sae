<?php

namespace Tests\Unit\Esocial;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Garante que os XSDs versionados são os oficiais, sem alteração
 * (pacote "produção em 01/12/2026", ver resources/esocial/xsd/README.md).
 */
class OfficialXsdIntegrityTest extends TestCase
{
    public static function officialFiles(): array
    {
        return [
            'evtMonit' => ['evtMonit.xsd', '0fea8e042f7dd6a261d81a2ca47af6a088108c7614c7019244e7df54c6a8a1c1'],
            'tipos' => ['tipos.xsd', 'a43e48e4b32e91e400f5a261aae8cc453c68834d0afc76bb91bff2bc9b2c9436'],
            'xmldsig' => ['xmldsig-core-schema.xsd', '66393d90addacbbcbc717e6c3a88162a5a0c504e4ab863f16d01814496772b79'],
        ];
    }

    #[DataProvider('officialFiles')]
    public function test_xsd_matches_official_sha256(string $file, string $sha256): void
    {
        $path = dirname(__DIR__, 3).'/resources/esocial/xsd/S-1.3/2026-12-01/'.$file;

        $this->assertFileExists($path);
        $this->assertSame($sha256, hash_file('sha256', $path), "$file difere do XSD oficial.");
    }
}
