<?php

namespace App\Models;

use App\Support\Abbreviation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use OwenIt\Auditing\Contracts\Auditable;

class DocumentType extends Model implements Auditable
{
    use \OwenIt\Auditing\Auditable;

    protected $fillable = ['name', 'code', 'folder_id', 'allow_override'];

    /**
     * allow_override: false keeps the generated document number as issued
     * (immutable); true lets the person adding the document type over it.
     */
    protected $casts = ['allow_override' => 'boolean'];

    public function documents(): HasMany
    {
        return $this->hasMany(Document::class);
    }

    public function folder(): BelongsTo
    {
        return $this->belongsTo(Folder::class);
    }

    /** The code the admin set, or one made from the name (Memo → MEMO). */
    public function numberCode(): string
    {
        return $this->code ?: Abbreviation::from($this->name);
    }
}
