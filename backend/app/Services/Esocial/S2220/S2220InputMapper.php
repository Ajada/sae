<?php

namespace App\Services\Esocial\S2220;

use App\Services\Esocial\Exceptions\EsocialValidationException;
use App\Services\Esocial\S2220\Data\Aso;
use App\Services\Esocial\S2220\Data\Exame;
use App\Services\Esocial\S2220\Data\IdeEvento;
use App\Services\Esocial\S2220\Data\Medico;
use App\Services\Esocial\S2220\Data\ResponsavelMonitoramento;
use App\Services\Esocial\S2220\Data\S2220Event;
use App\Services\Esocial\S2220\Data\Vinculo;
use App\Services\Esocial\S2220\Enums\IndicacaoResultado;
use App\Services\Esocial\S2220\Enums\OrdemExame;
use App\Services\Esocial\S2220\Enums\ResultadoAso;
use App\Services\Esocial\S2220\Enums\TipoExameOcupacional;
use App\Services\Esocial\Support\Ambiente;
use App\Services\Esocial\Support\Documents;
use App\Services\Esocial\Support\Empregador;
use App\Services\Esocial\Support\IndicadorRetificacao;
use App\Services\Esocial\Support\TipoInscricao;
use App\Services\Esocial\Support\ValidationError as E;
use BackedEnum;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;

/**
 * Converte e valida os dados de entrada do S-2220 (leiaute S-1.3, cons. até NT 08/2026).
 *
 * Entrada: array com os nomes do leiaute.
 *   ideEvento   { indRetif, nrRecibo?, tpAmb }
 *   ideEmpregador { tpInsc, nrInsc }
 *   ideVinculo  { cpfTrab, matricula?, codCateg? }
 *   exMedOcup   { tpExameOcup, aso { dtAso, resAso?, exame[1..99] { dtExm, procRealizado, obsProc?,
 *                 ordExame?, indResult? }, medico { nmMed, nrCRM?, ufCRM? } },
 *                 respMonit? { cpfResp?, nmResp, nrCRM, ufCRM } }
 *   contexto?   { trabalhadorResideExterior?: bool, dataAdmissao?: Y-m-d }  (apenas validação, não vai ao XML)
 *
 * Todas as falhas são reunidas em uma única EsocialValidationException.
 * Não verificado aqui (dependem de tabelas/eventos externos): existência do código em
 * Tabela 27/Tabela 01, coerência com S-1000/S-2200/S-2300 e regras de servidor do eSocial.
 */
final class S2220InputMapper
{
    /** procRealizado que exige obsProc (evtMonit.xsd, obsProc). */
    public const PROC_REQUIRING_OBS = ['0583', '0998', '0999', '1128', '1230', '1992', '1993', '1994', '1995', '1996', '1997', '1998', '1999', '9999'];

    /** procRealizado que exige ordExame (evtMonit.xsd, ordExame). */
    public const PROC_REQUIRING_ORDER = ['0281'];

    public const UFS = ['AC', 'AL', 'AP', 'AM', 'BA', 'CE', 'DF', 'ES', 'GO', 'MA', 'MT', 'MS', 'MG', 'PA', 'PB', 'PR', 'PE', 'PI', 'RJ', 'RN', 'RS', 'RO', 'RR', 'SC', 'SP', 'SE', 'TO'];

    /** @var list<E> */
    private array $errors = [];

    public function __construct(private readonly string $timezone = 'America/Sao_Paulo')
    {
    }

    /** @throws EsocialValidationException */
    public function map(array $input, ?DateTimeInterface $today = null): S2220Event
    {
        $this->errors = [];
        $today = DateTimeImmutable::createFromInterface($today ?? new DateTimeImmutable('now'))
            ->setTimezone(new DateTimeZone($this->timezone))->setTime(0, 0);

        $ideEvento = $this->ideEvento($this->group($input, 'ideEvento'));
        $empregador = $this->empregador($this->group($input, 'ideEmpregador'));
        $vinculo = $this->vinculo($this->group($input, 'ideVinculo'));

        $ex = $this->group($input, 'exMedOcup');
        $tipo = $this->enum($ex, 'tpExameOcup', 'exMedOcup.tpExameOcup', TipoExameOcupacional::class, true);
        $contexto = is_array($input['contexto'] ?? null) ? $input['contexto'] : [];
        $aso = $this->aso($this->group($ex, 'aso', 'exMedOcup.aso'), $today, $tipo, $contexto);
        $resp = array_key_exists('respMonit', $ex) && $ex['respMonit'] !== null
            ? $this->respMonit(is_array($ex['respMonit']) ? $ex['respMonit'] : [])
            : null;

        if ($this->errors !== []) {
            throw new EsocialValidationException($this->errors);
        }

        return new S2220Event($ideEvento, $empregador, $vinculo, $tipo, $aso, $resp);
    }

