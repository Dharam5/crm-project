<?php

namespace App\Jobs;

use App\Models\Organization;
use App\Models\WhatsappConversation;
use App\Models\WhatsappMessage;
use App\Services\GeminiService;
use App\Services\WhatsappCloudService;
use App\Services\OrganizationEntitlementService;
use App\Services\WhatsappPhoneNumberService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class GenerateWhatsappAiReply implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;
    public int $timeout = 45;

    public function __construct(
        public int $orgId,
        public int $conversationId,
        public int $inboundMessageId
    ) {
        $this->onQueue('default');
    }

    public function handle(GeminiService $gemini, WhatsappCloudService $wa): void
    {
        $org = Organization::find($this->orgId);

        $conv = WhatsappConversation::where('org_id', $this->orgId)
            ->find($this->conversationId);

        $message = WhatsappMessage::where('org_id', $this->orgId)
            ->where('conversation_id', $this->conversationId)
            ->where('direction', 'inbound')
            ->find($this->inboundMessageId);

        if (!$org || !$conv || !$message ||
            !$conv->ai_enabled || !$conv->customer_opted_in) {
            return;
        }

        $entitlements = app(OrganizationEntitlementService::class);

        if (
            !$entitlements->allows($org, 'whatsapp_ai_replies') ||
            !$entitlements->allowsWhatsApp($org)
        ) {
            return;
        }

        $verifiedConsent = app(WhatsappPhoneNumberService::class)
            ->hasVerifiedWhatsAppIdConsent((int) $org->id, (string) $conv->wa_id);

        if (!$verifiedConsent) {
            return;
        }

        $gemCfg = is_array($org->gemini_config) ? $org->gemini_config : [];

        if (empty($gemCfg['api_key'])) {
            return;
        }

        if (!$message->sent_at || $message->sent_at->lt(now()->subHours(24))) {
            return;
        }

        // Atomic per-inbound-message claim. Only one job can claim it.
        $claimed = DB::table('whatsapp_messages')
            ->where('id', $this->inboundMessageId)
            ->where('org_id', $this->orgId)
            ->where('conversation_id', $this->conversationId)
            ->where('direction', 'inbound')
            ->whereNull('ai_reply_status')
            ->update([
                'ai_reply_status' => 'processing',
                'updated_at' => now(),
            ]);

        if ($claimed !== 1) {
            return;
        }

        try {
            $history = WhatsappMessage::where('org_id', $this->orgId)
                ->where('conversation_id', $this->conversationId)
                ->where('id', '<=', $this->inboundMessageId)
                ->whereNotNull('body')
                ->where('body', '<>', '')
                ->orderByDesc('id')
                ->limit(14)
                ->get()
                ->sortBy('id')
                ->map(fn ($m) => [
                    'direction' => $m->direction,
                    'body' => (string) $m->body,
                ])
                ->values()
                ->all();

            if (!$history) {
                $this->setStatus('skipped');
                return;
            }

            $waCfg = is_array($org->whatsapp_config) ? $org->whatsapp_config : [];
            $systemPrompt = $waCfg['ai_system_prompt'] ?? '';

            $reply = $gemini->generateWhatsAppReply($org, $history, $systemPrompt);

            if (empty($reply)) {
                $this->setStatus('skipped');
                return;
            }

            if (
                !$entitlements->allows($org, 'whatsapp_ai_replies') ||
                !$entitlements->allowsWhatsApp($org)
            ) {
                $this->setStatus('skipped');
                return;
            }

            $wa->sendText($org, $conv, $reply, null, true);

            $this->setStatus('sent');

            $conv->update(['last_message_at' => now()]);

        } catch (\Throwable $e) {
            // Never retry an ambiguous provider send.
            $this->setStatus('failed');

            Log::warning('WhatsApp Gemini AI reply failed.', [
                'org_id' => $this->orgId,
                'conversation_id' => $this->conversationId,
                'inbound_message_id' => $this->inboundMessageId,
                'error' => get_class($e),
            ]);
        }
    }

    private function setStatus(string $status): void
    {
        DB::table('whatsapp_messages')
            ->where('id', $this->inboundMessageId)
            ->where('org_id', $this->orgId)
            ->where('conversation_id', $this->conversationId)
            ->where('ai_reply_status', 'processing')
            ->update([
                'ai_reply_status' => $status,
                'updated_at' => now(),
            ]);
    }
}
