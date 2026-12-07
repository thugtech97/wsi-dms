<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One running counter per number prefix — the numbering format with every
 * token but the counter filled in, e.g. GAO-MEMO-2026-{NNNN}. A new year,
 * office or document type is a new prefix, so its count starts at 1 on its
 * own: the "auto reset" of Settings → Document Numbering.
 */
class NumberingCounter extends Model
{
    protected $fillable = ['prefix', 'last_number'];

    protected $casts = ['last_number' => 'integer'];
}