    // ---------------------------------------------------------------- grupos

    private function ideEvento(array $g): ?IdeEvento
    {
        $indRetif = $this->enum($g, 'indRetif', 'ideEvento.indRetif', IndicadorRetificacao::class, true);
        $tpAmb = $this->enum($g, 'tpAmb', 'ideEvento.tpAmb', Ambiente::class, true);
        $nrRecibo = $this->text($g, 'nrRecibo', 'ideEvento.nrRecibo');

        if ($indRetif === IndicadorRetificacao::Retificacao) {
            if (! $this->present($g, 'nrRecibo')) {
                $this->add('ideEvento.nrRecibo', E::CONDITIONAL_REQUIRED, 'Informe o recibo do evento a ser retificado (indRetif = 2).');
            } elseif ($nrRecibo !== null && ! preg_match('/^1\.\d\.\d{19}$/', $nrRecibo)) {
                $this->add('ideEvento.nrRecibo', E::INVALID_FORMAT, 'Recibo deve ter 23 posições no formato 1.N.NNNNNNNNNNNNNNNNNNN.');
            }
        } elseif ($indRetif === IndicadorRetificacao::Original && $this->present($g, 'nrRecibo')) {
            $this->add('ideEvento.nrRecibo', E::NOT_ALLOWED, 'Recibo só deve ser informado em retificação (indRetif = 2).');
        }

        return $indRetif && $tpAmb ? new IdeEvento($indRetif, $tpAmb, $indRetif === IndicadorRetificacao::Retificacao ? $nrRecibo : null) : null;
    }

    private function empregador(array $g): ?Empregador
    {
        $tpInsc = $this->enum($g, 'tpInsc', 'ideEmpregador.tpInsc', TipoInscricao::class, true);
        $nrInsc = $this->text($g, 'nrInsc', 'ideEmpregador.nrInsc');
        if ($nrInsc === null) {
            if (! $this->present($g, 'nrInsc')) {
                $this->add('ideEmpregador.nrInsc', E::REQUIRED, 'Informe o número de inscrição do empregador.');
            }

            return null;
        }
        $nrInsc = strtoupper((string) preg_replace('/[.\-\/\s]/', '', $nrInsc));
        if ($tpInsc === TipoInscricao::Cpf) {
            if (! preg_match('/^\d{11}$/', $nrInsc)) {
                $this->add('ideEmpregador.nrInsc', E::INVALID_FORMAT, 'CPF do empregador deve ter 11 dígitos.');
            } elseif (! Documents::isValidCpf($nrInsc)) {
                $this->add('ideEmpregador.nrInsc', E::INVALID_DOCUMENT, 'CPF do empregador inválido.');
            }
        } elseif ($tpInsc === TipoInscricao::Cnpj) {
            if (preg_match('/^[A-Z0-9]{12}\d{2}$/', $nrInsc)) {
                if (! Documents::isValidCnpj($nrInsc)) {
                    $this->add('ideEmpregador.nrInsc', E::INVALID_DOCUMENT, 'CNPJ do empregador inválido.');
                }
            } elseif (! preg_match('/^[A-Z0-9]{8}$/', $nrInsc)) {
                $this->add('ideEmpregador.nrInsc', E::INVALID_FORMAT, 'Para CNPJ, informe a base (8 posições) ou o CNPJ completo (14 posições), conforme o S-1000.');
            }
        }

        return $tpInsc ? new Empregador($tpInsc, $nrInsc) : null;
    }

