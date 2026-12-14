<?php

namespace App\Http\Controllers;

use App\Models\Document;
use App\Models\DocumentCode;
use App\Models\DocumentFormField;
use App\Models\DocumentType;
use App\Models\Folder;
use App\Models\SystemSetting;
use App\Models\User;
use Spatie\Permission\Models\Role;
use App\Notifications\DocumentUploadedNotification;
use App\Services\DocumentCodeGenerator;
use App\Support\DocumentNumberLookup;
use App\Support\DocumentSchema;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;


class DocumentController extends Controller
{
    public function __construct(private DocumentCodeGenerator $codes)
    {
    }

    public function index(Request $request)
    {
        $user       = auth()->user();
        $visible    = $user->visibleDocumentTypeIds();
        $manageable = $user->manageableDocumentTypeIds();

        // Folder grants decide what a non-admin sees: documents in classes their
        // role can read, plus anything they added themselves.
        $documents = Document::with(['documentType', 'folder', 'owner', 'codes'])
            ->when($visible !== null, fn ($q) => $q->where(fn ($q2) => $q2
                ->whereIn('document_type_id', $visible)
                ->orWhere('owner_id', $user->id)))
            ->when($request->label,      fn ($q) => $q->where('name', 'like', "%{$request->label}%"))
            ->when($request->type,       fn ($q) => $q->whereHas('documentType', fn ($q2) => $q2->where('name', $request->type)))
            ->when($request->department, fn ($q) => $q->whereHas('folder', fn ($q2) => $q2->where('name', 'like', "%{$request->department}%")))
            ->latest()
            ->get()
            ->map(fn ($d) => [
                'id'                => $d->id,
                'label'             => $d->name,
                'type'              => $d->documentType->name,
                'document_type_id'  => $d->document_type_id,
                'folder_id'         => $d->folder_id,
                'department'        => $d->folder?->name ?? '—',
                'documentDate'      => SystemSetting::formatDate($d->created_at),
                'createdAt'         => SystemSetting::formatDateTime($d->created_at, ' · '),
                'owner'             => $d->owner->name,
                'codes'             => $d->codes->map->toDisplayArray()->all(),
                'fileUrl'           => $d->file_path ? url('storage/' . $d->file_path) : null,
                'link_document_url' => $d->link_document_url,
                'allowed_users'     => $d->allowed_users ? json_decode($d->allowed_users, true) : [],
                'allowed_roles'     => $d->allowed_roles ? json_decode($d->allowed_roles, true) : [],
                'custom_fields'     => $d->custom_fields ?? [],
                'scanCount'         => $d->scan_count,
                'canManage'         => $manageable === null || in_array($d->document_type_id, $manageable, true),
            ]);

        // Non-admins only get the classes their folders grant; can_manage tells
        // the form which of those they may actually file into.
        $documentTypes = DocumentType::orderBy('name')
            ->when($visible !== null, fn ($q) => $q->whereKey($visible))
            ->get()
            ->map(fn ($t) => [
                'id'             => $t->id,
                'name'           => $t->name,
                'folder_id'      => $t->folder_id,
                'allow_override' => $t->allow_override,
                'can_manage'     => $manageable === null || in_array($t->id, $manageable, true),
            ]);

        // Office is the folder itself, offered under the same grants.
        $folderIds = $user->isSuperAdmin() ? null : $user->folderIds();
        $folders   = Folder::orderBy('name')
            ->when($folderIds !== null, fn ($q) => $q->whereKey($folderIds))
            ->get()
            ->map(fn ($f) => [
                'id'         => $f->id,
                'name'       => $f->name,
                'can_manage' => $user->canManageFolder($f->id),
            ]);

        return Inertia::render('Documents/Index', [
            'documents'     => $documents,
            'documentTypes' => $documentTypes,
            'folders'       => $folders,
            'users'         => User::orderBy('name')->get(),
            'roles'         => Role::orderBy('name')->get(),
            'formFields'    => DocumentFormField::active()->ordered()->get()
                                   ->map->toFormArray()->values(),
            'filters'       => $request->only(['label', 'type', 'department']),
            // The New Document form starts on the office of the signed-in account.
            'userOfficeId'  => $user->folder_id,
            'openDocId'     => $request->integer('open') ?: null,
        ]);
    }

