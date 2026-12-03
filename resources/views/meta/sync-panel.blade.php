@if(in_array(auth()->user()->role, ['owner', 'admin'], true) && !empty($meta['form_id']) && !empty($org->meta_page_id))
    @php($syncStats = is_array($meta['lead_sync'] ?? null) ? $meta['lead_sync'] : [])
    <section class="mt-5 bg-white border rounded-xl p-6 space-y-3">
        <div class="flex flex-wrap items-start justify-between gap-3">
            <div>
                <h3 class="font-semibold text-lg">Historical Meta Lead Sync</h3>
                <p class="text-sm text-slate-500 mt-1">Import existing submissions from the selected Instant Form into this organization's CRM.</p>
            </div>
            @if(!empty($syncStats['has_more']))
                <span class="text-xs font-semibold rounded-full bg-amber-50 text-amber-800 px-3 py-1">More leads available</span>
            @else
                <span class="text-xs font-semibold rounded-full bg-slate-100 text-slate-700 px-3 py-1">Ready to sync</span>
            @endif
        </div>

        <div class="grid grid-cols-2 md:grid-cols-4 gap-3">
            <div class="rounded-lg bg-slate-50 p-3"><div class="text-xs text-slate-500">Last batch imported</div><div class="text-xl font-semibold">{{ (int) ($syncStats['imported'] ?? 0) }}</div></div>
            <div class="rounded-lg bg-slate-50 p-3"><div class="text-xs text-slate-500">Duplicates skipped</div><div class="text-xl font-semibold">{{ (int) ($syncStats['duplicates'] ?? 0) }}</div></div>
            <div class="rounded-lg bg-slate-50 p-3"><div class="text-xs text-slate-500">Failed records</div><div class="text-xl font-semibold">{{ (int) ($syncStats['failed'] ?? 0) }}</div></div>
            <div class="rounded-lg bg-slate-50 p-3"><div class="text-xs text-slate-500">Pages in last batch</div><div class="text-xl font-semibold">{{ (int) ($syncStats['pages'] ?? 0) }}</div></div>
        </div>

        @if(!empty($syncStats['last_sync_at']))
            <p class="text-xs text-slate-500">Last sync: {{ $syncStats['last_sync_at'] }}</p>
        @endif

        <form method="post" action="{{ route('meta.sync') }}" onsubmit="this.querySelector('button').disabled=true; this.querySelector('button').textContent='Syncing…';">
            @csrf
            <button type="submit" class="inline-flex items-center rounded-lg bg-blue-700 hover:bg-blue-800 text-white px-5 py-2.5 text-sm font-semibold">{{ !empty($syncStats['has_more']) ? 'Continue Meta Sync' : 'Sync Historical Leads' }}</button>
        </form>
        <p class="text-xs text-slate-500">Each batch checks up to 500 submissions. The next batch resumes from Meta's saved pagination cursor. Existing leads are skipped. Historical imports are marked not applicable for the one-time AI call and will not trigger AI calls, retries, or follow-up calls.</p>
    </section>
@endif
