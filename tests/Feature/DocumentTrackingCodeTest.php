<?php

use App\Models\Document;
use App\Models\DocumentType;
use App\Models\Folder;
use App\Models\NumberingCounter;
use App\Models\SystemSetting;
use App\Models\User;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    Storage::fake('public');

    // Filing into a class needs a folder grant; admins may file anywhere.
    $this->user = User::factory()->create();
    $this->user->assignRole(Role::findOrCreate('super_admin'));
    $this->type = DocumentType::create(['name' => 'Contract']);
});

it('numbers documents from the Document Numbering format', function () {
    SystemSetting::set('numbering_format', 'OMB-{YYYY}-{NNN}');
    $year = now(SystemSetting::timezone())->format('Y');
    NumberingCounter::create(['prefix' => "OMB-{$year}-{NNN}", 'last_number' => 41]);

    $this->actingAs($this->user)->post('/documents', [
        'label'            => 'Service Agreement',
        'document_type_id' => $this->type->id,
        'code_types'       => ['QR', 'Barcode'],
    ]);

    $expected = "OMB-{$year}-042";
    $codes    = Document::firstOrFail()->codes;

    expect($codes[0]->code_id)->toBe('#QR-' . $expected)
        ->and($codes[0]->code_value)->toBe($expected)
        ->and($codes[1]->code_id)->toBe('#BC-' . $expected)
        ->and($codes[1]->code_value)->toBe($expected)
        ->and(NumberingCounter::where('prefix', "OMB-{$year}-{NNN}")->value('last_number'))->toBe(42);
});

it('skips numbers already issued after the counter is reset', function () {
    SystemSetting::set('numbering_format', 'DOC-{NNNN}');

    $this->actingAs($this->user)->post('/documents', ['label' => 'First', 'document_type_id' => $this->type->id, 'code_types' => ['QR']]);
    $this->actingAs($this->user)->post('/settings/numbering/reset');
    $this->actingAs($this->user)->post('/documents', ['label' => 'Second', 'document_type_id' => $this->type->id, 'code_types' => ['QR']]);

    expect(Document::latest('id')->firstOrFail()->codes[0]->code_value)->toBe('DOC-0002');
});

it('puts the office and type codes in the number, with a counter per prefix', function () {
    SystemSetting::set('numbering_format', '{OFFICE}-{TYPE}-{YYYY}-{NNNN}');
    $year = now(SystemSetting::timezone())->format('Y');

    $gao  = Folder::create(['name' => 'General Administration Office', 'code' => 'GAO']);
    $ola  = Folder::create(['name' => 'Office of Legal Affairs']); // no code: made from the name
    $memo = DocumentType::create(['name' => 'Memo', 'code' => 'MEMO', 'folder_id' => $gao->id]);
    $lm   = DocumentType::create(['name' => 'Legal Memorandum', 'folder_id' => $ola->id]);

    $file = fn ($type, $office) => $this->actingAs($this->user)->post('/documents', [
        'label' => 'Doc', 'document_type_id' => $type->id, 'department' => $office->id, 'code_types' => ['QR'],
    ]);

    $file($memo, $gao);
    $file($memo, $gao);
    $file($lm, $ola);

    expect(Document::orderBy('id')->get()->map(fn ($d) => $d->codes[0]->code_value)->all())
        ->toBe(["GAO-MEMO-{$year}-0001", "GAO-MEMO-{$year}-0002", "OLA-LM-{$year}-0001"]);
});

it('previews the next number without using it up', function () {
    SystemSetting::set('numbering_format', '{OFFICE}-{TYPE}-{NNNN}');
    $gao  = Folder::create(['name' => 'General Administration Office', 'code' => 'GAO']);
    $memo = DocumentType::create(['name' => 'Memo', 'code' => 'MEMO', 'folder_id' => $gao->id]);

    $preview = fn () => $this->actingAs($this->user)
        ->getJson('/documents/next-number?document_type_id=' . $memo->id . '&office=' . $gao->id)
        ->assertOk()->json('number');

    expect($preview())->toBe('GAO-MEMO-0001')->and($preview())->toBe('GAO-MEMO-0001');

    $this->actingAs($this->user)->post('/documents', ['label' => 'Doc', 'document_type_id' => $memo->id, 'code_types' => ['QR']]);

    expect($preview())->toBe('GAO-MEMO-0002');
});

