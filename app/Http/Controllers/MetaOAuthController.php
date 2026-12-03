<?php

namespace App\Http\Controllers;

use App\Models\Organization;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;

class MetaOAuthController extends Controller
{
    /**
     * Return the authenticated tenant organization.
     * Platform administrators cannot connect Meta as a tenant.
     */
    private function tenantOrganization(Request $request): Organization
    {
        $user = $request->user();

        abort_unless(
            $user &&
            !$user->is_super_admin &&
            $user->org_id &&
            in_array($user->role, ['owner', 'admin'], true),
            403,
            'Only organization owners and admins can manage Meta integration.'
        );

        $org = $user->organization;

        abort_unless(
            $org && $org->is_active,
            403,
            'An active organization account is required.'
        );

        return $org;
    }

    private function graphBase(): string
    {
        return 'https://graph.facebook.com/' .
            config('services.meta.graph_version', 'v27.0');
    }

    /**
     * Start Meta OAuth and bind state to this user and organization.
     */
    public function redirectToMeta(Request $request)
    {
        $org = $this->tenantOrganization($request);

        $appId = config('services.meta.app_id');

        abort_if(
            !$appId || !config('services.meta.app_secret'),
            500,
            'Meta App ID and App Secret must be configured.'
        );

        $state = Str::random(64);

        $request->session()->put('meta_oauth_context', [
            'state' => $state,
            'user_id' => (int) $request->user()->id,
            'org_id' => (int) $org->id,
            'created_at' => time(),
        ]);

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
            config('services.meta.graph_version', 'v27.0') .
            '/dialog/oauth?' . $params
        );
    }

    /**
     * Exchange OAuth code and retrieve Pages accessible to this user.
     */
    public function callback(Request $request)
    {
        $org = $this->tenantOrganization($request);

        $context = $request->session()->pull('meta_oauth_context');

        $expected = is_array($context)
            ? (string) ($context['state'] ?? '')
            : '';

        $validContext =
            $expected !== '' &&
            hash_equals($expected, (string) $request->query('state')) &&
            (int) ($context['user_id'] ?? 0) === (int) $request->user()->id &&
            (int) ($context['org_id'] ?? 0) === (int) $org->id &&
            (int) ($context['created_at'] ?? 0) >= (time() - 900);

        abort_unless(
            $validContext,
            403,
            'Meta authorization session expired or did not match. Please connect again.'
        );

        if ($request->filled('error')) {
            return redirect()
                ->route('settings')
                ->withErrors([
                    'meta' => $request->query(
                        'error_description',
                        'Meta authorization was cancelled.'
                    ),
                ]);
        }

        $code = $request->query('code');

        abort_if(!$code, 400, 'Meta did not return an authorization code.');

        $appId = config('services.meta.app_id');
        $appSecret = config('services.meta.app_secret');
        $redirectUri = route('meta.callback');
        $base = $this->graphBase();

        // Exchange authorization code for a short-lived user token.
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
            502,
            'Meta did not return a short-lived access token.'
        );

        // Exchange for a long-lived user token.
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
            502,
            'Meta did not return a long-lived access token.'
        );

        // Discover Pages accessible to this user.
        // Use cursors rather than storing paging.next URLs, which may contain tokens.
        $pages = [];
        $after = null;
        $seenCursors = [];
        $maxPages = 10;

        for ($pageNumber = 0; $pageNumber < $maxPages; $pageNumber++) {
            $params = [
                'fields' => 'id,name,access_token,tasks',
                'limit' => 100,
                'access_token' => $longToken,
            ];

            if ($after) {
                $params['after'] = $after;
            }

            $response = Http::timeout(25)->get(
                $base . '/me/accounts',
                $params
            )->throw();

            $pageData = $response->json('data', []);

            foreach ($pageData as $page) {
                if (
                    !empty($page['id']) &&
                    !empty($page['access_token'])
                ) {
                    $pages[(string) $page['id']] = [
                        'id' => (string) $page['id'],
                        'name' => $page['name'] ?? (string) $page['id'],
                        'access_token' => $page['access_token'],
                        'tasks' => $page['tasks'] ?? [],
                    ];
                }
            }

            $nextAfter = $response->json('paging.cursors.after');

            if (
                !$response->json('paging.next') ||
                !$nextAfter ||
                isset($seenCursors[$nextAfter])
            ) {
                break;
            }

            $seenCursors[$nextAfter] = true;
            $after = $nextAfter;
        }

        $pages = array_values($pages);

        // Preserve existing settings and selected Page configuration.
        $cfg = is_array($org->meta_config)
            ? $org->meta_config
            : [];

        $cfg['user_access_token'] = $longToken;
        $cfg['pages'] = $pages;
        $cfg['connected_at'] = now()->toIso8601String();

        // The old global Business Portfolio ID is no longer used.
        unset($cfg['business_id']);

        $org->meta_config = $cfg;
        $org->save();

        return redirect()
            ->route('settings')
            ->with(
                'success',
                count($pages)
                    ? count($pages) . ' accessible Facebook Page(s) found. Select the Page for this organization.'
                    : 'Meta connected, but no accessible Pages with Page access tokens were returned. Check your Meta permissions and Page access.'
            );
    }

    /**
     * Select a Page, retrieve its forms, and subscribe it to leadgen.
     */
    public function selectPage(Request $request)
    {
        $org = $this->tenantOrganization($request);

        $request->validate([
            'page_id' => 'required|string|max:100',
        ]);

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

        // Check ownership BEFORE making any Meta API calls.
        $assigned = Organization::where('meta_page_id', $pageId)
            ->where('id', '!=', $org->id)
            ->exists();

        abort_if(
            $assigned,
            409,
            'This Facebook Page is already assigned to another CRM organization.'
        );

        $base = $this->graphBase();

        // Retrieve forms for the selected Page.
        $formsResponse = Http::timeout(25)->get(
            $base . '/' . $pageId . '/leadgen_forms',
            [
                'fields' => 'id,name,status,created_time',
                'limit' => 100,
                'access_token' => $pageToken,
            ]
        )->throw();

        $forms = $formsResponse->json('data', []);

        // Subscribe this Page to leadgen notifications.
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

        $oldPageId = (string) ($cfg['page_id'] ?? '');
        $oldFormId = $oldPageId === $pageId
            ? ($cfg['form_id'] ?? null)
            : null;

        $cfg = array_merge($cfg, [
            'page_id' => $pageId,
            'page_name' => $matched['name'] ?? $pageId,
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
            unset($cfg['form_id'], $cfg['form_name'], $cfg['lead_sync']);
        }

        $org->meta_config = $cfg;
        $org->meta_page_id = $pageId;

        try {
            $org->save();
        } catch (QueryException $e) {
            // The unique index protects against simultaneous Page claims.
            $owner = Organization::where('meta_page_id', $pageId)
                ->where('id', '!=', $org->id)
                ->exists();

            if ($owner) {
                return redirect()
                    ->route('settings')
                    ->withErrors([
                        'meta' => 'This Facebook Page was assigned to another organization while you were connecting. No duplicate assignment was saved.',
                    ]);
            }

            throw $e;
        }

        return redirect()
            ->route('settings')
            ->with(
                'success',
                'Facebook Page connected, Lead Forms loaded, and leadgen webhook subscription confirmed.'
            );
    }

    /**
     * Select a Lead Form belonging to the connected Page.
     */
    public function selectForm(Request $request)
    {
        $org = $this->tenantOrganization($request);

        $request->validate([
            'form_id' => 'required|string|max:100',
        ]);

        $cfg = is_array($org->meta_config)
            ? $org->meta_config
            : [];

        abort_unless(
            !empty($cfg['page_id']) &&
            (string) $org->meta_page_id === (string) $cfg['page_id'],
            422,
            'Connect a Facebook Page before selecting a Lead Form.'
        );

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

        if ((string) ($cfg['form_id'] ?? '') !== $newFormId) {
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
        $org = $this->tenantOrganization($request);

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
