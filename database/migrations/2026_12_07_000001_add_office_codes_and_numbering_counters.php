<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * QR code update for the Ombudsman.
 *
 *  - Department is called Office. Offices (the folders) and document types
 *    get a short code (GAO, MEMO) that the numbering format can carry through
 *    the {OFFICE} and {TYPE} tokens: GAO-MEMO-2026-0001.
 *  - Each distinct prefix counts on its own (numbering_counters), so a new
 *    year, office or type starts again at 0001 without anyone resetting it.
 *  - A user account belongs to an office, which the New Document form
 *    defaults to.
 *  - A document type either locks its generated number or lets the user
 *    override it (allow_override).
 *
 * Runs on MySQL and SQL Server alike: no driver-specific SQL, and the new
 * users.folder_id key takes no ON DELETE action on SQL Server (see below).
 */
return new class extends Migration
{
    private const OLD_FORMAT = 'INV-{YYYY}-{NNNN}';
    private const NEW_FORMAT = '{OFFICE}-{TYPE}-{YYYY}-{NNNN}';

    public function up(): void
    {
        Schema::table('folders', function (Blueprint $table) {
            $table->string('code', 20)->nullable()->after('name');
        });

        Schema::table('document_types', function (Blueprint $table) {
            $table->string('code', 20)->nullable()->after('name');
            $table->boolean('allow_override')->default(false)->after('folder_id');
        });

        Schema::table('users', function (Blueprint $table) {
            $foreign = $table->foreignId('folder_id')->nullable()->after('email')->constrained('folders');

            // SQL Server refuses SET NULL here as a second cascade path from
            // folders (folders → folder_users ← users). FolderController clears
            // users.folder_id before deleting an office instead.
            DB::getDriverName() === 'sqlsrv'
                ? $foreign->noActionOnDelete()
                : $foreign->nullOnDelete();
        });

        Schema::create('numbering_counters', function (Blueprint $table) {
            $table->id();
            // The number with every token but the counter filled in, e.g. GAO-MEMO-2026-{NNNN}.
            $table->string('prefix', 191)->unique();
            $table->unsignedInteger('last_number')->default(0);
            $table->timestamps();
        });

        // Give every existing office and type a code admins can then edit.
        foreach (['folders', 'document_types'] as $table) {
            DB::table($table)->orderBy('id')->get(['id', 'name'])->each(
                fn ($row) => DB::table($table)->where('id', $row->id)->update(['code' => $this->abbreviate($row->name)])
            );
        }

        // Department → Office on the built-in form field, unless an admin renamed it.
        DB::table('document_form_fields')->where('key', 'department')->where('label', 'Department')
            ->update(['label' => 'Office', 'updated_at' => now()]);
        DB::table('document_form_fields')->where('key', 'department')->where('placeholder', 'Choose department…')
            ->update(['placeholder' => 'Choose office…', 'updated_at' => now()]);

        // The untouched placeholder format becomes the office/type one.
        DB::table('system_settings')->where('key', 'numbering_format')->where('value', self::OLD_FORMAT)
            ->update(['value' => self::NEW_FORMAT, 'updated_at' => now()]);

        // The single shared counter is replaced by numbering_counters.
        DB::table('system_settings')->where('key', 'numbering_sequence')->delete();

        // SystemSetting caches every row forever; drop it so the new format applies.
        Cache::forget('system_settings.all');
    }

    public function down(): void
    {
        DB::table('system_settings')->where('key', 'numbering_format')->where('value', self::NEW_FORMAT)
            ->update(['value' => self::OLD_FORMAT, 'updated_at' => now()]);

        DB::table('document_form_fields')->where('key', 'department')->where('label', 'Office')
            ->update(['label' => 'Department', 'updated_at' => now()]);
        DB::table('document_form_fields')->where('key', 'department')->where('placeholder', 'Choose office…')
            ->update(['placeholder' => 'Choose department…', 'updated_at' => now()]);

        Schema::dropIfExists('numbering_counters');

        Schema::table('users', function (Blueprint $table) {
            $table->dropConstrainedForeignId('folder_id');
        });

        Schema::table('document_types', function (Blueprint $table) {
            $table->dropColumn(['code', 'allow_override']);
        });

        Schema::table('folders', function (Blueprint $table) {
            $table->dropColumn('code');
        });

        Cache::forget('system_settings.all');
    }

    /** Kept inline (not App\Support\Abbreviation) so the migration never changes under a later refactor. */
    private function abbreviate(string $name): ?string
    {
        $words = preg_split('/[^A-Za-z0-9]+/', $name, -1, PREG_SPLIT_NO_EMPTY);
        if (! $words) {
            return null;
        }
        if (count($words) === 1) {
            return strtoupper(substr($words[0], 0, 10));
        }

        $small = ['OF', 'AND', 'THE', 'FOR', 'OR', 'IN', 'ON', 'A', 'AN', 'TO', 'AT', 'BY'];
        $words = array_filter($words, fn ($w) => ! in_array(strtoupper($w), $small, true)) ?: $words;

        return strtoupper(substr(implode('', array_map(fn ($w) => ctype_digit($w) ? $w : $w[0], $words)), 0, 20));
    }
};
