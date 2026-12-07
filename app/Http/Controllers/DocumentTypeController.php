<?php

namespace App\Http\Controllers;

use App\Models\DocumentType;
use App\Support\Abbreviation;
use Illuminate\Http\Request;

class DocumentTypeController extends Controller
{
    /** Document Types is now a tab on the Settings page; the old URL still lands there. */
    public function index()
    {
        return redirect()->route('settings.index', ['tab' => 'types']);
    }

    public function store(Request $request)
    {
        abort_if(! auth()->user()->hasRole('admin'), 403);

        $request->validate($this->rules());

        DocumentType::create($this->payload($request));

        return back();
    }

    public function update(Request $request, DocumentType $documentType)
    {
        abort_if(! auth()->user()->hasRole('admin'), 403);

        $request->validate($this->rules($documentType));

        $documentType->update($this->payload($request));

        return back();
    }

    public function destroy(DocumentType $documentType)
    {
        abort_if(! auth()->user()->hasRole('admin'), 403);
        $documentType->delete();

        return back();
    }

    private function rules(?DocumentType $type = null): array
    {
        return [
            'name'           => 'required|string|max:100|unique:document_types,name' . ($type ? ',' . $type->id : ''),
            'code'           => ['nullable', 'string', 'max:20', 'regex:/^[A-Za-z0-9-]+$/'],
            'folder_id'      => 'nullable|exists:folders,id',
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
