<?php

use App\Models\Document;
use App\Models\DocumentType;
use App\Models\Folder;
use App\Models\User;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;

/*
 * Super Admin sees and changes everything. An Office Admin gets the admin
 * pages for the office on their own account only, and never sees another
 * office. Everyone may add documents to their own office.
 */

beforeEach(function () {
    Storage::fake('public');
    foreach (User::CORE_ROLES as $role) {
        Role::findOrCreate($role);
    }

    $this->gao = Folder::create(['name' => 'General Administration Office', 'code' => 'GAO']);
    $this->ola = Folder::create(['name' => 'Office of Legal Affairs', 'code' => 'OLA']);

    $this->gaoMemo = DocumentType::create(['name' => 'Memo', 'code' => 'MEMO', 'folder_id' => $this->gao->id]);
    $this->olaMemo = DocumentType::create(['name' => 'Memo', 'code' => 'MEMO', 'folder_id' => $this->ola->id]);

    $this->super = tap(User::factory()->create())->assignRole(User::SUPER_ADMIN);
    $this->admin = tap(User::factory()->create(['folder_id' => $this->gao->id]))->assignRole(User::OFFICE_ADMIN);
    $this->clerk = tap(User::factory()->create(['folder_id' => $this->gao->id]))->assignRole('user');
    $this->other = tap(User::factory()->create(['folder_id' => $this->ola->id]))->assignRole('user');
});

it('tells the two kinds of admin apart', function () {
    expect($this->super->isSuperAdmin())->toBeTrue()
        ->and($this->super->isAdmin())->toBeTrue()
        ->and($this->admin->isSuperAdmin())->toBeFalse()
        ->and($this->admin->isOfficeAdmin())->toBeTrue()
        ->and($this->admin->isAdmin())->toBeTrue()
        ->and($this->clerk->isAdmin())->toBeFalse();
});

it('lets everyone add documents to their own office without a role grant', function () {
    $this->actingAs($this->clerk)->post('/documents', [
        'label' => 'Leave form', 'document_type_id' => $this->gaoMemo->id, 'department' => $this->gao->id, 'code_types' => ['QR'],
    ])->assertSessionHasNoErrors();

    $this->actingAs($this->clerk)->post('/documents', [
        'label' => 'Not mine', 'document_type_id' => $this->olaMemo->id, 'department' => $this->ola->id, 'code_types' => ['QR'],
    ])->assertSessionHasErrors('document_type_id');

    expect(Document::count())->toBe(1);
});

it('starts the New Document form on the office of the signed-in account', function () {
    $this->actingAs($this->clerk)->get('/documents')
        ->assertInertia(fn ($page) => $page
            ->where('userOfficeId', $this->gao->id)
            ->has('folders', 1)
            ->where('folders.0.id', $this->gao->id)
            ->where('folders.0.can_manage', true)
            ->has('documentTypes', 1)
            ->where('documentTypes.0.id', $this->gaoMemo->id));
});

it('shows an Office Admin only the documents of their office', function () {
    $mine   = Document::create(['name' => 'GAO doc', 'document_type_id' => $this->gaoMemo->id, 'folder_id' => $this->gao->id, 'owner_id' => $this->clerk->id]);
    $theirs = Document::create(['name' => 'OLA doc', 'document_type_id' => $this->olaMemo->id, 'folder_id' => $this->ola->id, 'owner_id' => $this->other->id]);

    $this->actingAs($this->admin)->get('/documents')
        ->assertInertia(fn ($page) => $page->has('documents', 1)->where('documents.0.id', $mine->id));

    $this->actingAs($this->admin)->put('/documents/' . $theirs->id, ['label' => 'x'])->assertForbidden();
    $this->actingAs($this->super)->get('/documents')->assertInertia(fn ($page) => $page->has('documents', 2));
});

it('gives an Office Admin the Settings page for their own office only', function () {
    $this->actingAs($this->admin)->get('/settings')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('scope', 'office')
            ->where('tab', 'types')
            ->has('folders', 1)
            ->where('folders.0.id', $this->gao->id)
            ->has('documentTypes', 1)
            ->where('documentTypes.0.id', $this->gaoMemo->id));

    $this->actingAs($this->super)->get('/settings')
        ->assertInertia(fn ($page) => $page->where('scope', 'all')->has('folders', 2)->has('documentTypes', 2));
});

it('keeps the system-wide settings for the Super Admin', function () {
    $this->actingAs($this->admin)->post('/settings', ['system_name' => 'x'])->assertForbidden();
    $this->actingAs($this->admin)->post('/settings/numbering/reset')->assertForbidden();
    $this->actingAs($this->admin)->post('/settings/backup')->assertForbidden();
    $this->actingAs($this->admin)->post('/settings/document-fields', ['label' => 'x', 'type' => 'text'])->assertForbidden();
    $this->actingAs($this->admin)->get('/api-clients')->assertForbidden();
    $this->actingAs($this->admin)->post('/roles', ['name' => 'manager'])->assertForbidden();
});

it('lets an Office Admin add document types to their own office only', function () {
    // Whatever office the form names, the type lands in theirs.
    $this->actingAs($this->admin)
        ->post('/document-types', ['name' => 'Travel Order', 'code' => 'TO', 'folder_id' => $this->ola->id])
        ->assertSessionHasNoErrors();

    expect(DocumentType::where('name', 'Travel Order')->value('folder_id'))->toBe($this->gao->id);

    $this->actingAs($this->admin)->put('/document-types/' . $this->gaoMemo->id, ['name' => 'Memorandum', 'code' => 'MEMO'])
        ->assertSessionHasNoErrors();
    $this->actingAs($this->admin)->put('/document-types/' . $this->olaMemo->id, ['name' => 'Hacked'])->assertForbidden();
    $this->actingAs($this->admin)->delete('/document-types/' . $this->olaMemo->id)->assertForbidden();

    expect($this->gaoMemo->fresh()->name)->toBe('Memorandum')
        ->and($this->olaMemo->fresh()->name)->toBe('Memo');
});

