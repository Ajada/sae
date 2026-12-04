<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Aso;
use App\Models\EmploymentLink;
use App\Models\EsocialEvent;
use App\Models\ManagedCompany;
use App\Services\ActivityLogger;
use App\Services\Esocial\EsocialPermissions;
use App\Services\Esocial\OperationContext;
use App\Services\Esocial\Transmission\TransmissionPreflight;
use App\Services\Esocial\Transmission\OperationOrigin;
use App\Services\Esocial\Signature\S2220SigningException;
use App\Services\Esocial\Transmission\EsocialReconciliationService;
use App\Services\Esocial\Transmission\EventContentIntegrity;
use App\Services\Esocial\Transmission\S2220EventPreparer;
use App\Services\Esocial\Transmission\S2220ProcessingQueryService;
use App\Services\Esocial\Transmission\S2220TransmissionService;
use App\Services\Esocial\Transmission\SimulatedQueryTransport;
use App\Services\Esocial\Transmission\SimulatedTransport;
use App\Services\Esocial\Transmission\TransmissionRefusedException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Acompanhamento do evento S-2220 de um ASO: preparação (assinatura guardada cifrada), substituição auditada
 * de preparação não enviada, SIMULAÇÃO de envio e SIMULAÇÃO de consulta. Não existe endpoint de transmissão
 * nem de consulta real; nenhuma resposta contém o XML.
 */
class EsocialEventController extends Controller
{
    public function __construct(
        private readonly EsocialPermissions $permissions,
        private readonly EventContentIntegrity $integrity,
        private readonly EsocialReconciliationService $reconciliation,
    ) {
    }

    private function tenant(): int
    {
        $id = (int) app('company.id');
        abort_unless($id > 0 && DB::table('company_user')->where('company_id', $id)->where('user_id', auth()->id())->exists(), 403);

        return $id;
    }

    private function scope(ManagedCompany $company, EmploymentLink $link, Aso $aso, ?EsocialEvent $event = null): void
    {
        $tenant = $this->tenant();
        abort_unless($company->company_id === $tenant && $link->company_id === $tenant && $link->managed_company_id === $company->id
            && $aso->company_id === $tenant && $aso->managed_company_id === $company->id && $aso->employment_link_id === $link->id, 404);
        if ($event) {
            abort_unless($event->company_id === $tenant && $event->aso_id === $aso->id, 404);
        }
    }

    private function ensure(string $ability, Aso $aso): void
    {
        abort_unless($this->permissions->allows(auth()->id(), $aso->company_id, $ability), 403, 'Sem permissão para esta ação no eSocial.');
    }

    private function payload(Aso $aso): array
    {
        $events = EsocialEvent::with(['attempts', 'queries', 'certificate', 'supersededBy'])->where('company_id', $aso->company_id)
            ->where('aso_id', $aso->id)->orderByDesc('id')->get();

        return [
            'events' => $events->map(function (EsocialEvent $e) {
                $data = $e->toPublicArray();
                if (! in_array($e->status, [EsocialEvent::SUPERSEDED, EsocialEvent::INVALIDATED], true)) {
                    $data['integrity'] = $this->integrity->check($e);
                    $data['reconciliation'] = $this->reconciliation->assess($e);
                }

                return $data;
            })->values(),
            'transmission' => [
                'real_transmission_available' => false, // nenhuma tela transmite
                'real_query_available' => false,        // nenhuma tela consulta o eSocial
                'release_locked' => ! TransmissionPreflight::REAL_TRANSMISSION_RELEASED,
                'enabled' => (bool) config('esocial.transmission.enabled'),
                'restricted_enabled' => (bool) config('esocial.transmission.restricted_enabled'),
                'production_blocked' => true,
                'environment' => (int) config('esocial.environment'),
            ],
            'permissions' => $this->permissions->forUser(auth()->id(), $aso->company_id),
            'simulation_scenarios' => SimulatedTransport::SCENARIOS,
            'query_simulation_scenarios' => SimulatedQueryTransport::SCENARIOS,
            'integrity_sections' => EventContentIntegrity::SECTION_LABELS,
            'origin_labels' => OperationOrigin::LABELS,
        ];
    }

    public function index(ManagedCompany $managedCompany, EmploymentLink $employmentLink, Aso $aso)
    {
        $this->scope($managedCompany, $employmentLink, $aso);

        return response()->json($this->payload($aso));
    }

    public function prepare(ManagedCompany $managedCompany, EmploymentLink $employmentLink, Aso $aso, S2220EventPreparer $preparer)
    {
        $this->scope($managedCompany, $employmentLink, $aso);
        $this->ensure(EsocialPermissions::PREPARE, $aso);
        try {
            $result = $preparer->prepare($aso->fresh(), auth()->id());
        } catch (S2220SigningException $e) {
            return response()->json(['message' => $e->getMessage(), 'code' => $e->errorCode, 'details' => $e->context] + $this->payload($aso), 422);
        }

        return response()->json([
            'message' => $result['created'] ? 'Evento preparado (assinado e guardado cifrado). Nada foi enviado ao eSocial.'
                : 'Já existe um evento preparado para este ASO; o mesmo evento foi mantido.',
            'created' => $result['created'],
        ] + $this->payload($aso), $result['created'] ? 201 : 200);
    }

