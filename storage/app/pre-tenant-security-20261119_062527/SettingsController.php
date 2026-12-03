<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;

class SettingsController extends Controller
{
    public function index()
    {
        return view('settings.index', ['org' => auth()->user()->organization]);
    }

    public function updateDograh(Request $r)
    {
        abort_unless(in_array($r->user()->role, ['owner', 'admin'], true), 403);
        $data = $r->validate([
            'api_key'              => 'nullable|string',
            'webhook_secret'       => 'nullable|string',
            'base_url'             => 'nullable|url',
            'default_agent_id'     => 'nullable|string',
            'caller_id'            => 'nullable|string',
            'calling_hours_start'  => 'nullable|date_format:H:i',
            'calling_hours_end'    => 'nullable|date_format:H:i',
            'cooldown_minutes'     => 'nullable|integer|min:0|max:1440',
            'max_concurrent'       => 'nullable|integer|min:1|max:20',
            'calling_timezone'     => 'nullable|timezone',
        ]);

        $org = $r->user()->organization;
        $org->dograh_config = array_merge($org->dograh_config ?? [], $data);
        $org->save();

        return back()->with('success', 'Dograh settings saved.');
    }

    // ── NEW: Save Gemini API key ───────────────────────────────────────
    public function updateGemini(Request $r)
    {
        abort_unless(in_array($r->user()->role, ['owner', 'admin'], true), 403);

        $data = $r->validate([
            'api_key' => 'nullable|string|max:200',
            'model'   => 'nullable|string|max:100',
        ]);

        $org = $r->user()->organization;

        // Merge (keep existing key if new field is blank)
        $existing = is_array($org->gemini_config) ? $org->gemini_config : [];
        if (!empty($data['api_key'])) {
            $existing['api_key'] = $data['api_key'];
        }
        if (!empty($data['model'])) {
            $existing['model'] = $data['model'];
        }

        $org->gemini_config = $existing;
        $org->save();

        return back()->with('success', 'Gemini API key saved. AI features are now active.');
    }

    public function updateMeta(Request $r)
    {
        abort_unless(in_array($r->user()->role, ['owner', 'admin'], true), 403);
        $data = $r->validate([
            'page_id'      => 'nullable|string',
            'access_token' => 'nullable|string',
            'form_id'      => 'nullable|string',
        ]);
        $org = $r->user()->organization;
        $org->meta_page_id  = $data['page_id'] ?? $org->meta_page_id;
        $org->meta_config   = array_merge($org->meta_config ?? [], $data);
        $org->save();
        return back()->with('success', 'Meta settings saved.');
    }
}
