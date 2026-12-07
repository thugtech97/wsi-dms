<?php

namespace App\Models;

use App\Support\Abbreviation;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Spatie\Permission\Models\Role;

/**
 * An office (shown to users as "Office"; called a folder in the code and the
 * API). Its roles decide who may read or add documents in it, and its code
 * fills the {OFFICE} token of a document number.
 */
class Folder extends Model
{
    use HasFactory;

    protected $fillable = ['name', 'code'];

    public function roles()
    {
        return $this->belongsToMany(Role::class, 'folder_roles', 'folder_id', 'role_id')
                    ->withPivot('permission')
                    ->withTimestamps();
    }

    public function documentTypes()
    {
        return $this->hasMany(DocumentType::class);
    }

    /** The code the admin set, or one made from the name (General Administration Office → GAO). */
    public function numberCode(): string
    {
        return $this->code ?: Abbreviation::from($this->name);
    }
}
