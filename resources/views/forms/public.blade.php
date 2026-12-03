<!doctype html>
<html>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <script src="https://cdn.tailwindcss.com"></script>
    <title>{{ $form->title }}</title>
</head>
<body class="bg-slate-100 min-h-screen flex items-center justify-center p-5">
    <form method="POST" action="{{ url()->current() }}" class="bg-white rounded-2xl shadow p-8 w-full max-w-lg">
        @csrf
        <h1 class="text-2xl font-bold">{{ $form->title }}</h1>
        <p class="text-slate-500 my-2">{{ $form->description }}</p>

        @if($errors->any())
            <p class="text-red-600">{{ $errors->first() }}</p>
        @endif

        @foreach(['name'=>'Full name','phone'=>'Phone number','email'=>'Email address'] as $k=>$label)
            <label class="block text-sm mt-4">
                {{ $label }}
                <input name="{{ $k }}" value="{{ old($k) }}" class="mt-1 w-full border rounded-lg p-3" {{ $k !== 'email' ? 'required' : '' }}>
            </label>
        @endforeach

        <label class="flex items-start gap-3 mt-5 text-sm text-slate-700">
            <input type="checkbox" name="phone_call_consent" value="1" class="mt-1">
            <span>
                I agree to receive automated and promotional voice calls about this enquiry.
                This consent is optional and is not required to submit the enquiry.
                I may withdraw my consent at any time.
            </span>
        </label>


        <label class="flex items-start gap-3 mt-4 text-sm text-slate-700">
            <input type="checkbox" name="whatsapp_consent" value="1" class="mt-1">
            <span>
                I agree to receive WhatsApp messages about my enquiry, project updates and offers.
                This consent is optional and not required to submit the form.
                I can withdraw consent anytime by replying STOP.
            </span>
        </label>

        <button class="mt-6 w-full bg-blue-700 text-white rounded-lg p-3">Submit</button>
    </form>
</body>
</html>
