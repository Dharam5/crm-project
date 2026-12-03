<?php

namespace App\Jobs;

use App\Models\Organization;
use App\Models\WhatsappConversation;
use App\Services\GeminiService;
use App\Services\WhatsappCloudService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class GenerateWhatsappAiReply implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries   = 1;
    public int $timeout = 45;

    public function __construct(
        public int $orgId,
        public int $conversationId
    ) {
        $this->onQueue('default');
    }

    public function handle(GeminiService $gemini, WhatsappCloudService $wa): void
    {
        $org  = Organization::find($this->orgId);
        $conv = WhatsappConversation::where('org_id', $this->orgId)
            ->with(['messages' => fn ($q) => $q->latest()->limit(14)])
            ->find($this->conversationId);

        if (!$org || !$conv || !$conv->ai_enabled) {
            return;
        }

        // Check Gemini is configured
        $gemCfg = is_array($org->gemini_config) ? $org->gemini_config : [];
        if (empty($gemCfg['api_key'])) {
            Log::info('WhatsApp AI reply skipped — Gemini API key not configured.', ['org_id' => $org->id]);
            return;
        }

        // Only reply within 24-hour window
        if (!$conv->last_customer_message_at || $conv->last_customer_message_at->lt(now()->subHours(24))) {
            return;
        }

        // Build message history for Gemini
        $history = $conv->messages
            ->sortBy('created_at')
            ->map(fn ($m) => [
                'direction' => $m->direction,
                'body'      => (string) ($m->body ?? ''),
            ])
            ->filter(fn ($m) => $m['body'] !== '')
            ->values()
            ->all();

        if (!$history) {
            return;
        }

        $waCfg      = is_array($org->whatsapp_config) ? $org->whatsapp_config : [];
        $systemPrompt = $waCfg['ai_system_prompt'] ?? '';

        try {
            $reply = $gemini->generateWhatsAppReply($org, $history, $systemPrompt);

            if (empty($reply)) {
                return;
            }

            $wa->sendText($org, $conv, $reply, null);
            $conv->update(['last_message_at' => now()]);

        } catch (\Throwable $e) {
            Log::warning('WhatsApp Gemini AI reply failed', [
                'org_id'          => $org->id,
                'conversation_id' => $conv->id,
                'error'           => $e->getMessage(),
            ]);
        }
    }
}