    public function search(Request $request)
    {
        $q = DocumentCode::normaliseScanInput($request->get('q', ''));
        if (strlen($q) < 2) return response()->json([]);

        $user    = auth()->user();
        $visible = $user->visibleDocumentTypeIds();

        $docs = Document::with(['documentType', 'owner', 'codes'])
            ->when($visible !== null, fn ($query) => $query->where(fn ($q2) => $q2
                ->whereIn('document_type_id', $visible)
                ->orWhere('owner_id', $user->id)))
            ->where(function ($query) use ($q) {
                $query->where('name', 'like', "%{$q}%")
                      ->orWhereHas('codes', fn ($c) => $c
                          ->where('code_id', 'like', "%{$q}%")
                          ->orWhere('code_value', 'like', "%{$q}%"));
            })
            ->latest()
            ->limit(8)
            ->get()
            ->map(fn ($d) => [
                'id'    => $d->id,
                'name'  => $d->name,
                'codes' => $d->codes->map->toDisplayArray()->all(),
            ]);

        return response()->json($docs);
    }

    public function store(Request $request)
    {
        $fields = DocumentSchema::fields();

        // Tracking code is never part of the customisable schema — it is always
        // required, and a document may carry a QR code, a barcode, or both.
        $request->validate(
            DocumentSchema::rules($fields) + [
                'code_types'   => 'required|array|min:1',
                'code_types.*' => 'in:QR,Barcode',
                // Sent only when the person typed over the generated number.
                'code_number'  => ['nullable', 'string', 'max:100', 'regex:/^[A-Za-z0-9][A-Za-z0-9\-_\/.]*$/'],
            ],
            [
                'code_types.required' => 'Pick at least one tracking code.',
                'code_types.min'      => 'Pick at least one tracking code.',
                'code_number.regex'   => 'Use letters, numbers and - _ / . only, with no spaces.',
            ],
            DocumentSchema::attributes($fields) + ['code_number' => 'document number'],
        );

        $this->ensureCanFileInto($request->input('document_type_id'), $request->input('department'));

        $number = $this->overrideNumber($request);

        $document = Document::create(DocumentSchema::payload($fields, $request->all()) + [
            'file_path'        => null,
            'owner_id'         => auth()->id(),
            'storage_location' => null,
        ]);

        $this->codes->issue($document, $request->input('code_types', []), number: $number);

        auth()->user()->notify(new DocumentUploadedNotification($document));

        return redirect()->route('documents.index');
    }

    /**
     * The number the New Document form shows before saving: what the chosen
     * office and type would be issued next, and whether that type lets the
     * person type over it. Nothing is used up until the document is saved.
     */
    public function nextNumber(Request $request)
    {
        $request->validate([
            'document_type_id' => 'nullable|integer',
            'office'           => 'nullable|integer',
        ]);

        $type   = $request->filled('document_type_id') ? DocumentType::with('folder')->find($request->document_type_id) : null;
        $office = $request->filled('office') ? Folder::find($request->office) : null;

        // Only offices and types this user may see; an Office Admin never
        // learns how far another office's count has run.
        $user = auth()->user();
        abort_if($type && ($ids = $user->visibleDocumentTypeIds()) !== null && ! in_array($type->id, $ids, true), 403);
        abort_if($office && ! $user->isSuperAdmin() && ! in_array($office->id, $user->folderIds(), true), 403);

        return response()->json([
            'number'         => $this->codes->preview($office ?? $type?->folder, $type),
            'allow_override' => (bool) $type?->allow_override,
        ]);
    }

    /**
     * The live check behind the Document Number box, as the person types over
     * the generated number: is it in the numbering format, do its office and
     * type codes exist, and is it still free. Saving checks the same again.
     */
    public function checkNumber(Request $request, DocumentNumberLookup $lookup)
    {
        $request->validate(['number' => 'nullable|string|max:100']);

        $number  = trim((string) $request->input('number', ''));
        $problem = $number === '' ? null : ($lookup->problem($number) ?? (
            DocumentCodeGenerator::isTaken($number) ? 'That document number is already used by another document.' : null
        ));

        return response()->json(['valid' => $problem === null, 'message' => $problem]);
    }

