<?php

namespace Tests\Unit\Esocial;

use App\Services\Esocial\Support\Empregador;
use App\Services\Esocial\Support\EventIdGenerator;
use App\Services\Esocial\Support\TipoInscricao;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/** Manual do Desenvolvedor v1.16, seção 8.3 + tipos.xsd (TS_Id). */
class EventIdGeneratorTest extends TestCase
{
    private function at(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-12-04 10:30:15', new DateTimeZone('America/Sao_Paulo'));
    }

    public function test_cnpj_base_is_padded_with_zeros_on_the_right(): void
    {
        $id = (new EventIdGenerator)->generate(new Empregador(TipoInscricao::Cnpj, '11222333'), $this->at(), 1);

        $this->assertSame('ID1'.'11222333000000'.'20261204103015'.'00001', $id);
        $this->assertSame(36, strlen($id));
        $this->assertTrue(EventIdGenerator::isValid($id));
    }

    public function test_full_cnpj_and_cpf(): void
    {
        $gen = new EventIdGenerator;

        $this->assertSame('ID11122233300018120261204103015'.'00042',
            $gen->generate(new Empregador(TipoInscricao::Cnpj, '11222333000181'), $this->at(), 42));
        $this->assertSame('ID252998224725000'.'20261204103015'.'99999',
            $gen->generate(new Empregador(TipoInscricao::Cpf, '52998224725'), $this->at(), 99999));
    }

    public function test_alphanumeric_cnpj_base_is_accepted_by_pattern(): void
    {
        $id = (new EventIdGenerator)->generate(new Empregador(TipoInscricao::Cnpj, '12ABC34D'), $this->at(), 7);

        $this->assertSame('ID112ABC34D000000'.'20261204103015'.'00007', $id);
        $this->assertTrue(EventIdGenerator::isValid($id));
    }

    public function test_generation_time_is_converted_to_sao_paulo(): void
    {
        $utc = new DateTimeImmutable('2026-12-04 13:30:15', new DateTimeZone('UTC'));
        $id = (new EventIdGenerator)->generate(new Empregador(TipoInscricao::Cnpj, '11222333'), $utc, 1);

        $this->assertSame('20261204103015', substr($id, 17, 14));
    }

    public function test_random_sequence_stays_valid(): void
    {
        $gen = new EventIdGenerator;
        for ($i = 0; $i < 50; $i++) {
            $this->assertTrue(EventIdGenerator::isValid($gen->generate(new Empregador(TipoInscricao::Cnpj, '11222333'))));
        }
    }

    public function test_sequence_out_of_range_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new EventIdGenerator)->generate(new Empregador(TipoInscricao::Cnpj, '11222333'), $this->at(), 100000);
    }

    public function test_inscription_incompatible_with_type_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new EventIdGenerator)->generate(new Empregador(TipoInscricao::Cpf, '11222333'), $this->at(), 1);
    }

    public function test_is_valid_rejects_malformed_ids(): void
    {
        $this->assertFalse(EventIdGenerator::isValid('ID1112223330000002026120410301500001X'));
        $this->assertFalse(EventIdGenerator::isValid('ID111222333000000202612041030150001'));
        $this->assertFalse(EventIdGenerator::isValid('XX1112223330000002026120410301500001'));
        $this->assertFalse(EventIdGenerator::isValid('ID1112223330000002026120410301A00001'));
    }
}
