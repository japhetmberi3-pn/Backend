<?php

namespace App\Http\Controllers\Backoffice;

use App\Http\Controllers\Controller;
use App\Models\Backoffice\StaffAuditLog;
use App\Models\Content;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** Contenus du site (MUZAYA) : pages, FAQ et bandeau d'annonce, en brouillon ou publiés. */
class ContentController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $type = $request->validate(['type' => ['nullable', Rule::in(array_keys(Content::TYPES))]])['type'] ?? null;

        return response()->json([
            'contents' => Content::when($type, fn ($q) => $q->where('type', $type))->orderBy('type')->orderBy('position')->orderBy('title')->get(),
            'types' => Content::TYPES,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate($this->rules(null));
        $data['slug'] = $this->slug($data);
        $content = Content::create($data + ['updated_by' => $request->user()->name, 'published_at' => ($data['published'] ?? false) ? now() : null]);
        StaffAuditLog::record('content.created', $content, null, $content->only(['type', 'slug', 'published']), null, $content->title);

        return response()->json(['message' => 'Contenu enregistré.', 'content' => $content], 201);
    }

    public function update(Request $request, Content $content): JsonResponse
    {
        $data = $request->validate($this->rules($content));
        if (isset($data['published']) && $data['published'] && !$content->published) {
            $data['published_at'] = now();
        }
        $old = $content->only(['title', 'published']);
        $content->update($data + ['updated_by' => $request->user()->name]);
        StaffAuditLog::record('content.updated', $content, $old, $content->only(['title', 'published']), null, $content->title);

        return response()->json(['message' => 'Contenu mis à jour.', 'content' => $content]);
    }

    public function destroy(Content $content): JsonResponse
    {
        StaffAuditLog::record('content.deleted', $content, $content->only(['type', 'slug', 'title']), null, null, $content->title);
        $content->delete();

        return response()->json(['message' => 'Contenu supprimé.']);
    }

    private function rules(?Content $content): array
    {
        $req = $content ? 'sometimes' : 'required';

        return [
            'type' => [$req, Rule::in(array_keys(Content::TYPES))],
            'title' => [$req, 'string', 'max:200'],
            'slug' => ['sometimes', 'nullable', 'string', 'max:120', 'regex:/^[a-z0-9-]+$/', Rule::unique('contents', 'slug')->ignore($content?->id)],
            'body' => ['sometimes', 'nullable', 'string', 'max:50000'],
            'position' => ['sometimes', 'integer', 'min:0', 'max:1000'],
            'published' => ['sometimes', 'boolean'],
        ];
    }

    private function slug(array $data): string
    {
        $base = $data['slug'] ?? null ?: Str::slug(Str::limit($data['title'], 80, ''));
        $slug = $base ?: 'contenu';
        for ($i = 2; Content::where('slug', $slug)->exists(); $i++) {
            $slug = "{$base}-{$i}";
        }

        return $slug;
    }
}
