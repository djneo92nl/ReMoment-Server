<?php

namespace App\Http\Controllers;

use App\Domain\Owner\Owners;
use App\Models\LibraryOwner;
use Illuminate\Http\Request;

/** Settings > Profiles (admin): who has a library on this server. No registration anywhere else. */
class OwnerSettingsController extends Controller
{
    public function index()
    {
        return view('settings.owners', ['owners' => LibraryOwner::orderBy('is_house')->orderBy('name')->get()]);
    }

    public function store(Request $request, Owners $owners)
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:60'], 'pin' => ['nullable', 'string', 'max:20']]);

        try {
            $owners->create($data['name'], $data['pin'] ?? null);
        } catch (\InvalidArgumentException $e) {
            return back()->withErrors(['name' => $e->getMessage()])->withInput();
        }

        return back()->with('success', 'Profile added.');
    }

    public function update(Request $request, LibraryOwner $owner, Owners $owners)
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:60'], 'pin' => ['nullable', 'string', 'max:20']]);

        try {
            $owners->update($owner, ['name' => $data['name'], 'pin' => $data['pin'] ?? null, 'clear_pin' => $request->boolean('clear_pin')]);
        } catch (\InvalidArgumentException $e) {
            return back()->withErrors(['name' => $e->getMessage()]);
        }

        return back()->with('success', 'Saved.');
    }

    public function destroy(LibraryOwner $owner, Owners $owners)
    {
        return $owners->delete($owner) ? back()->with('success', 'Profile deleted.') : back()->withErrors(['name' => 'The House profile cannot be deleted.']);
    }
}