    /** Substituição explícita e auditada de preparação NÃO enviada cujos dados mudaram. */
    public function replace(Request $request, ManagedCompany $managedCompany, EmploymentLink $employmentLink, Aso $aso, EsocialEvent $event,
        S2220EventPreparer $preparer)
    {
        $this->scope($managedCompany, $employmentLink, $aso, $event);
        $this->ensure(EsocialPermissions::PREPARE, $aso);
        $request->validate(['confirm' => ['required', 'accepted']]);
        try {
            $result = $preparer->replace($event, auth()->id());
        } catch (TransmissionRefusedException $e) {
            return response()->json(['message' => $e->getMessage(), 'code' => $e->errorCode] + $this->payload($aso), 409);
        } catch (S2220SigningException $e) {
            return response()->json(['message' => $e->getMessage(), 'code' => $e->errorCode, 'details' => $e->context] + $this->payload($aso), 422);
        }

        return response()->json(['message' => 'Preparação substituída: o evento anterior foi preservado no histórico e um novo evento foi preparado. Nada foi enviado ao eSocial.',
            'replaced' => $result['replaced']->uuid] + $this->payload($aso), 201);
    }

    public function simulate(Request $request, ManagedCompany $managedCompany, EmploymentLink $employmentLink, Aso $aso, EsocialEvent $event,
        S2220TransmissionService $service)
    {
        $this->scope($managedCompany, $employmentLink, $aso, $event);
        $data = $request->validate(['scenario' => ['required', Rule::in(array_keys(SimulatedTransport::SCENARIOS))]]);
        abort_if(in_array($event->status, [EsocialEvent::SUPERSEDED, EsocialEvent::INVALIDATED], true), 409, 'Preparação substituída ou invalidada: simule com o evento atual.');
        $attempt = $service->simulate($event, $data['scenario'], auth()->id());

        return response()->json(['message' => $attempt->outcome === 'stale_content'
                ? 'Simulação interrompida: os dados do ASO mudaram depois da preparação. Nada seria enviado.'
                : 'Simulação concluída. Nada foi enviado ao eSocial e a situação do evento não mudou.',
            'attempt' => $attempt->toPublicArray()] + $this->payload($aso));
    }

    /** Conferência pré-envio (somente leitura; sem rede). */
    public function transmissionCheck(ManagedCompany $managedCompany, EmploymentLink $employmentLink, Aso $aso, EsocialEvent $event,
        TransmissionPreflight $preflight)
    {
        $this->scope($managedCompany, $employmentLink, $aso, $event);

        return response()->json($preflight->evaluate($event, OperationContext::user((int) auth()->id())));
    }

    /**
     * Ação EXPLÍCITA de envio (PR 7). Confere tudo e, nesta versão, sempre termina BLOQUEADA antes da rede:
     * não chama o serviço de transmissão. Liberar exige autorização e alteração de código revisada.
     */
    public function transmit(Request $request, ManagedCompany $managedCompany, EmploymentLink $employmentLink, Aso $aso, EsocialEvent $event,
        TransmissionPreflight $preflight, ActivityLogger $logger)
    {
        $this->scope($managedCompany, $employmentLink, $aso, $event);
        $request->validate(['confirm' => ['required', 'accepted']]);
        $context = OperationContext::user((int) auth()->id());
        $result = $preflight->evaluate($event, $context);
        $failed = array_values(array_filter($result['checks'], fn ($c) => ! $c['ok']));
        $code = match (true) {
            ! $this->permissions->allowsContext($context, $aso->company_id, EsocialPermissions::TRANSMIT) => 'not_permitted',
            count($failed) === 1 && $failed[0]['code'] === 'release' => 'release_locked',
            default => 'preflight_failed',
        };
        $logger->log('esocial_event.transmit_refused', $event, newValues: ['event' => $event->uuid, 'code' => $code,
            'failed_checks' => array_column($failed, 'code')], companyId: $event->company_id, userId: auth()->id());

        $status = $code === 'not_permitted' ? 403 : ($code === 'release_locked' ? 423 : 409);

        return response()->json(['message' => match ($code) {
            'not_permitted' => 'Sem permissão de transmissão. Nada foi enviado ao eSocial.',
            'release_locked' => 'Transmissão real indisponível nesta versão. Nada foi enviado ao eSocial.',
            default => 'O evento não passou na conferência pré-envio. Nada foi enviado ao eSocial.',
        }, 'code' => $code, 'sent' => false] + $result, $status);
    }

    /** Consulta SIMULADA do processamento (nunca consulta o eSocial; não altera o evento). */
    public function simulateQuery(Request $request, ManagedCompany $managedCompany, EmploymentLink $employmentLink, Aso $aso, EsocialEvent $event,
        S2220ProcessingQueryService $service)
    {
        $this->scope($managedCompany, $employmentLink, $aso, $event);
        $data = $request->validate(['scenario' => ['required', Rule::in(array_keys(SimulatedQueryTransport::SCENARIOS))]]);
        abort_if(in_array($event->status, [EsocialEvent::SUPERSEDED, EsocialEvent::INVALIDATED], true), 409, 'Preparação substituída ou invalidada: simule com o evento atual.');
        $query = $service->simulate($event, $data['scenario'], auth()->id());

        return response()->json(['message' => 'Consulta simulada concluída. Nenhuma consulta foi feita ao eSocial e a situação do evento não mudou.',
            'query' => $query->toPublicArray()] + $this->payload($aso));
    }
}
