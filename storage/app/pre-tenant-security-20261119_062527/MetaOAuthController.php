<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class MetaOAuthController extends Controller
{
    private function admin(Request $request): void
    {
        abort_unless(
            $request->user() &&
            (
                $request->user()->is_super_admin ||
                $request->user()->org_id
            ),
            403,
            'Access denied.'
        );
    }

    /**
     * Redirect user to Meta OAuth authorization.
     */
    public function redirectToMeta(Request $request)
    {
        $this->admin($request);

        $appId = config('services.meta.app_id');

        abort_if(
            !$appId || !config('services.meta.app_secret'),
            500,
            'Meta App ID and App Secret must be configured in .env.'
        );

        $state = Str::random(64);

        $request->session()->put('meta_oauth_state', $state);

        $scopes = implode(',', [
            'pages_show_list',
            'pages_read_engagement',
            'leads_retrieval',
            'pages_manage_metadata',
            'pages_manage_ads',
            'ads_management',
            'business_management',
        ]);

        $params = http_build_query([
            'client_id' => $appId,
            'redirect_uri' => route('meta.callback'),
            'state' => $state,
            'scope' => $scopes,
            'response_type' => 'code',
        ]);

        return redirect(
            'https://www.facebook.com/' .
            config('services.meta.graph_version') .
            '/dialog/oauth?' . $params
        );
    }

    /**
     * Handle Meta OAuth callback.
     */
    public function callback(Request $request)
    {
        $this->admin($request);

        $expected = (string) $request->session()->pull(
            'meta_oauth_state'
        );

        abort_if(
            !$expected ||
            !hash_equals(
                $expected,
                (string) $request->query('state')
            ),
            403,
            'Meta authorization state did not match. Please connect again.'
        );

        if ($request->filled('error')) {
            return redirect()
                ->route('settings')
                ->withErrors([
                    'meta' => $request->query(
                        'error_description',
                        'Meta authorization was cancelled.'
                    )
                ]);
        }

        $code = $request->query('code');

        abort_if(
            !$code,
            400,
            'Meta did not return an authorization code.'
        );

        $businessId = config('services.meta.business_id');

        abort_if(
            !$businessId,
            500,
            'META_BUSINESS_ID is missing from the environment configuration.'
        );

        $base = 'https://graph.facebook.com/' .
            config('services.meta.graph_version');

        $appId = config('services.meta.app_id');
        $appSecret = config('services.meta.app_secret');
        $redirectUri = route('meta.callback');

        // Exchange authorization code for short-lived user token.
        $shortResponse = Http::timeout(25)->get(
            $base . '/oauth/access_token',
            [
                'client_id' => $appId,
                'client_secret' => $appSecret,
                'redirect_uri' => $redirectUri,
                'code' => $code,
            ]
        )->throw();

        $shortToken = $shortResponse->json('access_token');

        abort_if(
            !$shortToken,
            500,
            'Meta did not return a short-lived access token.'
        );

        // Exchange short-lived token for long-lived user token.
        $longResponse = Http::timeout(25)->get(
            $base . '/oauth/access_token',
            [
                'grant_type' => 'fb_exchange_token',
                'client_id' => $appId,
                'client_secret' => $appSecret,
                'fb_exchange_token' => $shortToken,
            ]
        )->throw();

        $longToken = $longResponse->json('access_token');

        abort_if(
            !$longToken,
            500,
            'Meta did not return a long-lived access token.'
        );

        // Retrieve Pages belonging to the connected Business Portfolio.
        $pagesResponse = Http::timeout(25)->get(
            $base . '/' . $businessId . '/owned_pages',
            [
                'fields' => 'id,name,access_token,tasks',
                'limit' => 100,
                'access_token' => $longToken,
            ]
        )->throw();

        $pages = $pagesResponse->json('data', []);

        // Keep Pages that have valid IDs and Page access tokens.
        $pages = collect($pages)
            ->filter(function ($page) {
                return !empty($page['id']) &&
                    !empty($page['access_token']);
            })
            ->values()
            ->all();

        $org = $request->user()->organization;

        abort_unless(
            $org,
            403,
            'Your user is not attached to an organization.'
        );

        // Preserve existing organization Meta settings.
        $cfg = is_array($org->meta_config)
            ? $org->meta_config
            : [];

        $cfg = array_merge($cfg, [
            'user_access_token' => $longToken,
            'business_id' => $businessId,
            'pages' => $pages,
            'connected_at' => now()->toIso8601String(),
        ]);

        $org->meta_config = $cfg;
        $org->save();

        return redirect()
            ->route('settings')
            ->with(
                'success',
                count($pages)
                    ? 'Meta connected successfully. Select the Parampara Homes Facebook Page.'
                    : 'Meta connected, but no accessible Pages with Page tokens were returned.'
            );
    }

    /**
     * Select Facebook Page, retrieve its Lead Forms,
     * and subscribe the Page to leadgen webhook notifications.
     */
    public function selectPage(Request $request)
    {
        $this->admin($request);

        $request->validate([
            'page_id' => 'required|string|max:100',
        ]);

        $org = $request->user()->organization;

        abort_unless(
            $org,
            403,
            'Your user is not attached to an organization.'
        );

        $cfg = is_array($org->meta_config)
            ? $org->meta_config
            : [];

        $pages = $cfg['pages'] ?? [];

        $matched = collect($pages)->first(
            fn ($page) =>
                (string) ($page['id'] ?? '') ===
                (string) $request->input('page_id')
        );

        abort_unless(
            $matched,
            422,
            'Selected Facebook Page was not found. Reconnect Meta and try again.'
        );

        $pageId = (string) $matched['id'];
        $pageToken = $matched['access_token'] ?? null;

        abort_if(
            !$pageToken,
            422,
            'No Page access token is available. Reconnect Meta.'
        );

        $base = 'https://graph.facebook.com/' .
            config('services.meta.graph_version');

        // Retrieve Lead Forms belonging to the selected Page.
        $formsResponse = Http::timeout(25)->get(
            $base . '/' . $pageId . '/leadgen_forms',
            [
                'fields' => 'id,name,status,created_time',
                'limit' => 100,
                'access_token' => $pageToken,
            ]
        )->throw();

        $forms = $formsResponse->json('data', []);

        // Subscribe the selected Facebook Page to leadgen notifications.
        $subscriptionResponse = Http::timeout(25)
            ->asForm()
            ->post(
                $base . '/' . $pageId . '/subscribed_apps',
                [
                    'subscribed_fields' => 'leadgen',
                    'access_token' => $pageToken,
                ]
            )
            ->throw();

        abort_unless(
            $subscriptionResponse->json('success') === true,
            502,
            'Meta did not confirm the Page leadgen webhook subscription.'
        );

        // Keep an existing form only if it belongs to this Page.
        $oldPageId = (string) ($cfg['page_id'] ?? '');
        $oldFormId = $oldPageId === $pageId
            ? ($cfg['form_id'] ?? null)
            : null;

        $cfg = array_merge($cfg, [
            'page_id' => $pageId,
            'page_name' => $matched['name'] ?? $pageId,

            // Both keys are maintained for compatibility.
            'page_access_token' => $pageToken,
            'access_token' => $pageToken,

            'selected_page' => [
                'id' => $pageId,
                'name' => $matched['name'] ?? $pageId,
            ],

            'forms' => $forms,

            'leadgen_subscribed' => true,
            'leadgen_subscribed_at' => now()->toIso8601String(),
        ]);

        if (
            !$oldFormId ||
            !collect($forms)->contains(
                fn ($form) =>
                    (string) ($form['id'] ?? '') ===
                    (string) $oldFormId
            )
        ) {
            unset($cfg['form_id'], $cfg['form_name']);
        }

        $org->meta_config = $cfg;
        $org->meta_page_id = $pageId;
        $org->save();

        return redirect()
            ->route('settings')
            ->with(
                'success',
                'Facebook Page connected, Lead Forms loaded, and leadgen webhook subscription confirmed.'
            );
    }

    /**
     * Select a Lead Form belonging to the connected Facebook Page.
     */
    public function selectForm(Request $request)
    {
        $this->admin($request);

        $request->validate([
            'form_id' => 'required|string|max:100',
        ]);

        $org = $request->user()->organization;

        abort_unless(
            $org,
            403,
            'Your user is not attached to an organization.'
        );

        $cfg = is_array($org->meta_config)
            ? $org->meta_config
            : [];

        $forms = $cfg['forms'] ?? [];

        $matched = collect($forms)->first(
            fn ($form) =>
                (string) ($form['id'] ?? '') ===
                (string) $request->input('form_id')
        );

        abort_unless(
            $matched,
            422,
            'Selected Lead Form was not found in the connected Page forms.'
        );

        $newFormId = (string) $matched['id'];

        // A different form must start a fresh historical sync.
        if (($cfg['form_id'] ?? null) !== $newFormId) {
            unset($cfg['lead_sync']);
        }

        $cfg['form_id'] = $newFormId;
        $cfg['form_name'] = $matched['name'] ?? $matched['id'];

        $org->meta_config = $cfg;
        $org->save();

        return redirect()
            ->route('settings')
            ->with(
                'success',
                'Lead Form connected successfully. New submissions from this form can now be imported.'
            );
    }

    /**
     * Disconnect Meta without deleting existing CRM leads.
     */
    public function disconnect(Request $request)
    {
        $this->admin($request);

        $org = $request->user()->organization;

        abort_unless(
            $org,
            403,
            'Your user is not attached to an organization.'
        );

        $org->meta_config = [];
        $org->meta_page_id = null;
        $org->save();

        return redirect()
            ->route('settings')
            ->with(
                'success',
                'Meta account disconnected. Existing CRM leads were not deleted.'
            );
    }
}