    /**
     * A document number typed over the generated one. Only document types set
     * to "Override" accept one; it must follow the numbering format with an
     * office and type code that exist, and must not already be on a document.
     */
    private function overrideNumber(Request $request): ?string
    {
        $number = trim((string) $request->input('code_number', ''));

        if ($number === '') {
            return null;
        }

        if (! DocumentType::find($request->input('document_type_id'))?->allow_override) {
            throw ValidationException::withMessages([
                'code_number' => 'This document type keeps its generated number; it cannot be changed.',
            ]);
        }

        if ($problem = app(DocumentNumberLookup::class)->problem($number)) {
            throw ValidationException::withMessages(['code_number' => $problem]);
        }

        if (DocumentCodeGenerator::isTaken($number)) {
            throw ValidationException::withMessages([
                'code_number' => 'That document number is already used by another document.',
            ]);
        }

        return $number;
    }

    public function update(Request $request, Document $document)
    {
        $this->authorizeManage($document);

        $fields = DocumentSchema::fields();

        $request->validate(DocumentSchema::rules($fields), [], DocumentSchema::attributes($fields));

        // Moving a document into another class or office needs manage rights there too.
        if ($request->filled('document_type_id') || $request->filled('department')) {
            $this->ensureCanFileInto($request->input('document_type_id'), $request->input('department'));
        }

        $document->update(DocumentSchema::payload($fields, $request->all(), $document));

        return redirect()->route('documents.index');
    }

    /**
     * The page a scanned QR opens. It counts the scan and shows the code with
     * the document's details — the same rows as the printed label, additional
     * information included. It never forwards anywhere: the document's URL and
     * attached file are offered as links, and signed-in staff get a button
     * into the DMS record.
     */
    public function resolve(string $code)
    {
        $code = DocumentCode::normaliseScanInput($code);

        $match = DocumentCode::with('document.documentType', 'document.folder', 'document.owner')
            ->where('code_value', $code)
            ->orWhere('code_id', $code)
            ->firstOrFail();

        $document = $match->document;
        $document->increment('scan_count');

        return response()->view('documents.scan', [
            'document'    => $document,
            'code'        => $match,
            'extraRows'   => DocumentSchema::displayRows($document),
            'documentUrl' => $document->link_document_url
                ? $this->absoluteUrl($document->link_document_url)
                : null,
            'fileUrl'     => $document->file_path ? url('storage/' . $document->file_path) : null,
            'dmsUrl'      => auth()->check() ? route('documents.index', ['open' => $document->id]) : null,
        ]);
    }

    /**
     * The document URL is stored as free text, so a value saved as
     * "records.gov.ph/file.pdf" would otherwise link back into this site.
     */
    private function absoluteUrl(string $url): string
    {
        return preg_match('~^[a-z][a-z0-9+.-]*://~i', $url) ? $url : 'https://' . ltrim($url, '/');
    }

    public function recordScan(Document $document)
    {
        $document->increment('scan_count');

        return redirect()->route('documents.index', ['open' => $document->id]);
    }

    public function destroy(Document $document)
    {
        $this->authorizeManage($document);

        $files = array_filter([$document->file_path, ...$document->codeImagePaths()]);
        if ($files) Storage::disk('public')->delete($files);
        $document->delete();

        return redirect()->route('documents.index');
    }

    /** Only roles with "manage" on the class's folder may edit or delete a document. */
    private function authorizeManage(Document $document): void
    {
        abort_unless(
            auth()->user()->canManageDocumentType($document->document_type_id),
            403,
            'Your role does not have manage access to the folder of this document.',
        );
    }

    /**
     * Rejects a document class or office (folder) the user's role may not
     * add documents to, and an office that is not the class's own.
     */
    private function ensureCanFileInto(int|string|null $typeId, int|string|null $folderId = null): void
    {
        $user = auth()->user();

        if ($typeId && ! $user->canManageDocumentType($typeId)) {
            throw ValidationException::withMessages([
                'document_type_id' => 'Your role does not have access to add documents to this class.',
            ]);
        }

        if ($folderId && ! $user->canManageFolder($folderId)) {
            throw ValidationException::withMessages([
                'department' => 'Your role does not have access to add documents to this office.',
            ]);
        }

        if ($typeId && $folderId) {
            $typeFolder = DocumentType::find($typeId)?->folder_id;
            if ($typeFolder && (int) $typeFolder !== (int) $folderId) {
                throw ValidationException::withMessages([
                    'department' => 'This document type belongs to a different office.',
                ]);
            }
        }
    }
}
