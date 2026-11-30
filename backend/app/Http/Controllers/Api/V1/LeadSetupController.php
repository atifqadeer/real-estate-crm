<?php
namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Lead;
use App\Models\Organization;
use App\Models\SocialAccount;
use App\Models\SocialAccountLog;
use App\Models\SocialWebhookSubscription;
use App\Services\Leads\LeadIngestionService;
use App\Services\Meta\MetaGraphClient;
use App\Services\PlatformSettings;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Lead Setup wizard data (Phase 9): one status call that tells the user,
 * in plain terms, exactly what is done and what is left to start grabbing
 * leads — Meta app keys, Page connection, leadgen subscription, webhook
 * reachability — plus a one-click test lead through the real pipeline.
 */
class LeadSetupController extends Controller
{
    public function status(Request $request, Organization $organization, MetaGraphClient $graph, PlatformSettings $settings)
    {
        abort_unless($request->user()->can('leads.view'), 403);
        $isAgencyStaff = (bool) ($request->user()->is_agency_staff ?? false);

        // The verify token is invented by the CRM, not by Meta. Generate one
        // on first view (agency staff only) so there is always a value to
        // copy into the Meta app — nobody has to invent or hunt for it.
        $verifyToken = $settings->get('meta_webhook_verify_token');
        if ($isAgencyStaff && ($verifyToken === null || $verifyToken === '')) {
            $verifyToken = Str::random(48);
            $settings->set('meta_webhook_verify_token', $verifyToken);
        }

        $pages = SocialAccount::where('organization_id', $organization->id)
            ->whereHas('platform', fn ($q) => $q->where('key', 'facebook'))
            ->orderBy('display_name')
            ->get()
            ->map(fn (SocialAccount $a) => [
                'id' => $a->id,
                'display_name' => $a->display_name,
                'status' => $a->status,
                'leads_subscribed' => $this->leadsSubscribed($a),
            ])->all();

        $appUrl = (string) config('app.url');
        $host = parse_url($appUrl, PHP_URL_HOST) ?: '';
        $scheme = parse_url($appUrl, PHP_URL_SCHEME) ?: '';
        $appUrlPublic = $scheme === 'https' && !in_array($host, ['localhost', '127.0.0.1', '::1'], true);

        $metaLeadCount = Lead::where('organization_id', $organization->id)
            ->whereHas('source', fn ($q) => $q->where('key', 'meta_lead_ads'))
            ->count();
        $lastLead = Lead::where('organization_id', $organization->id)->latest('created_at')->first();

        return response()->json(['data' => [
            'meta_configured' => $graph->configured(),
            'can_manage_platform' => $isAgencyStaff,
            'redirect_uri' => (string) config('services.meta.redirect'),
            'webhook_url' => url('/api/v1/webhooks/meta'),
            // Only agency staff ever see the token value; everyone else just
            // needs to know whether one exists.
            'webhook_verify_token' => $isAgencyStaff ? $verifyToken : null,
            'webhook_verify_token_set' => $verifyToken !== null && $verifyToken !== '',
            'app_url' => $appUrl,
            'app_url_public' => $appUrlPublic,
            'pages' => $pages,
            'meta_lead_count' => $metaLeadCount,
            'last_lead_at' => $lastLead?->created_at?->toIso8601String(),
        ]]);
    }

    /** Send one clearly-labelled test lead through the real ingestion pipeline. */
    public function testLead(Request $request, Organization $organization, LeadIngestionService $ingestion)
    {
        abort_unless($request->user()->can('leads.create'), 403);
        $result = $ingestion->ingest($organization, [
            'full_name' => 'Test Lead (Lead Setup check)',
            'email' => 'test-lead@lead-setup.example',
            'phone' => '+92 300 0000000',
            'message' => 'This test lead was created from the Lead Setup page to prove leads can flow in. It is safe to delete.',
        ], 'webhook', $request->user(), ['test' => true, 'origin' => 'lead_setup']);
        return response()->json(['data' => [
            'message' => 'Test lead sent through the pipeline — check your Leads list. You can delete it any time.',
            'lead_id' => $result['lead']->id ?? null,
        ]]);
    }

    private function leadsSubscribed(SocialAccount $account): bool
    {
        $sub = SocialWebhookSubscription::where('social_account_id', $account->id)
            ->where('object_type', 'page')
            ->latest('id')
            ->first();
        if ($sub) {
            return $sub->status === 'active' && in_array('leadgen', (array) $sub->fields, true);
        }
        // Pages subscribed before subscription rows were tracked: the
        // account log event is the record.
        return SocialAccountLog::where('social_account_id', $account->id)
            ->where('event', 'leads_subscribed')
            ->exists();
    }
}