    private function vinculo(array $g): ?Vinculo
    {
        $cpf = $this->text($g, 'cpfTrab', 'ideVinculo.cpfTrab');
        $cpfOk = false;
        if ($cpf === null) {
            if (! $this->present($g, 'cpfTrab')) {
                $this->add('ideVinculo.cpfTrab', E::REQUIRED, 'Informe o CPF do trabalhador.');
            }
        } else {
            $cpf = (string) preg_replace('/[.\-\s]/', '', $cpf);
            if (! preg_match('/^\d{11}$/', $cpf)) {
                $this->add('ideVinculo.cpfTrab', E::INVALID_FORMAT, 'CPF do trabalhador deve ter 11 dígitos.');
            } elseif (! Documents::isValidCpf($cpf)) {
                $this->add('ideVinculo.cpfTrab', E::INVALID_DOCUMENT, 'CPF do trabalhador inválido.');
            } else {
                $cpfOk = true;
            }
        }

        $matricula = $this->text($g, 'matricula', 'ideVinculo.matricula');
        $this->length($matricula, 'ideVinculo.matricula', 1, 30);

        $codCateg = $this->text($g, 'codCateg', 'ideVinculo.codCateg');
        if ($codCateg !== null && ! preg_match('/^\d{3}$/', $codCateg)) {
            $this->add('ideVinculo.codCateg', E::INVALID_FORMAT, 'Código de categoria deve ter 3 dígitos (Tabela 01).');
        }

        $temMatricula = $this->present($g, 'matricula');
        $temCateg = $this->present($g, 'codCateg');
        if (! $temMatricula && ! $temCateg) {
            $this->add('ideVinculo.matricula', E::CONDITIONAL_REQUIRED, 'Informe a matrícula do vínculo ou, para TSVE sem matrícula no S-2300, o código de categoria.');
        } elseif ($temMatricula && $temCateg) {
            $this->add('ideVinculo.codCateg', E::NOT_ALLOWED, 'Código de categoria é exclusivo: não informe quando houver matrícula.');
        }

        return $cpfOk ? new Vinculo($cpf, $matricula, $matricula === null ? $codCateg : null) : null;
    }

    private function aso(array $g, DateTimeImmutable $today, ?TipoExameOcupacional $tipo, array $contexto): ?Aso
    {
        $dtAso = $this->date($g, 'dtAso', 'exMedOcup.aso.dtAso', true);
        if ($dtAso && $dtAso > $today) {
            $this->add('exMedOcup.aso.dtAso', E::FUTURE_DATE, 'A data do ASO não pode ser posterior à data atual.');
        }

        $admissao = $this->date($contexto, 'dataAdmissao', 'contexto.dataAdmissao', false);
        if ($dtAso && $admissao && $tipo !== null && $tipo !== TipoExameOcupacional::Admissional && $dtAso < $admissao) {
            $this->add('exMedOcup.aso.dtAso', E::DATE_ORDER, 'Para exame não admissional, a data do ASO deve ser igual ou posterior à admissão/início.');
        }

        $resAso = $this->enum($g, 'resAso', 'exMedOcup.aso.resAso', ResultadoAso::class, false);

        $exames = [];
        $lista = $g['exame'] ?? null;
        if (! is_array($lista) || $lista === []) {
            $this->add('exMedOcup.aso.exame', E::REQUIRED, 'Informe ao menos um exame/avaliação clínica realizado.');
        } elseif (count($lista) > 99) {
            $this->add('exMedOcup.aso.exame', E::OUT_OF_RANGE, 'O ASO admite no máximo 99 exames.');
        } else {
            $chaves = [];
            foreach (array_values($lista) as $i => $item) {
                $exame = $this->exame(is_array($item) ? $item : [], "exMedOcup.aso.exame.$i", $dtAso);
                if ($exame) {
                    $chave = $exame->dtExm->format('Y-m-d').'|'.$exame->procRealizado;
                    if (isset($chaves[$chave])) {
                        $this->add("exMedOcup.aso.exame.$i", E::DUPLICATE, 'Exame repetido (mesma data e procedimento).');
                    }
                    $chaves[$chave] = true;
                    $exames[] = $exame;
                }
            }
        }

        $medico = $this->medico($this->group($g, 'medico', 'exMedOcup.aso.medico'), (bool) ($contexto['trabalhadorResideExterior'] ?? false));

        return $dtAso && $medico && $exames !== [] ? new Aso($dtAso, $exames, $medico, $resAso) : null;
    }

