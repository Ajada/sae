<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Aso;
use App\Models\EmploymentLink;
use App\Models\ManagedCompany;
use App\Services\AsoCancellationRefused;
use App\Services\AsoCancellationService;
use App\Services\Esocial\EsocialPermissions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Cancelamento LÓGICO de ASO e histórico de cancelamentos (PR 7). Sem exclusão física. */
class AsoCancellationController extends Controller
{
    private function tenant(): int
    {
        $id = (int) app('company.id');
        abort_unless($id > 0 && DB::table('company_user')->where('company_id', $id)->where('user_id', auth()->id())->exists(), 403);

        return $id;
    }

    private function scope(ManagedCompany $company, EmploymentLink $link, ?Aso $aso = null): int
    {
        $tenant = $this->tenant();
        abort_unless($company->company_id === $tenant && $link->company_id === $tenant && $link->managed_company_id === $company->id, 404);
        if ($aso) {
            abort_unless($aso->company_id === $tenant && $aso->managed_company_id === $company->id && $aso->employment_link_id === $link->id, 404);
        }

        return $tenant;
    }

    public function cancel(Request $request, ManagedCompany $managedCompany, EmploymentLink $employmentLink, Aso $aso,
        AsoCancellationService $service, EsocialPermissions $permissions)
    {
        $tenant = $this->scope($managedCompany, $employmentLink, $aso);
        abort_unless($permissions->allows(auth()->id(), $tenant, EsocialPermissions::CANCEL_ASO), 403, 'Sem permissão para cancelar ASOs.');
        $data = $request->validate([
            'reason' => ['required', 'string', 'min:'.AsoCancellationService::REASON_MIN, 'max:500'],
            'acknowledge_portal_declaration' => ['sometimes', 'boolean'],
        ]);
        try {
            $result = $service->cancel($aso, (int) auth()->id(), $data['reason'], (bool) ($data['acknowledge_portal_declaration'] ?? false));
        } catch (AsoCancellationRefused $e) {
            return response()->json(['message' => $e->getMessage(), 'code' => $e->errorCode], 409);
        }

        return response()->json([
            'message' => $result['already'] ? 'Este ASO já estava cancelado.' : 'ASO cancelado. O registro foi preservado no histórico de cancelamentos.',
            'already_cancelled' => $result['already'],
            'invalidated_events' => $result['invalidated'],
            'aso' => ['uuid' => $result['aso']->uuid, 'cancelled_at' => $result['aso']->cancelled_at?->toIso8601String()],
        ]);
    }

    public function index(ManagedCompany $managedCompany, EmploymentLink $employmentLink, EsocialPermissions $permissions)
    {
        $tenant = $this->scope($managedCompany, $employmentLink);
        // PR 8: a justificativa (texto livre, pode conter dado clínico) só é exibida a quem pode cancelar ASOs.
        $canSeeReason = $permissions->allows(auth()->id(), $tenant, EsocialPermissions::CANCEL_ASO);
        $rows = Aso::onlyTrashed()->with('cancelledBy:id,name')->where('company_id', $tenant)
            ->where('employment_link_id', $employmentLink->id)->orderByDesc('cancelled_at')->limit(200)->get();

        return response()->json(['reason_visible' => $canSeeReason, 'data' => $rows->map(fn (Aso $a) => [
            'uuid' => $a->uuid,
            'exam_type' => $a->exam_type,
            'performed_at' => $a->performed_at?->toDateString(),
            'cancelled_at' => $a->cancelled_at?->toIso8601String(),
            'cancelled_by' => $a->cancelledBy?->name,
            'reason' => $canSeeReason ? $a->cancellation_reason : null,
            'previous_next_due_at' => $a->cancellation_snapshot['previous']['next_due_at'] ?? null,
            'portal_declaration_acknowledged' => (bool) ($a->cancellation_snapshot['portal_declaration_acknowledged'] ?? false),
            'events' => array_map(fn ($e) => ['event_id' => $e['event_id'], 'status_before' => $e['status_before'], 'status_after' => $e['status_after']],
                $a->cancellation_snapshot['events'] ?? []),
        ])->values()]);
    }
}
