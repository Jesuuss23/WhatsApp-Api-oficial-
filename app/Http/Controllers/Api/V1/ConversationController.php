<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Conversation;
use App\Support\Api\ApiPresenter;
use Illuminate\Http\Request;

class ConversationController extends Controller
{
    public function index(Request $request)
    {
        $request->validate([
            'status' => ['nullable', 'string', 'max:20'],
            'contact_id' => ['nullable', 'integer'],
            'updated_since' => ['nullable', 'date'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $page = Conversation::query()->with('contact')
            ->when($request->input('status'), fn ($q, $s) => $q->where('estado', $s))
            ->when($request->input('contact_id'), fn ($q, $id) => $q->where('contact_id', $id))
            ->when($request->input('updated_since'), fn ($q, $d) => $q->where('updated_at', '>=', $d))
            ->orderByDesc('updated_at')
            ->paginate((int) $request->input('per_page', 25));

        return response()->json([
            'data' => $page->getCollection()->map(fn ($c) => ApiPresenter::conversation($c))->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    public function messages(Request $request, Conversation $conversation)
    {
        $request->validate(['before_id' => ['nullable', 'integer'], 'limit' => ['nullable', 'integer', 'min:1', 'max:200']]);

        $messages = $conversation->messages()->reorder()
            ->when($request->input('before_id'), fn ($q, $id) => $q->where('id', '<', $id))
            ->orderByDesc('id')->limit((int) $request->input('limit', 50))->get();

        return response()->json(['data' => $messages->map(fn ($m) => ApiPresenter::message($m))->values()]);
    }
}
