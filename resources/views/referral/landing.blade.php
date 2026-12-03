<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>You've been referred — {{ $org->name ?? 'Register Your Interest' }}</title>
<script src="https://cdn.tailwindcss.com/3.4.17"></script>
</head>
<body class="bg-slate-50 min-h-screen flex items-center justify-center p-4">
<div class="bg-white rounded-2xl shadow-lg max-w-md w-full p-8">
    <div class="text-center mb-6">
        <div class="text-4xl mb-3">🎁</div>
        <h1 class="text-2xl font-bold">You've been referred!</h1>
        <p class="text-slate-500 mt-2 text-sm">{{ $org->name ?? 'We' }} has a special offer for you. Fill in your details to claim it.</p>
        @if($program)
        <div class="mt-3 inline-block bg-green-50 border border-green-200 text-green-800 text-sm font-semibold px-4 py-2 rounded-full">
            {{ $program->reward_type === 'fixed' ? '₹' . number_format($program->reward_value) . ' Reward' : $program->reward_value . '% Benefit' }}
        </div>
        @endif
    </div>

    <form method="post" action="/r/{{ $code }}" class="space-y-4">
        @csrf
        <div>
            <label class="text-sm font-medium text-slate-700">Your full name *</label>
            <input name="name" required placeholder="Enter your name" class="mt-1 w-full border rounded-xl px-4 py-3 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500">
        </div>
        <div>
            <label class="text-sm font-medium text-slate-700">Mobile number *</label>
            <input name="phone" required type="tel" placeholder="+91 XXXXX XXXXX" class="mt-1 w-full border rounded-xl px-4 py-3 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500">
        </div>
        <div>
            <label class="text-sm font-medium text-slate-700">Email (optional)</label>
            <input name="email" type="email" placeholder="your@email.com" class="mt-1 w-full border rounded-xl px-4 py-3 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500">
        </div>
        <label class="flex items-start gap-3 text-xs text-slate-600 leading-relaxed">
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

        <button class="w-full bg-blue-700 text-white rounded-xl py-3 font-semibold text-sm">Register My Interest →</button>
    </form>

    <p class="text-xs text-slate-400 text-center mt-5">
        Your information is safe and will only be used to contact you about this offer.
        We won't share it with third parties.
    </p>
</div>
</body>
</html>
