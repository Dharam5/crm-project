<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <title>Forgot Password | Digilytixs CRM</title>
    <script src="https://cdn.tailwindcss.com"></script>
</head>
<body class="min-h-screen bg-slate-950 flex items-center justify-center p-5">
    <form method="post" action="{{ route('password.email') }}"
          class="bg-white w-full max-w-md p-8 rounded-2xl shadow-xl">
        @csrf
        <div class="text-2xl font-bold mb-2">DIGILYTIXS <span class="text-blue-600">CRM</span></div>
        <h1 class="text-xl font-semibold mb-2">Forgot your password?</h1>
        <p class="text-slate-500 mb-6">Enter your account email address to request password reset instructions.</p>

        @if(session('status'))
            <p class="text-blue-700 bg-blue-50 rounded-lg p-3 mb-4">{{ session('status') }}</p>
        @endif

        @if($errors->any())
            <p class="text-red-600 mb-3">{{ $errors->first() }}</p>
        @endif

        <label class="block text-sm mb-1" for="email">Email</label>
        <input id="email" name="email" type="email" required maxlength="190"
               autocomplete="email" value="{{ old('email') }}"
               class="w-full border rounded-lg p-3 mb-5">

        <button class="w-full bg-blue-700 text-white rounded-lg p-3 font-semibold">
            Request password reset
        </button>

        <p class="text-center mt-5">
            <a href="{{ route('login') }}" class="text-blue-700 hover:underline">Back to sign in</a>
        </p>
    </form>
</body>
</html>
