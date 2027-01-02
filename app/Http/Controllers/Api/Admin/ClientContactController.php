<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Resources\Client\ClientResource;
use App\Models\Client;
use App\Models\ClientContact;
use App\Models\Conversation;
use App\Models\User;
use App\Services\Client\ClientCandidateFinder;
use App\Services\Client\ClientContactService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Контакты клиента и подбор клиента для неизвестного чата. */
class ClientContactController extends Controller
{
    public function __construct(
        private ClientContactService $contacts,
        private ClientCandidateFinder $finder,
    ) {}

    /** Варианты клиента для чата; с параметром search — поиск по всей базе. */
    public function candidates(Request $request, Conversation $conversation): JsonResponse
    {
        $this->onlyStaff($request);
        $search = trim((string) ($request->validate(['search' => 'nullable|string|max:255'])['search'] ?? ''));

        return response()->json([
            'data' => $search === '' ? $this->finder->suggest($conversation) : $this->finder->search($search),
        ]);
    }

    public function index(Request $request, Client $client): JsonResponse
    {
        $this->onlyStaff($request);

        return response()->json(['data' => $this->contacts->listFor($client)]);
    }

    public function makePrimary(Request $request, Client $client): JsonResponse
    {
        $this->onlyStaff($request);
        $validated = $request->validate([
            'type' => ['required', Rule::in([ClientContact::PHONE, ClientContact::EMAIL, ...array_keys(ClientContact::MESSENGER_COLUMNS)])],
            // Без id — только для email: вернуть письма на адрес, с которым клиент входит на сайт.
            'contact_id' => 'nullable|integer|required_unless:type,'.ClientContact::EMAIL,
        ]);

        $this->contacts->makePrimary($client, $validated['type'], $validated['contact_id'] ?? null);

        return response()->json([
            'message' => 'Основной контакт изменён.',
            'data' => $this->contacts->listFor($client),
            'client' => new ClientResource($client->load(['profile', 'lastOrder', 'segments', 'tags'])),
        ]);
    }

    /** Маршруты админки пропускают любой токен, в том числе покупателя, а здесь данные всей базы клиентов. */
    private function onlyStaff(Request $request): void
    {
        abort_unless($request->user() instanceof User, 403, 'Доступ запрещён');
    }
}
