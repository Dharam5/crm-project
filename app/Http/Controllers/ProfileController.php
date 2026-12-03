<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;

class ProfileController extends Controller
{
    public function index()
    {
        return view('profile.edit', [
            'user' => auth()->user(),
        ]);
    }

    public function update(Request $request)
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:160'],
        ]);

        $request->user()->update([
            'name' => $validated['name'],
        ]);

        return back()->with('success', 'Your personal information has been updated.');
    }

    public function updatePassword(Request $request)
    {
        $validated = $request->validate([
            'current_password' => ['required', 'string'],
            'password' => ['required', 'string', 'min:12', 'confirmed'],
        ]);

        if (!Hash::check($validated['current_password'], $request->user()->password)) {
            return back()
                ->withErrors(['current_password' => 'Your current password is incorrect.'])
                ->withInput();
        }

        $user = $request->user();
        $user->password = $validated['password'];
        $user->password_changed_at = now();
        $user->failed_login_count = 0;
        $user->locked_until = null;
        $user->save();

        $request->session()->regenerate();

        return back()->with('success', 'Your password has been changed successfully.');
    }

    public function updatePhoto(Request $request)
    {
        $validated = $request->validate([
            'profile_photo' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
        ]);

        $user = $request->user();

        $newPath = $request->file('profile_photo')->store('profile-photos', 'public');

        if (!$newPath) {
            return back()->withErrors([
                'profile_photo' => 'The profile photo could not be saved. Please try again.',
            ]);
        }

        if ($user->profile_photo_path) {
            Storage::disk('public')->delete($user->profile_photo_path);
        }

        $user->profile_photo_path = $newPath;
        $user->save();

        return back()->with('success', 'Your profile photo has been updated.');
    }

    public function deletePhoto(Request $request)
    {
        $user = $request->user();

        if ($user->profile_photo_path) {
            Storage::disk('public')->delete($user->profile_photo_path);
            $user->profile_photo_path = null;
            $user->save();
        }

        return back()->with('success', 'Your profile photo has been removed.');
    }
}
