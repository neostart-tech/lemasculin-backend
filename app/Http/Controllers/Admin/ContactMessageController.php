<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Message;
use App\Support\Api;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Messages des visiteurs : réservé au gérant (données personnelles). */
class ContactMessageController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $q = Message::query()->orderByDesc('created_at')->orderByDesc('id');
        if (in_array($request->query('status'), ['new', 'read', 'answered'], true)) {
            $q->where('status', $request->query('status'));
        }
        if (in_array($request->query('kind'), ['contact', 'newsletter'], true)) {
            $q->where('kind', $request->query('kind'));
        }
        if ($term = trim((string) $request->query('q', ''))) {
            $like = Api::like($term);
            $q->where(fn ($w) => $w->where('name', 'like', $like)->orWhere('email', 'like', $like)->orWhere('subject', 'like', $like)->orWhere('message', 'like', $like));
        }

        return response()->json(Api::paginate($q, $request, fn ($m) => self::present($m), [], 20, 100));
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $message = Message::findOrFail($id);
        $data = $request->validate(['status' => ['required', Rule::in(['new', 'read', 'answered'])]], ['status.in' => 'Le statut doit être « new », « read » ou « answered ».']);
        $message->update(['status' => $data['status']]);

        return response()->json(self::present($message));
    }

    public function destroy(int $id): JsonResponse
    {
        Message::findOrFail($id)->delete();

        return response()->json(null, 204);
    }

    private static function present(Message $m): array
    {
        return [
            'id' => $m->id, 'kind' => $m->kind, 'name' => $m->name, 'email' => $m->email, 'phone' => $m->phone,
            'subject' => $m->subject, 'message' => $m->message ?? '', 'status' => $m->status,
            'account_id' => $m->account_id ? (int) $m->account_id : null, 'created_at' => Api::iso($m->created_at),
        ];
    }
}
