<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Login | Digilytixs CRM</title>
    <script src="https://cdn.tailwindcss.com"></script>
</head>
<body class="min-h-screen bg-slate-950 flex items-center justify-center p-5">
    <form method="post" action="/login" class="bg-white w-full max-w-md p-8 rounded-2xl shadow-xl">
        @csrf

        <div class="text-2xl font-bold mb-2">
            DIGILYTIXS <span class="text-blue-600">CRM</span>
        </div>

        <p class="text-slate-500 mb-6">Sign in to your workspace</p>

        @if (session('status'))
            <p class="text-blue-700 bg-blue-50 rounded-lg p-3 mb-3">
                {{ session('status') }}
            </p>
        @endif

        @if ($errors->any())
            <p class="text-red-600 mb-3">{{ $errors->first() }}</p>
        @endif

        <label class="block text-sm mb-1">Email</label>
        <input
            name="email"
            type="email"
            required
            class="w-full border rounded-lg p-3 mb-4"
            value="{{ old('email') }}"
        >

        <label class="block text-sm mb-1">Password</label>
        <input
            name="password"
            type="password"
            required
            class="w-full border rounded-lg p-3 mb-5"
        >

        <div class="text-right -mt-2 mb-5">
            <a href="{{ route('password.request') }}" class="text-sm text-blue-700 hover:underline">
                Forgot password?
            </a>
        </div>

        <button class="w-full bg-blue-700 text-white rounded-lg p-3 font-semibold">
            Sign in
        </button>
    </form>
</body>
</html>
