<?php

namespace App\Http\Controllers;

use App\Models\DocumentType;
use App\Support\Abbreviation;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class DocumentTypeController extends Controller
{
    /** Document Types is now a tab on the Settings page; the old URL still lands there. */
    public function index()
    {
        return redirect()->route('settings.index', ['tab' => 'types']);
    }

    public function store(Request $request)
    {
        abort_unless(auth()->user()->isAdmin(), 403);

        $this->forceOwnOffice($request);
        $request->validate($this->rules($request));

        DocumentType::create($this->payload($request));

        return back();
    }

    public function update(Request $request, DocumentType $documentType)
    {
        $this->authorizeType($documentType);

        $this->forceOwnOffice($request);
        $request->validate($this->rules($request, $documentType));

        $documentType->update($this->payload($request));

        return back();
    }

    public function destroy(DocumentType $documentType)
    {
        $this->authorizeType($documentType);
        $documentType->delete();

        return back();
    }

    /** A Super Admin may change any type; an Office Admin only their own office's. */
    private function authorizeType(DocumentType $type): void
    {
        abort_unless(auth()->user()->canAdministerOffice($type->folder_id), 403);
    }

    /** An Office Admin's types always belong to their own office, whatever the form sent. */
    private function forceOwnOffice(Request $request): void
    {
        $user = auth()->user();

        if (! $user->isSuperAdmin()) {
            $request->merge(['folder_id' => $user->folder_id]);
        }
    }

    private function rules(Request $request, ?DocumentType $type = null): array
    {
        return [
            // Each office keeps its own list, so two offices may both have a "Memo".
            'name'           => [
                'required', 'string', 'max:100',
                Rule::unique('document_types', 'name')
                    ->where(fn ($q) => $request->folder_id ? $q->where('folder_id', $request->folder_id) : $q->whereNull('folder_id'))
                    ->ignore($type?->id),
            ],
            'code'           => ['nullable', 'string', 'max:20', 'regex:/^[A-Za-z0-9-]+$/'],
            'folder_id'      => auth()->user()->isSuperAdmin() ? 'nullable|exists:folders,id' : 'required|exists:folders,id',
            'allow_override' => 'boolean',
        ];
    }

    /** A blank code is made from the name (Memo → MEMO), so {TYPE} always has a value. */
    private function payload(Request $request): array
    {
        return [
            'name'           => $request->name,
            'code'           => Abbreviation::clean($request->code) ?? Abbreviation::from($request->name),
            'folder_id'      => $request->folder_id ?: null,
            'allow_override' => $request->boolean('allow_override'),
        ];
    }
}