it('lets the user override the number only for types that allow it', function () {
    SystemSetting::set('numbering_format', '{TYPE}-{NNNN}');
    $open   = DocumentType::create(['name' => 'Memo', 'code' => 'MEMO', 'allow_override' => true]);
    $locked = DocumentType::create(['name' => 'Order', 'code' => 'ORD']);

    $this->actingAs($this->user)
        ->post('/documents', ['label' => 'Doc', 'document_type_id' => $open->id, 'code_types' => ['QR', 'Barcode'], 'code_number' => 'MEMO-0777'])
        ->assertSessionHasNoErrors();

    $codes = Document::firstOrFail()->codes;
    expect($codes[0]->code_id)->toBe('#QR-MEMO-0777')
        ->and($codes[1]->code_value)->toBe('MEMO-0777');

    // The same number twice is refused.
    $this->actingAs($this->user)
        ->post('/documents', ['label' => 'Doc', 'document_type_id' => $open->id, 'code_types' => ['QR'], 'code_number' => 'MEMO-0777'])
        ->assertSessionHasErrors('code_number');

    // An immutable type keeps its generated number.
    $this->actingAs($this->user)
        ->post('/documents', ['label' => 'Doc', 'document_type_id' => $locked->id, 'code_types' => ['QR'], 'code_number' => 'ORD-9999'])
        ->assertSessionHasErrors('code_number');

    expect(Document::count())->toBe(1);
});

it('falls back to the random five-digit number when the format is cleared', function () {
    SystemSetting::set('numbering_format', '');

    $this->actingAs($this->user)->post('/documents', ['label' => 'Legacy', 'document_type_id' => $this->type->id, 'code_types' => ['QR']]);

    expect(Document::firstOrFail()->codes[0]->code_value)->toMatch('/^DOC-[0-9]{5}$/');
});

it('issues a single code when one box is ticked', function () {
    $this->actingAs($this->user)
        ->post('/documents', [
            'label'            => 'Service Agreement',
            'document_type_id' => $this->type->id,
            'code_types'       => ['Barcode'],
        ])
        ->assertRedirect(route('documents.index'));

    $codes = Document::firstOrFail()->codes;

    expect($codes)->toHaveCount(1)
        ->and($codes[0]->type)->toBe('Barcode')
        ->and($codes[0]->code_id)->toStartWith('#BC-');

    Storage::disk('public')->assertExists($codes[0]->image_path);
});

it('issues both codes when both boxes are ticked', function () {
    $this->actingAs($this->user)
        ->post('/documents', [
            'label'            => 'Service Agreement',
            'document_type_id' => $this->type->id,
            'code_types'       => ['QR', 'Barcode'],
        ])
        ->assertRedirect(route('documents.index'));

    $codes = Document::firstOrFail()->codes;

    expect($codes)->toHaveCount(2)
        // QR is issued first, so it leads everywhere a single code is shown.
        ->and($codes[0]->type)->toBe('QR')
        ->and($codes[1]->type)->toBe('Barcode')
        // Both carry the same number, so either resolves to this document.
        ->and(str_replace('#QR-', '', $codes[0]->code_id))
        ->toBe(str_replace('#BC-', '', $codes[1]->code_id));

    Storage::disk('public')->assertExists($codes[0]->image_path);
    Storage::disk('public')->assertExists($codes[1]->image_path);
});

it('rejects a document with no code type ticked', function () {
    $this->actingAs($this->user)
        ->post('/documents', [
            'label'            => 'No code',
            'document_type_id' => $this->type->id,
            'code_types'       => [],
        ])
        ->assertSessionHasErrors('code_types');

    expect(Document::count())->toBe(0);
});

