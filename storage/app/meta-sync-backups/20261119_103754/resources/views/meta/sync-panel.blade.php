@if(in_array(auth()->user()->role, ['owner', 'admin'], true) && !empty($meta['form_id']) && !empty($org->meta_page_id))
@php($syncStats = $meta['lead_sync'] ?? [])
<section class="bg-white border rounded-xl p-5 space-y-3 lg:col-span-2">
    <div class="flex flex-col md:flex-row md:items-center md:justify-between gap-3">
        <div>
            <h2 class="font-semibold text-lg">Meta Lead Sync</h2>
            <p class="text-sm text-slate-500 mt-1">Import existing leads from the selected Meta Instant Form. Existing leads are skipped automatically; campaign and ad attribution are retained.</p>
        </div>
        <form method="post" action="{{ route('meta.sync') }}" onsubmit="return confirm('Fetch existing leads from the selected Meta form and import only missing leads?');">
            @csrf
            <button type="submit" class="rounded-lg bg-blue-700 hover:bg-blue-800 text-white font-medium px-5 py-2.5">Sync Meta Leads Now</button>
        </form>
    </div>
    <div class="grid grid-cols-2 md:grid-cols-4 gap-3">
        <div class="rounded-lg bg-slate-50 p-3"><div class="text-xs text-slate-500">Last checked</div><div class="font-semibold text-sm mt-1">{{ !empty($syncStats['last_sync_at']) ? \Illuminate\Support\Carbon::parse($syncStats['last_sync_at'])->timezone(config('app.timezone'))->format('d M Y, h:i A') : 'Never' }}</div></div>
        <div class="rounded-lg bg-slate-50 p-3"><div class="text-xs text-slate-500">Imported last sync</div><div class="font-semibold text-xl mt-1">{{ $syncStats['last_sync_imported'] ?? 0 }}</div></div>
        <div class="rounded-lg bg-slate-50 p-3"><div class="text-xs text-slate-500">Duplicates skipped</div><div class="font-semibold text-xl mt-1">{{ $syncStats['last_sync_duplicates'] ?? 0 }}</div></div>
        <div class="rounded-lg bg-slate-50 p-3"><div class="text-xs text-slate-500">Errors last sync</div><div class="font-semibold text-xl mt-1">{{ $syncStats['last_sync_failed'] ?? 0 }}</div></div>
    </div>
    <p class="text-xs text-slate-500">Historical backfilled leads are marked as not applicable for the one-time AI call queue. This sync does not trigger AI calls, redials, or follow-up calls. Each run checks up to 500 leads; run it again to continue if the limit is reached.</p>
</section>
@endif
