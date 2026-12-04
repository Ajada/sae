<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ResolvesAccountAccess;
use App\Http\Controllers\Controller;
use App\Models\DigitalCertificate;
use App\Services\Credentials\DigitalCertificateVault;
use App\Services\Credentials\Exceptions\CredentialException;
use Illuminate\Http\Request;

/**
 * Certificados A1 da conta ativa. Respostas contêm SOMENTE metadados públicos.
 * Nunca transmite nem assina (PR 3).
 */
class DigitalCertificateController extends Controller
{
    use ResolvesAccountAccess;

    private function scoped(DigitalCertificate $certificate): DigitalCertificate
    {
        abort_unless($certificate->company_id === $this->tenant(), 404);

        return $certificate;
    }

    public function index()
    {
        $items = DigitalCertificate::with('replacedBy')->where('company_id', $this->tenant())
            ->orderByRaw("CASE status WHEN 'active' THEN 0 ELSE 1 END")->orderByDesc('id')->get();

        return response()->json([
            'data' => $items->map->toPublicArray()->values(),
            'can_manage' => $this->canManageCredentials(),
        ]);
    }

    public function show(DigitalCertificate $certificate)
    {
        $certificate = $this->scoped($certificate);

        return response()->json(['certificate' => $certificate->toPublicArray(),
            'authorizations' => $certificate->authorizations()->with(['managedCompany', 'certificate'])->get()->map->toPublicArray()]);
    }

    public function store(Request $request, DigitalCertificateVault $vault)
    {
        $tenant = $this->tenant();
        $this->ensureCredentialManager();
        $data = $this->validateUpload($request);

        try {
            $certificate = $vault->store($tenant, $data['label'], $request->file('certificate_file')->get(),
                (string) $request->input('certificate_password'), auth()->id());
        } catch (CredentialException $e) {
            return response()->json($e->toArray(), $e->status);
        }

        return response()->json(['message' => 'Certificado cadastrado. A senha não será exibida novamente.',
            'certificate' => $certificate->toPublicArray()], 201);
    }

    public function replace(Request $request, DigitalCertificate $certificate, DigitalCertificateVault $vault)
    {
        $certificate = $this->scoped($certificate);
        $this->ensureCredentialManager();
        $data = $this->validateUpload($request);

        try {
            $new = $vault->replace($certificate, $data['label'], $request->file('certificate_file')->get(),
                (string) $request->input('certificate_password'), auth()->id());
        } catch (CredentialException $e) {
            return response()->json($e->toArray(), $e->status);
        }

        return response()->json(['message' => 'Certificado substituído. As autorizações ativas passaram para o novo certificado.',
            'certificate' => $new->toPublicArray(), 'replaced' => $certificate->fresh()->toPublicArray()]);
    }

    public function revoke(Request $request, DigitalCertificate $certificate, DigitalCertificateVault $vault)
    {
        $certificate = $this->scoped($certificate);
        $this->ensureCredentialManager();
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:255']]);

        try {
            $revoked = $vault->revoke($certificate, $data['reason'], auth()->id());
        } catch (CredentialException $e) {
            return response()->json($e->toArray(), $e->status);
        }

        return response()->json(['message' => 'Certificado revogado e material criptográfico descartado.', 'certificate' => $revoked->toPublicArray()]);
    }

    private function validateUpload(Request $request): array
    {
        $data = $request->validate([
            'label' => ['required', 'string', 'min:2', 'max:120'],
            'certificate_file' => ['required', 'file', 'max:'.(int) config('certificates.max_upload_kb', 64)],
            'certificate_password' => ['required', 'string', 'max:256'],
        ], [
            'certificate_file.max' => 'Arquivo grande demais para um certificado A1.',
        ]);
        $extension = strtolower((string) $request->file('certificate_file')->getClientOriginalExtension());
        if (! in_array($extension, ['pfx', 'p12'], true)) {
            abort(response()->json(['message' => 'Envie um arquivo .pfx ou .p12.', 'code' => 'invalid_extension',
                'errors' => ['certificate_file' => ['Envie um arquivo .pfx ou .p12.']]], 422));
        }

        return $data;
    }
}