    private function exame(array $g, string $path, ?DateTimeImmutable $dtAso): ?Exame
    {
        $dtExm = $this->date($g, 'dtExm', "$path.dtExm", true);
        if ($dtExm && $dtAso && $dtExm > $dtAso) {
            $this->add("$path.dtExm", E::DATE_ORDER, 'A data do exame deve ser igual ou anterior à data do ASO.');
        }

        $raw = $g['procRealizado'] ?? null;
        $proc = is_int($raw) && $raw >= 0 && $raw <= 9999
            ? str_pad((string) $raw, 4, '0', STR_PAD_LEFT)
            : $this->text($g, 'procRealizado', "$path.procRealizado");
        if ($proc === null) {
            if (! $this->present($g, 'procRealizado')) {
                $this->add("$path.procRealizado", E::REQUIRED, 'Informe o código do procedimento (Tabela 27).');
            }
        } elseif (! preg_match('/^\d{4}$/', $proc)) {
            $this->add("$path.procRealizado", E::INVALID_FORMAT, 'Código do procedimento deve ter 4 dígitos (Tabela 27).');
            $proc = null;
        }

        $obs = $this->text($g, 'obsProc', "$path.obsProc");
        $this->length($obs, "$path.obsProc", 1, 999);
        if ($proc && ! $this->present($g, 'obsProc') && in_array($proc, self::PROC_REQUIRING_OBS, true)) {
            $this->add("$path.obsProc", E::CONDITIONAL_REQUIRED, "Observação obrigatória para o procedimento $proc.");
        }

        $ord = $this->enum($g, 'ordExame', "$path.ordExame", OrdemExame::class, false);
        if ($proc && $ord === null && in_array($proc, self::PROC_REQUIRING_ORDER, true) && ! $this->present($g, 'ordExame')) {
            $this->add("$path.ordExame", E::CONDITIONAL_REQUIRED, "Ordem do exame obrigatória para o procedimento $proc.");
        }

        $ind = $this->enum($g, 'indResult', "$path.indResult", IndicacaoResultado::class, false);

        return $dtExm && $proc ? new Exame($dtExm, $proc, $obs, $ord, $ind) : null;
    }

    private function medico(array $g, bool $exterior): ?Medico
    {
        $nome = $this->text($g, 'nmMed', 'exMedOcup.aso.medico.nmMed');
        if (! $this->present($g, 'nmMed')) {
            $this->add('exMedOcup.aso.medico.nmMed', E::REQUIRED, 'Informe o nome do médico emitente do ASO.');
        } else {
            $this->length($nome, 'exMedOcup.aso.medico.nmMed', 2, 70);
        }

        $crm = $this->text($g, 'nrCRM', 'exMedOcup.aso.medico.nrCRM');
        $uf = $this->uf($g, 'ufCRM', 'exMedOcup.aso.medico.ufCRM');
        $this->length($crm, 'exMedOcup.aso.medico.nrCRM', 1, 10);
        if (! $exterior) {
            // Leiaute: CRM/UF dispensados apenas se o endereço do trabalhador for no exterior.
            if (! $this->present($g, 'nrCRM')) {
                $this->add('exMedOcup.aso.medico.nrCRM', E::CONDITIONAL_REQUIRED, 'Informe o CRM do médico emitente.');
            }
            if (! $this->present($g, 'ufCRM')) {
                $this->add('exMedOcup.aso.medico.ufCRM', E::CONDITIONAL_REQUIRED, 'Informe a UF do CRM do médico emitente.');
            }
        }

        return $nome ? new Medico($nome, $crm, $uf) : null;
    }

    private function respMonit(array $g): ?ResponsavelMonitoramento
    {
        $base = 'exMedOcup.respMonit';
        $cpf = $this->text($g, 'cpfResp', "$base.cpfResp");
        $cpf = $cpf === null ? null : (string) preg_replace('/[.\-\s]/', '', $cpf);
        if ($cpf !== null && ! Documents::isValidCpf($cpf)) {
            $this->add("$base.cpfResp", E::INVALID_DOCUMENT, 'CPF do médico responsável pelo PCMSO inválido.');
            $cpf = null;
        }

        $nome = $this->text($g, 'nmResp', "$base.nmResp");
        if (! $this->present($g, 'nmResp')) {
            $this->add("$base.nmResp", E::REQUIRED, 'Informe o nome do médico responsável pelo PCMSO.');
        } else {
            $this->length($nome, "$base.nmResp", 2, 70);
        }

        $crm = $this->text($g, 'nrCRM', "$base.nrCRM");
        if (! $this->present($g, 'nrCRM')) {
            $this->add("$base.nrCRM", E::REQUIRED, 'Informe o CRM do médico responsável pelo PCMSO.');
        } else {
            $this->length($crm, "$base.nrCRM", 1, 10);
        }

        $uf = $this->uf($g, 'ufCRM', "$base.ufCRM");
        if (! $this->present($g, 'ufCRM')) {
            $this->add("$base.ufCRM", E::REQUIRED, 'Informe a UF do CRM do médico responsável pelo PCMSO.');
        }

        return $nome && $crm && $uf ? new ResponsavelMonitoramento($nome, $crm, $uf, $cpf) : null;
    }