it('keeps type names unique within an office, not across offices', function () {
    // Both offices already have a "Memo"; a second one in the same office is refused.
    $this->actingAs($this->admin)->post('/document-types', ['name' => 'Memo'])->assertSessionHasErrors('name');

    expect(DocumentType::where('name', 'Memo')->count())->toBe(2);
});

it('lets an Office Admin edit their own office but not open, close or edit others', function () {
    $this->actingAs($this->admin)->put('/folders/' . $this->gao->id, ['name' => 'General Admin', 'code' => 'GA'])
        ->assertSessionHasNoErrors();
    $this->actingAs($this->admin)->put('/folders/' . $this->ola->id, ['name' => 'Mine now'])->assertForbidden();
    $this->actingAs($this->admin)->post('/folders', ['name' => 'New Office'])->assertForbidden();
    $this->actingAs($this->admin)->delete('/folders/' . $this->gao->id)->assertForbidden();

    expect($this->gao->fresh()->code)->toBe('GA')->and(Folder::count())->toBe(2);
});

it('shows an Office Admin only the accounts of their office', function () {
    $this->actingAs($this->admin)->get('/users')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->has('users', 2) // the admin and the clerk
            ->has('offices', 1)
            ->where('roles', fn ($roles) => ! collect($roles)->pluck('name')->contains(User::SUPER_ADMIN)));
});

it('files the accounts an Office Admin creates in their own office, and never as Super Admin', function () {
    $this->actingAs($this->admin)->post('/users', [
        'name' => 'New Clerk', 'email' => 'clerk2@example.com', 'password' => 'password1', 'password_confirmation' => 'password1',
        'role' => 'user', 'folder_id' => $this->ola->id,
    ])->assertSessionHasNoErrors();

    expect(User::where('email', 'clerk2@example.com')->value('folder_id'))->toBe($this->gao->id);

    $this->actingAs($this->admin)->post('/users', [
        'name' => 'Sneaky', 'email' => 'sneaky@example.com', 'password' => 'password1', 'password_confirmation' => 'password1',
        'role' => User::SUPER_ADMIN,
    ])->assertSessionHasErrors('role');
});

it('keeps an Office Admin away from other offices’ accounts and from Super Admins', function () {
    $this->actingAs($this->admin)->delete('/users/' . $this->other->id)->assertForbidden();
    $this->actingAs($this->admin)->put('/users/' . $this->other->id . '/role', ['role' => 'admin'])->assertForbidden();

    $this->super->update(['folder_id' => $this->gao->id]);
    $this->actingAs($this->admin)->delete('/users/' . $this->super->id)->assertForbidden();

    expect(User::whereKey([$this->other->id, $this->super->id])->count())->toBe(2);
});

it('needs an office for every Office Admin', function () {
    $this->actingAs($this->super)->post('/users', [
        'name' => 'No Office', 'email' => 'nooffice@example.com', 'password' => 'password1', 'password_confirmation' => 'password1',
        'role' => User::OFFICE_ADMIN,
    ])->assertSessionHasErrors('folder_id');
});

it('stops anyone changing their own role', function () {
    $this->actingAs($this->super)->put('/users/' . $this->super->id . '/role', ['role' => 'user'])
        ->assertSessionHasErrors('role');

    expect($this->super->fresh()->isSuperAdmin())->toBeTrue();
});

it('scopes the dashboard, reports and audit trail to the office', function () {
    Document::create(['name' => 'GAO doc', 'document_type_id' => $this->gaoMemo->id, 'folder_id' => $this->gao->id, 'owner_id' => $this->clerk->id]);
    Document::create(['name' => 'OLA doc', 'document_type_id' => $this->olaMemo->id, 'folder_id' => $this->ola->id, 'owner_id' => $this->other->id]);

    $this->actingAs($this->admin)->get('/dashboard?preset=all')
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('totalDocuments', 1)->where('totalUsers', 2)->has('docsByType', 1));

    $this->actingAs($this->admin)->get('/reports?tab=document-list')
        ->assertInertia(fn ($page) => $page->where('documentList.total', 1)->has('users', 2));

    $this->actingAs($this->admin)->get('/audit-trail')
        ->assertInertia(fn ($page) => $page->has('users', 2));

    // The Super Admin's dashboard tells the two "Memo" cards apart.
    $this->actingAs($this->super)->get('/dashboard?preset=all')
        ->assertInertia(fn ($page) => $page->where('totalDocuments', 2)
            ->where('docsByType', fn ($cards) => collect($cards)->pluck('name')->sort()->values()->all() === ['Memo (GAO)', 'Memo (OLA)']));
});

it('refuses next-number previews for offices out of reach', function () {
    $this->actingAs($this->admin)
        ->getJson('/documents/next-number?document_type_id=' . $this->olaMemo->id . '&office=' . $this->ola->id)
        ->assertForbidden();
    $this->actingAs($this->admin)
        ->getJson('/documents/next-number?document_type_id=' . $this->gaoMemo->id . '&office=' . $this->gao->id)
        ->assertOk();
});
