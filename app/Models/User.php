<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\DB;
use OwenIt\Auditing\Contracts\Auditable;
use Spatie\Permission\Traits\HasRoles;

class User extends Authenticatable implements Auditable
{
    use HasFactory, Notifiable, HasRoles;
    use \OwenIt\Auditing\Auditable;

    public function documents(): HasMany
    {
        return $this->hasMany(Document::class, 'owner_id');
    }

    /** Every office, every setting. */
    public const SUPER_ADMIN = 'super_admin';

    /** The admin pages, but only for the office on their own account. */
    public const OFFICE_ADMIN = 'admin';

    /** Roles the system relies on; they cannot be deleted. */
    public const CORE_ROLES = [self::SUPER_ADMIN, self::OFFICE_ADMIN, 'user'];

    /**
     * The office this account belongs to. The New Document form starts on it,
     * so the document number carries its code. Everyone may read and add
     * documents in their own office; an Office Admin is confined to it.
     */
    public function office(): BelongsTo
    {
        return $this->belongsTo(Folder::class, 'folder_id');
    }

    public function isSuperAdmin(): bool
    {
        return $this->hasRole(self::SUPER_ADMIN);
    }

    /** An admin of one office only: their own. */
    public function isOfficeAdmin(): bool
    {
        return ! $this->isSuperAdmin() && $this->hasRole(self::OFFICE_ADMIN);
    }

    /**
     * May open the admin pages (dashboard, reports, settings, users). What
     * they show is still scoped: see isSuperAdmin() and isOfficeAdmin().
     */
    public function isAdmin(): bool
    {
        return $this->isSuperAdmin() || $this->isOfficeAdmin();
    }

    /** Whether this user may change the settings of an office: add its types, edit its code. */
    public function canAdministerOffice(int|string|null $folderId): bool
    {
        return $this->isSuperAdmin()
            || ($this->isOfficeAdmin() && $folderId && (int) $folderId === (int) $this->folder_id);
    }

    /**
     * Ids of the accounts in this admin's reach: everyone for a Super Admin
     * (null), the accounts of their own office for an Office Admin.
     *
     * @return array<int, int>|null
     */
    public function administeredUserIds(): ?array
    {
        if ($this->isSuperAdmin()) {
            return null;
        }

        return $this->folder_id ? User::where('folder_id', $this->folder_id)->pluck('id')->all() : [$this->id];
    }

    /**
     * Folders (offices) this user may read, or with 'manage' add to, edit and
     * delete in. Their own office always counts, with manage rights; on top of
     * it come the grants to their roles (Settings → Offices). An Office Admin
     * gets their own office only and never anyone else's. A Super Admin is not
     * restricted by folders, so callers should check isSuperAdmin() first.
     *
     * @return array<int, int>
     */
    public function folderIds(?string $permission = null): array
    {
        if ($this->isSuperAdmin()) {
            return Folder::pluck('id')->all();
        }

        $own = $this->folder_id ? [(int) $this->folder_id] : [];

        if ($this->isOfficeAdmin()) {
            return $own;
        }

        $granted = DB::table('folder_roles')
            ->whereIn('role_id', $this->roles()->pluck('roles.id'))
            ->when($permission, fn ($q) => $q->where('permission', $permission))
            ->pluck('folder_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        return array_values(array_unique([...$own, ...$granted]));
    }

    /**
     * Document classes this user may see. A class with no folder has not been
     * granted to anyone yet, so only Super Admins see it.
     */
    public function visibleDocumentTypeIds(): ?array
    {
        return $this->isSuperAdmin() ? null : DocumentType::whereIn('folder_id', $this->folderIds())->pluck('id')->all();
    }

    /** Document classes this user may add documents to, edit and delete in. */
    public function manageableDocumentTypeIds(): ?array
    {
        return $this->isSuperAdmin() ? null : DocumentType::whereIn('folder_id', $this->folderIds('manage'))->pluck('id')->all();
    }

    public function canManageDocumentType(int|string|null $typeId): bool
    {
        $ids = $this->manageableDocumentTypeIds();

        return $ids === null || in_array((int) $typeId, $ids, true);
    }

    /** Folders (offices) this user may file documents into. */
    public function canManageFolder(int|string|null $folderId): bool
    {
        return $this->isSuperAdmin() || in_array((int) $folderId, $this->folderIds('manage'), true);
    }

    /**
     * Where this user lands after signing in. The dashboard is for admins and
     * aborts 403 for everyone else, so other roles start on the documents
     * list — the one page every role can use.
     */
    public function homeRoute(): string
    {
        return $this->isAdmin() ? 'dashboard' : 'documents.index';
    }

    protected $fillable = [
        'name',
        'email',
        'folder_id',
        'password',
        'last_login_at',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    // Don't audit these noisy/sensitive fields
    protected $auditExclude = [
        'password',
        'remember_token',
        'last_login_at',
        'email_verified_at',
        'updated_at',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'last_login_at'     => 'datetime',
            'password'          => 'hashed',
        ];
    }
}