    // ---------------------------------------------------------------- utilitários

    private function group(array $input, string $key, ?string $path = null): array
    {
        $value = $input[$key] ?? null;
        if (! is_array($value)) {
            $this->add($path ?? $key, E::REQUIRED, "Grupo obrigatório ausente: $key.");

            return [];
        }

        return $value;
    }

    /** Campo informado (texto só com espaços conta como ausente). */
    private function present(array $g, string $key): bool
    {
        if (! array_key_exists($key, $g) || $g[$key] === null) {
            return false;
        }

        return ! (is_string($g[$key]) && trim($g[$key]) === '');
    }

    /**
     * Texto aparado; null quando ausente. Valor de tipo inesperado ou com caracteres
     * inválidos em XML 1.0 gera erro em $path (nunca é corrigido silenciosamente).
     */
    private function text(array $g, string $key, string $path): ?string
    {
        if (! $this->present($g, $key)) {
            return null;
        }
        $value = $g[$key];
        if (! is_string($value) && ! is_int($value)) {
            $this->add($path, E::INVALID_VALUE, 'Tipo de valor não aceito; informe texto.');

            return null;
        }
        $value = trim((string) $value);
        if (! mb_check_encoding($value, 'UTF-8') || preg_match('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', $value)) {
            $this->add($path, E::INVALID_VALUE, 'Contém caracteres não permitidos.');

            return null;
        }

        return $value;
    }

    private function length(?string $value, string $path, int $min, int $max): void
    {
        if ($value === null) {
            return;
        }
        $len = mb_strlen($value);
        if ($len < $min) {
            $this->add($path, E::TOO_SHORT, "Deve ter ao menos $min caractere(s).");
        } elseif ($len > $max) {
            $this->add($path, E::TOO_LONG, "Deve ter no máximo $max caracteres.");
        }
    }

    private function uf(array $g, string $key, string $path): ?string
    {
        $uf = $this->text($g, $key, $path);
        if ($uf === null) {
            return null;
        }
        $uf = strtoupper($uf);
        if (! in_array($uf, self::UFS, true)) {
            $this->add($path, E::INVALID_VALUE, 'UF inválida.');

            return null;
        }

        return $uf;
    }

    private function date(array $g, string $key, string $path, bool $required): ?DateTimeImmutable
    {
        if (! $this->present($g, $key)) {
            if ($required) {
                $this->add($path, E::REQUIRED, 'Informe a data (AAAA-MM-DD).');
            }

            return null;
        }
        $value = $g[$key];
        if ($value instanceof DateTimeInterface) {
            return DateTimeImmutable::createFromInterface($value)->setTime(0, 0);
        }
        $value = is_string($value) ? trim($value) : '';
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone($this->timezone));
        if (! $date || $date->format('Y-m-d') !== $value) {
            $this->add($path, E::INVALID_DATE, 'Data inválida; use o formato AAAA-MM-DD.');

            return null;
        }

        return $date;
    }

    /**
     * @template T of BackedEnum
     * @param class-string<T> $enum
     * @return T|null
     */
    private function enum(array $g, string $key, string $path, string $enum, bool $required): ?BackedEnum
    {
        if (! $this->present($g, $key)) {
            if ($required) {
                $this->add($path, E::REQUIRED, 'Campo obrigatório.');
            }

            return null;
        }
        $value = $g[$key];
        if ($value instanceof $enum) {
            return $value;
        }
        if (is_string($value) && preg_match('/^\d{1,2}$/', trim($value))) {
            $value = (int) trim($value);
        }
        $case = is_int($value) ? $enum::tryFrom($value) : null;
        if ($case === null) {
            $allowed = implode(', ', array_map(fn ($c) => $c->value, $enum::cases()));
            $this->add($path, E::INVALID_VALUE, "Valor não permitido. Valores aceitos: $allowed.");
        }

        return $case;
    }

    private function add(string $field, string $code, string $message): void
    {
        $this->errors[] = new E($field, $code, $message);
    }
}
