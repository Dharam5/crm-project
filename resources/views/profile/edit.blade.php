@extends('layouts.app')

@section('title', 'My Profile')
@section('heading', 'My Profile')

@section('content')
<div class="max-w-4xl mx-auto space-y-6">

    <div>
        <h1 class="text-2xl font-bold text-slate-900">My Profile</h1>
        <p class="text-sm text-slate-500 mt-1">Manage your personal information, profile photo and account security.</p>
    </div>

    {{-- Profile overview --}}
    <section class="bg-white rounded-xl border border-slate-200 p-6">
        <div class="flex flex-col sm:flex-row items-center gap-5">
            @if($user->profile_photo_path)
                <img
                    src="{{ asset('storage/' . $user->profile_photo_path) }}"
                    alt="Profile photo"
                    class="w-24 h-24 rounded-full object-cover border border-slate-200"
                >
            @else
                <div class="w-24 h-24 rounded-full bg-blue-100 text-blue-700 flex items-center justify-center text-3xl font-bold">
                    {{ strtoupper(substr($user->name ?: 'U', 0, 1)) }}
                </div>
            @endif

            <div class="text-center sm:text-left">
                <h2 class="text-xl font-semibold text-slate-900">{{ $user->name }}</h2>
                <p class="text-sm text-slate-500">{{ $user->is_super_admin ? 'Platform Account' : ($user->organization?->name ?? 'Organization not assigned') }}</p>
                <p class="text-xs text-slate-500 mt-2">
                    {{ $user->is_super_admin ? 'Platform Super Admin' : ucfirst(str_replace('_', ' ', $user->role)) }}
                </p>
            </div>
        </div>
    </section>

    {{-- Personal information --}}
    <section class="bg-white rounded-xl border border-slate-200 p-6">
        <h2 class="text-lg font-semibold text-slate-900">Personal Information</h2>
        <p class="text-sm text-slate-500 mt-1 mb-5">Update the name displayed across your CRM account.</p>

        <form method="POST" action="{{ route('profile.update') }}" class="space-y-4">
            @csrf
            @method('PATCH')

            <div>
                <label for="name" class="block text-sm font-medium text-slate-700 mb-1">Full name</label>
                <input
                    id="name"
                    name="name"
                    type="text"
                    value="{{ old('name', $user->name) }}"
                    required
                    maxlength="160"
                    class="w-full max-w-xl rounded-lg border border-slate-300 px-3 py-2 text-sm focus:ring-2 focus:ring-blue-500 focus:border-blue-500"
                >
                @error('name')
                    <p class="text-sm text-red-600 mt-1">{{ $message }}</p>
                @enderror
            </div>

            <div>
                <label class="block text-sm font-medium text-slate-700 mb-1">Organization Name</label>
                <input
                    type="text"
                    value="{{ $user->is_super_admin ? 'Platform Account' : ($user->organization?->name ?? 'Organization not assigned') }}"
                    readonly
                    class="w-full max-w-xl rounded-lg border border-slate-200 bg-slate-50 px-3 py-2 text-sm text-slate-600 cursor-not-allowed"
                >
                <p class="text-xs text-slate-500 mt-1">Your organization is managed by the platform administrator.</p>
            </div>

            <button type="submit" class="rounded-lg bg-blue-700 hover:bg-blue-800 text-white text-sm font-medium px-5 py-2.5">
                Save personal information
            </button>
        </form>
    </section>

    {{-- Profile photo --}}
    <section class="bg-white rounded-xl border border-slate-200 p-6">
        <h2 class="text-lg font-semibold text-slate-900">Profile Photo</h2>
        <p class="text-sm text-slate-500 mt-1 mb-5">Use a JPG, PNG or WebP image. Maximum file size: 2 MB.</p>

        <form method="POST" action="{{ route('profile.photo.update') }}" enctype="multipart/form-data" class="space-y-4">
            @csrf

            <div>
                <label for="profile_photo" class="block text-sm font-medium text-slate-700 mb-1">Choose a photo</label>
                <input
                    id="profile_photo"
                    name="profile_photo"
                    type="file"
                    accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp"
                    required
                    class="block w-full max-w-xl text-sm text-slate-600 file:mr-4 file:rounded-lg file:border-0 file:bg-blue-50 file:px-4 file:py-2 file:text-sm file:font-medium file:text-blue-700 hover:file:bg-blue-100"
                >
                @error('profile_photo')
                    <p class="text-sm text-red-600 mt-1">{{ $message }}</p>
                @enderror
            </div>

            <button type="submit" class="rounded-lg bg-blue-700 hover:bg-blue-800 text-white text-sm font-medium px-5 py-2.5">
                Upload profile photo
            </button>
        </form>

        @if($user->profile_photo_path)
            <form method="POST" action="{{ route('profile.photo.delete') }}" class="mt-4" onsubmit="return confirm('Remove your profile photo?')">
                @csrf
                @method('DELETE')
                <button type="submit" class="text-sm font-medium text-red-600 hover:text-red-800">
                    Remove current photo
                </button>
            </form>
        @endif
    </section>

    {{-- Password and security --}}
    <section class="bg-white rounded-xl border border-slate-200 p-6">
        <h2 class="text-lg font-semibold text-slate-900">Password & Security</h2>
        <p class="text-sm text-slate-500 mt-1 mb-5">Choose a strong password with at least 12 characters.</p>

        <form method="POST" action="{{ route('profile.password') }}" class="space-y-4">
            @csrf
            @method('PUT')

            <div>
                <label for="current_password" class="block text-sm font-medium text-slate-700 mb-1">Current password</label>
                <input
                    id="current_password"
                    name="current_password"
                    type="password"
                    autocomplete="current-password"
                    required
                    class="w-full max-w-xl rounded-lg border border-slate-300 px-3 py-2 text-sm focus:ring-2 focus:ring-blue-500"
                >
                @error('current_password')
                    <p class="text-sm text-red-600 mt-1">{{ $message }}</p>
                @enderror
            </div>

            <div>
                <label for="password" class="block text-sm font-medium text-slate-700 mb-1">New password</label>
                <input
                    id="password"
                    name="password"
                    type="password"
                    autocomplete="new-password"
                    minlength="12"
                    required
                    class="w-full max-w-xl rounded-lg border border-slate-300 px-3 py-2 text-sm focus:ring-2 focus:ring-blue-500"
                >
                @error('password')
                    <p class="text-sm text-red-600 mt-1">{{ $message }}</p>
                @enderror
            </div>

            <div>
                <label for="password_confirmation" class="block text-sm font-medium text-slate-700 mb-1">Confirm new password</label>
                <input
                    id="password_confirmation"
                    name="password_confirmation"
                    type="password"
                    autocomplete="new-password"
                    minlength="12"
                    required
                    class="w-full max-w-xl rounded-lg border border-slate-300 px-3 py-2 text-sm focus:ring-2 focus:ring-blue-500"
                >
            </div>

            <button type="submit" class="rounded-lg bg-slate-900 hover:bg-slate-800 text-white text-sm font-medium px-5 py-2.5">
                Change password
            </button>
        </form>
    </section>

</div>
@endsection