it('finds a document by either of its codes', function () {
    $this->actingAs($this->user)
        ->post('/documents', [
            'label'            => 'Searchable',
            'document_type_id' => $this->type->id,
            'code_types'       => ['QR', 'Barcode'],
        ]);

    $document = Document::firstOrFail();

    foreach ($document->codes as $code) {
        $this->actingAs($this->user)
            ->getJson('/documents/search?q=' . urlencode($code->code_id))
            ->assertOk()
            ->assertJsonPath('0.id', $document->id);
    }
});

it('deletes every code image with the document', function () {
    $this->actingAs($this->user)
        ->post('/documents', [
            'label'            => 'Disposable',
            'document_type_id' => $this->type->id,
            'code_types'       => ['QR', 'Barcode'],
        ]);

    $document = Document::firstOrFail();
    $paths    = $document->codeImagePaths();

    expect($paths)->toHaveCount(2);

    $this->actingAs($this->user)->delete('/documents/' . $document->id);

    foreach ($paths as $path) {
        Storage::disk('public')->assertMissing($path);
    }

    expect(Document::count())->toBe(0)
        ->and(App\Models\DocumentCode::count())->toBe(0);
});

describe('typed-over document numbers', function () {
    beforeEach(function () {
        SystemSetting::set('numbering_format', '{OFFICE}-{TYPE}-{YYYY}-{NNNN}');
        $this->gao  = Folder::create(['name' => 'General Administration Office', 'code' => 'GAO']);
        $this->memo = DocumentType::create(['name' => 'Memo', 'code' => 'MEMO', 'folder_id' => $this->gao->id, 'allow_override' => true]);

        $this->fileWith = fn (string $number) => $this->actingAs($this->user)->post('/documents', [
            'label' => 'Doc', 'document_type_id' => $this->memo->id, 'department' => $this->gao->id,
            'code_types' => ['QR'], 'code_number' => $number,
        ]);
    });

    it('accepts a number whose office and type codes exist', function () {
        ($this->fileWith)('GAO-MEMO-2025-0042')->assertSessionHasNoErrors();

        expect(Document::firstOrFail()->codes[0]->code_value)->toBe('GAO-MEMO-2025-0042');
    });

    it('refuses an office code that does not exist', function () {
        ($this->fileWith)('XYZ-MEMO-2025-0042')
            ->assertSessionHasErrors(['code_number' => 'There is no office with the code “XYZ”.']);

        expect(Document::count())->toBe(0);
    });

    it('refuses a document type code that does not exist', function () {
        ($this->fileWith)('GAO-NOPE-2025-0042')
            ->assertSessionHasErrors(['code_number' => 'There is no document type with the code “NOPE”.']);
    });

    it('names both codes when neither exists', function () {
        ($this->fileWith)('XYZ-NOPE-2025-0042')
            ->assertSessionHasErrors(['code_number' => 'There is no office with the code “XYZ” and no document type with the code “NOPE”.']);
    });

    it('refuses a number that is not in the numbering format', function () {
        ($this->fileWith)('just-some-text')
            ->assertSessionHasErrors(['code_number' => 'This does not follow the numbering format OFFICE-TYPE-YYYY-NNNN.']);
    });

    it('reads codes that hold a dash and ignores letter case', function () {
        Folder::create(['name' => 'HR Two', 'code' => 'HR-2']);

        expect(app(App\Support\DocumentNumberLookup::class)->problem('HR-2-MEMO-2025-0001'))->toBeNull()
            ->and(app(App\Support\DocumentNumberLookup::class)->problem('gao-memo-2025-0001'))->toBeNull();
    });

    it('checks a number live while it is typed', function () {
        $check = fn (string $number) => $this->actingAs($this->user)
            ->getJson('/documents/check-number?number=' . urlencode($number))->assertOk()->json();

        expect($check('GAO-MEMO-2025-0001'))->toBe(['valid' => true, 'message' => null])
            ->and($check('XYZ-MEMO-2025-0001'))->toBe(['valid' => false, 'message' => 'There is no office with the code “XYZ”.']);

        ($this->fileWith)('GAO-MEMO-2025-0001');

        expect($check('GAO-MEMO-2025-0001'))->toBe(['valid' => false, 'message' => 'That document number is already used by another document.']);
    });
});
