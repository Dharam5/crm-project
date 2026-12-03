@extends('layouts.app')

@section('title', 'Organizations')
@section('heading', 'Platform administration')

@section('content')
<div class="max-w-6xl mx-auto">
    <h1 class="text-2xl font-bold mb-5">Organization management</h1>

    @if(session('success'))
        <div class="bg-green-50 border border-green-200 text-green-800 rounded-lg p-3 mb-4">
            {{ session('success') }}
        </div>
    @endif

    @if($errors->any())
        <div class="bg-red-50 border border-red-200 text-red-800 rounded-lg p-3 mb-4">
            <ul class="list-disc pl-5">
                @foreach($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    <form method="post"
          action="{{ route('admin.organizations.store') }}"
          class="bg-white border rounded-xl p-5 grid md:grid-cols-2 gap-4 mb-6">
        @csrf

        <h2 class="md:col-span-2 font-semibold text-lg">Create organization and owner account</h2>

        <div>
            <label class="block text-sm font-medium mb-1">Organization name</label>
            <input name="name" required maxlength="160"
                   value="{{ old('name') }}"
                   placeholder="Organization name"
                   class="w-full border rounded-lg p-3">
        </div>

        <div>
            <label class="block text-sm font-medium mb-1">Owner name</label>
            <input name="owner_name" required maxlength="160"
                   value="{{ old('owner_name') }}"
                   placeholder="Owner full name"
                   class="w-full border rounded-lg p-3">
        </div>

        <div>
            <label class="block text-sm font-medium mb-1">Owner email</label>
            <input name="owner_email" type="email" required maxlength="190"
                   value="{{ old('owner_email') }}"
                   placeholder="owner@example.com"
                   autocomplete="email"
                   class="w-full border rounded-lg p-3">
        </div>

        <div>
            <label class="block text-sm font-medium mb-1">Owner password</label>
            <input name="owner_password" type="password" required minlength="12"
                   autocomplete="new-password"
                   placeholder="Minimum 12 characters"
                   class="w-full border rounded-lg p-3">
        </div>

        <div>
            <label class="block text-sm font-medium mb-1">Confirm owner password</label>
            <input name="owner_password_confirmation" type="password" required minlength="12"
                   autocomplete="new-password"
                   placeholder="Enter the same password"
                   class="w-full border rounded-lg p-3">
        </div>

        <div class="md:col-span-2 bg-blue-50 text-blue-800 rounded-lg p-3 text-sm">
            Standard user login URL:
            <strong>{{ url('/login') }}</strong>
            <br>
            Share this URL and the owner's login credentials with the organization owner.
            The owner can change their password after signing in.
        </div>

        <div class="md:col-span-2">
            <button type="submit"
                    class="bg-blue-700 hover:bg-blue-800 text-white rounded-lg px-5 py-3 font-semibold">
                Create organization and owner
            </button>
        </div>
    </form>

    <h2 class="text-lg font-semibold mb-3">Existing organizations</h2>

    <div class="space-y-4">
        @foreach($organizations as $o)
            <form method="post"
                  action="{{ route('admin.organizations.update', $o) }}"
                  class="bg-white border rounded-xl p-4 grid md:grid-cols-4 gap-3 items-center">
                @csrf
                @method('PATCH')

                <div class="md:col-span-2">
                    <b>{{ $o->name }}</b>
                    <p class="text-xs text-slate-500">
                        {{ $o->slug }} · {{ $o->users_count }} team members
                    </p>
                </div>

                <select name="is_active" class="border rounded-lg p-2">
                    <option value="1" @selected($o->is_active)>Enabled</option>
                    <option value="0" @selected(!$o->is_active)>Disabled</option>
                </select>

                <button type="submit" class="bg-slate-900 text-white rounded-lg p-2">
                    Save status
                </button>
            </form>

            <form method="post"
                  action="{{ route('admin.organizations.destroy', $o) }}"
                  class="bg-red-50 border border-red-200 rounded-xl p-4 space-y-3">
                @csrf
                @method('DELETE')
                <p class="text-sm text-red-800">
                    Permanent deletion removes this organization, its users, leads, campaigns,
                    appointments, conversations and other tenant records. This cannot be undone.
                    Deactivate the organization first.
                </p>
                <label class="block text-sm font-medium text-slate-700">
                    Type <b>{{ $o->name }}</b> to confirm permanent deletion
                </label>
                <input name="confirmation_name" type="text" required maxlength="160"
                       autocomplete="off"
                       class="w-full border rounded-lg p-2"
                       placeholder="Enter exact organization name">
                @error('confirmation_name')
                    <p class="text-sm text-red-700">{{ $message }}</p>
                @enderror
                @error('delete_organization')
                    <p class="text-sm text-red-700">{{ $message }}</p>
                @enderror
                <button type="submit"
                        onclick="return confirm('Permanently delete this organization and all its tenant data? This cannot be undone.')"
                        class="bg-red-700 hover:bg-red-800 text-white rounded-lg px-4 py-2 font-semibold">
                    Permanently delete organization
                </button>
            </form>
        @endforeach
    </div>

    <div class="mt-4">{{ $organizations->links() }}</div>
</div>
@endsection
