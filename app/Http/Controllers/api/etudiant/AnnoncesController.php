<?php

namespace App\Http\Controllers\api\etudiant;

use App\Http\Controllers\Controller;
use App\Services\EtudiantAnnonces;
use Illuminate\Http\Request;

class AnnoncesController extends Controller
{
    public function __construct(private EtudiantAnnonces $service) {}

    public function index(Request $request)
    {
        $request->validate([
            'page' => 'sometimes|integer|min:1',
            'priorite' => 'sometimes|in:normale,haute,urgente',
            'search' => 'nullable|string|max:100',
            'annonce' => 'nullable|string|max:150',
        ]);
        $data = $this->service->props($request->user(), $request, true);
        $data['urls']['page'] = route('api.student.annonces.index');
        return response()->json(['success' => true, 'data' => $data])->header('Cache-Control', 'private, no-store');
    }

    public function lecture(Request $request, string $annonce)
    {
        $this->service->marquerLue($request->user(), $annonce);
        return response()->json(['success' => true, 'data' => ['lue' => true]]);
    }

    public function jaime(Request $request, string $annonce)
    {
        $aime = $this->service->basculerJaime($request->user(), $annonce);
        return response()->json(['success' => true, 'data' => compact('aime')]);
    }

    public function piece(Request $request, string $annonce, int $index)
    {
        return $this->service->pieceJointe($request->user(), $annonce, $index);
    }
}
