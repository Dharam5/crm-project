<?php

namespace App\Services;

use App\Models\Lead;
use App\Models\Organization;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class GeminiService
{
    private const API_BASE = 'https://generativelanguage.googleapis.com/v1beta/models';
    private const DEFAULT_MODEL = 'gemini-2.0-flash';

    // ── Core API call ──────────────────────────────────────────────────
    private function generate(string $apiKey, string $prompt, int $maxTokens = 800, ?string $systemInstruction = null): string
    {
        $model = self::DEFAULT_MODEL;
        $url   = self::API_BASE . "/{$model}:generateContent?key={$apiKey}";

        $body = [
            'contents' => [
                ['role' => 'user', 'parts' => [['text' => $prompt]]],
            ],
            'generationConfig' => [
                'temperature'     => 0.3,
                'maxOutputTokens' => $maxTokens,
            ],
        ];

        if ($systemInstruction) {
            $body['systemInstruction'] = ['parts' => [['text' => $systemInstruction]]];
        }

        $response = Http::timeout(30)->post($url, $body);

        if (!$response->successful()) {
            Log::warning('Gemini API error', [
                'status'  => $response->status(),
                'body'    => $response->body(),
            ]);
            throw new \RuntimeException('Gemini API error: ' . ($response->json('error.message') ?? $response->body()));
        }

        return trim((string) ($response->json('candidates.0.content.parts.0.text') ?? ''));
    }

    // ── 1. AI Voice Call Script (for Dograh) ──────────────────────────
    public function generateCallScript(Organization $org, Lead $lead): string
    {
        $apiKey = $this->resolveKey($org);

        $orgName    = $org->name ?? 'our company';
        $leadName   = $lead->name ?? 'there';
        $source     = str_replace('_', ' ', $lead->source ?? 'an advertisement');
        $property   = $lead->property_requirement ?? null;
        $timeframe  = $lead->buying_timeframe ?? null;
        $city       = $lead->location_city ?? null;

        $context = collect([
            $property  ? "Property interest: {$property}" : null,
            $timeframe ? "Buying timeframe: {$timeframe}" : null,
            $city      ? "City: {$city}" : null,
        ])->filter()->implode("\n");

        $prompt = <<<PROMPT
You are writing a 60-second outbound voice call script for an AI voice agent calling a real estate lead in India.

Organization: {$orgName}
Lead name: {$leadName}
Lead source: {$source}
{$context}

Rules:
- Write ONLY the spoken script — no stage directions, no headers, no asterisks.
- Greet warmly by first name.
- Mention the ad/inquiry they made.
- Ask one open question about their requirement.
- Offer to schedule a site visit.
- Keep it under 120 words.
- Language: conversational Hinglish is acceptable.
PROMPT;

        $script = $this->generate($apiKey, $prompt, 300);
        return $script ?: "Hi {$leadName}! I'm calling from {$orgName} regarding your recent inquiry. We'd love to help you find the perfect property. Could you tell me a bit more about what you're looking for? We can also arrange a site visit at your convenience.";
    }

    // ── 2. WhatsApp AI Reply ───────────────────────────────────────────
    public function generateWhatsAppReply(Organization $org, array $messageHistory, string $systemPrompt = ''): string
    {
        $apiKey = $this->resolveKey($org);

        $history = collect($messageHistory)
            ->map(fn ($m) => ($m['direction'] === 'inbound' ? 'Customer: ' : 'Agent: ') . $m['body'])
            ->implode("\n");

        $system = $systemPrompt ?: 'You are a helpful WhatsApp sales assistant for a real estate company in India. Reply concisely, in the same language the customer uses (Hindi/English/Hinglish). Never invent prices, commitments, or project details. If unsure, say a team member will follow up.';

        $prompt = <<<PROMPT
{$system}

Conversation history:
{$history}

Write only the next assistant reply message. Keep it under 100 words. Do not use asterisks, markdown, or bullet points.
PROMPT;

        return $this->generate($apiKey, $prompt, 200) ?: 'Thank you for your message! Our team will get back to you shortly.';
    }

    // ── 3. 7-Signal Lead Scorer ────────────────────────────────────────
    public function scoreLead(Organization $org, Lead $lead): array
    {
        $signals = [];
        $score   = 0;

        // Signal 1: Phone number present (+15)
        if (!empty($lead->phone)) {
            $signals[] = ['signal' => 'phone_present', 'points' => 15];
            $score += 15;
        }

        // Signal 2: Email present (+5)
        if (!empty($lead->email)) {
            $signals[] = ['signal' => 'email_present', 'points' => 5];
            $score += 5;
        }

        // Signal 3: Source quality
        $sourcePoints = match($lead->source ?? 'manual') {
            'meta_lead'  => 20,
            'form'       => 15,
            'inbound'    => 20,
            'manual'     => 10,
            'pixel'      => 12,
            default      => 5,
        };
        $signals[] = ['signal' => 'source_quality', 'points' => $sourcePoints];
        $score += $sourcePoints;

        // Signal 4: Property requirement filled (+15)
        if (!empty($lead->property_requirement)) {
            $signals[] = ['signal' => 'property_requirement', 'points' => 15];
            $score += 15;
        }

        // Signal 5: Buying timeframe (+15)
        if (!empty($lead->buying_timeframe)) {
            $urgencyPoints = 10;
            $timeframe = strtolower($lead->buying_timeframe ?? '');
            if (str_contains($timeframe, 'immediate') || str_contains($timeframe, 'asap') || str_contains($timeframe, '1 month') || str_contains($timeframe, 'week')) {
                $urgencyPoints = 20;
            } elseif (str_contains($timeframe, '3 month') || str_contains($timeframe, 'quarter')) {
                $urgencyPoints = 15;
            }
            $signals[] = ['signal' => 'buying_timeframe', 'points' => $urgencyPoints];
            $score += $urgencyPoints;
        }

        // Signal 6: City / location present (+5)
        if (!empty($lead->location_city)) {
            $signals[] = ['signal' => 'location_present', 'points' => 5];
            $score += 5;
        }

        // Signal 7: Meta campaign attribution (+10 if has campaign data)
        $customFields = is_array($lead->custom_fields) ? $lead->custom_fields : [];
        if (!empty($lead->meta_campaign_id) || !empty($customFields['meta']['campaign_id'] ?? null)) {
            $signals[] = ['signal' => 'campaign_attribution', 'points' => 10];
            $score += 10;
        }

        $finalScore = min(100, $score);

        $tier = match (true) {
            $finalScore >= 75 => 'HOT',
            $finalScore >= 50 => 'WARM',
            $finalScore >= 25 => 'COLD',
            default           => 'JUNK',
        };

        return [
            'score'   => $finalScore,
            'tier'    => $tier,
            'signals' => $signals,
        ];
    }

    // ── 4. Bi-Weekly AI Report with Gemini ────────────────────────────
    public function generateBiweeklyReport(Organization $org, array $metrics): string
    {
        $apiKey = $this->resolveKey($org);

        $metricLines = collect($metrics)
            ->map(fn ($v, $k) => '- ' . ucwords(str_replace('_', ' ', $k)) . ': ' . $v)
            ->implode("\n");

        $prompt = <<<PROMPT
You are a senior real estate marketing and sales analyst for India. Write a concise bi-weekly performance review for the following CRM metrics.

{$metricLines}

Your report must include:
1. 2-sentence executive summary
2. 3 specific observations about what the numbers indicate
3. 3 actionable recommendations to improve lead conversion and cost efficiency
4. One risk or warning to watch

Keep the total under 350 words. Use plain text — no markdown, no asterisks, no bullet symbols.
Write as if reporting to the organization owner.
PROMPT;

        $report = $this->generate($apiKey, $prompt, 600);
        return $report ?: $this->fallbackReport($metrics);
    }

    // ── 5. Re-engagement Message ───────────────────────────────────────
    public function generateReengagementMessage(Organization $org, Lead $lead, int $dayNumber): string
    {
        $apiKey  = $this->resolveKey($org);
        $name    = $lead->name ?? 'there';
        $orgName = $org->name ?? 'us';

        $prompt = <<<PROMPT
Write a WhatsApp re-engagement message for a real estate lead who enquired {$dayNumber} days ago but has not converted.

Lead name: {$name}
Organization: {$orgName}
Days since enquiry: {$dayNumber}

Rules:
- Warm, friendly tone — not pushy.
- Acknowledge time has passed.
- Offer fresh value: new availability, price update, or a site visit.
- End with one clear call to action.
- Under 80 words. Plain text, no asterisks.
PROMPT;

        return $this->generate($apiKey, $prompt, 150)
            ?: "Hi {$name}! It's been a while since you enquired with {$orgName}. We have some exciting new updates and would love to reconnect. Would you like to schedule a site visit this week?";
    }

    // ── Helpers ────────────────────────────────────────────────────────
    private function resolveKey(Organization $org): string
    {
        $cfg = is_array($org->gemini_config) ? $org->gemini_config : (json_decode((string)$org->gemini_config, true) ?? []);
        $key = $cfg['api_key'] ?? config('services.gemini.api_key', '');
        if (empty($key)) {
            throw new \RuntimeException('Gemini API key is not configured for this organization.');
        }
        return $key;
    }

    private function fallbackReport(array $metrics): string
    {
        $leads   = $metrics['leads_created'] ?? 0;
        $booked  = $metrics['booked_leads'] ?? 0;
        $rate    = $leads > 0 ? round($booked / $leads * 100, 1) : 0;
        return "Executive Summary: {$leads} leads were created in this period, with {$booked} bookings recorded — a conversion rate of {$rate}%. Review lead response times, qualification criteria, and site-visit attendance to identify improvement opportunities.";
    }
}
