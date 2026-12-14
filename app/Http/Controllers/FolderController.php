<?php

namespace App\Http\Controllers;

use App\Models\Document;
use App\Models\Folder;
use App\Models\User;
use App\Support\Abbreviation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;

class FolderController extends Controller
{
    /** Folders (shown as Offices) is a tab on the Settings page; the old URL still lands there. */
    public function index()
    {
        return redirect()->route('settings.index', ['tab' => 'folders']);
    }

    /** Only a Super Admin opens offices. */
    public function store(Request $request)
    {
        abort_unless(auth()->user()->isSuperAdmin(), 403);

        $request->validate([
            'name'               => 'required|string|max:100|unique:folders,name',
            'code'               => ['nullable', 'string', 'max:20', 'regex:/^[A-Za-z0-9-]+$/'],
            'roles'              => 'array',
            'roles.*.role_id'    => 'required|exists:roles,id',
            'roles.*.permission' => 'required|in:manage,read_only',
        ]);

        $folder = Folder::create(['name' => $request->name, 'code' => $this->code($request)]);

        if ($request->roles) {
            $sync = [];
            foreach ($request->roles as $role) {
                $sync[$role['role_id']] = ['permission' => $role['permission']];
            }
            $folder->roles()->sync($sync);
        }

        return back();
    }

    /** A Super Admin edits any office; an Office Admin only their own. */
    public function update(Request $request, Folder $folder)
    {
        abort_unless(auth()->user()->canAdministerOffice($folder->id), 403);

        $request->validate([
            'name'               => 'required|string|max:100|unique:folders,name,' . $folder->id,
            'code'               => ['nullable', 'string', 'max:20', 'regex:/^[A-Za-z0-9-]+$/'],
            'roles'              => 'array',
            'roles.*.role_id'    => 'required|exists:roles,id',
            'roles.*.permission' => 'required|in:manage,read_only',
        ]);

        $folder->update(['name' => $request->name, 'code' => $this->code($request)]);

        $sync = [];
        foreach ($request->roles ?? [] as $role) {
            $sync[$role['role_id']] = ['permission' => $role['permission']];
        }
        $folder->roles()->sync($sync);

        return back();
    }

    /** Only a Super Admin closes offices. */
    public function destroy(Folder $folder)
    {
        abort_unless(auth()->user()->isSuperAdmin(), 403);

        // SQL Server can't null these on delete itself (see the
        // link_department_to_folders and add_office_codes_and_numbering_counters
        // migrations), so unlink documents and user accounts first.
        DB::transaction(function () use ($folder) {
            Document::where('folder_id', $folder->id)->update(['folder_id' => null]);
            User::where('folder_id', $folder->id)->update(['folder_id' => null]);
            $folder->delete();
        });

        return back();
    }

    /** A blank code is made from the name (General Administration Office → GAO). */
    private function code(Request $request): string
    {
        return Abbreviation::clean($request->code) ?? Abbreviation::from($request->name);
    }
}
