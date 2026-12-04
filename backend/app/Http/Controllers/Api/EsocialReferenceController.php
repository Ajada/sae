<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\EsocialProcedure;
use App\Models\EsocialWorkerCategory;
use Illuminate\Http\Request;

/** Consulta às tabelas oficiais do eSocial (dados públicos, globais e somente leitura). */
class EsocialReferenceController extends Controller
{
    /** Tabela 27 — busca por código ou descrição (máx. 30 resultados) ou por lista de códigos. */
    public function procedures(Request $request)
    {
        $data = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'codes' => ['nullable', 'array', 'max:99'],
            'codes.*' => ['string', 'regex:/^\d{4}$/'],
        ]);
        $search = trim((string) ($data['search'] ?? ''));

        $items = EsocialProcedure::query()
            ->when(! empty($data['codes']), fn ($q) => $q->whereIn('code', $data['codes']))
            ->when($search !== '', fn ($q) => $q->where(fn ($s) => $s->where('code', 'like', $search.'%')
                ->orWhere('description', 'like', '%'.$search.'%')))
            ->orderBy('code')
            ->limit(empty($data['codes']) ? 30 : 99)
            ->get(['code', 'description']);

        return response()->json(['data' => $items, 'source_version' => EsocialProcedure::query()->value('source_version')]);
    }

    /** Tabela 01 — categorias de trabalhadores. */
    public function workerCategories()
    {
        return response()->json(['data' => EsocialWorkerCategory::query()->orderBy('code')
            ->get(['code', 'group_name', 'description', 'valid_from', 'valid_until'])]);
    }
}
